<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

declare(strict_types=1);

namespace report_sql\local;

/**
 * Migrate block_configurable_reports block instances to block_sqlreports instances.
 *
 * Works purely from database rows (`block_instances` plus the CR report table), never from the
 * Configurable Reports plugin code, so it runs after that plugin has been uninstalled from disk
 * as long as its tables and block rows remain.
 *
 * A Configurable Reports block lists every report of the course it sits in, whereas a
 * block_sqlreports block shows a single query. Each old block is therefore replaced by one new
 * block per previously imported report of that course, placed identically. The report mapping is
 * the one recorded by {@see cr_import::import()}. BCR "global" reports and permissions are not
 * migrated; imported queries are drafts and still need publishing and an audience.
 *
 * @package   report_sql
 * @copyright 2026 Marcus Green
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class cr_block_migrate {
    /** Block name of the legacy block. */
    private const OLD_BLOCK = 'configurable_reports';

    /** Block name of the replacement block. */
    private const NEW_BLOCK = 'sqlreports';

    /**
     * Migrate every legacy block instance.
     *
     * Idempotent: a replacement already present in the same context/region for a query is not
     * duplicated, and an old block is only removed once all its reports have a replacement.
     *
     * @param bool $dryrun When true, report what would happen without writing anything.
     * @return array{blocks:array<int,array{id:int,status:string,reason:string,created:int[]}>,
     *         drafts:int[]} Per old-instance outcome (status: migrated|skipped) and the ids of
     *         target queries that are still drafts and need publishing.
     */
    public static function migrate(bool $dryrun = false): array {
        global $DB;

        $out = ['blocks' => [], 'drafts' => []];
        $instances = $DB->get_records('block_instances', ['blockname' => self::OLD_BLOCK], 'id ASC');
        if (!$instances || !cr_import::available()) {
            return $out;
        }
        if (!\core_component::get_component_directory('block_' . self::NEW_BLOCK)) {
            foreach ($instances as $inst) {
                $out['blocks'][(int) $inst->id] = self::result(
                    (int) $inst->id,
                    'skipped',
                    get_string('crblocks:reasonnoblock', 'report_sql')
                );
            }
            return $out;
        }

        $drafts = [];
        foreach ($instances as $inst) {
            $info = self::migrate_instance($inst, $dryrun);
            $out['blocks'][(int) $inst->id] = $info;
            foreach ($info['queries'] as $queryid) {
                if ($DB->get_field(query::TABLE, 'status', ['id' => $queryid]) !== query::STATUS_PUBLISHED) {
                    $drafts[$queryid] = $queryid;
                }
            }
            unset($out['blocks'][(int) $inst->id]['queries']);
        }
        $out['drafts'] = array_values($drafts);
        return $out;
    }

    /**
     * Build an outcome record.
     *
     * @param int $id Old block instance id.
     * @param string $status migrated|skipped.
     * @param string $reason Human readable detail.
     * @param int[] $created New block instance ids (0 placeholders in a dry run).
     * @param int[] $queries Query ids the block maps to.
     * @return array<string,mixed>
     */
    private static function result(int $id, string $status, string $reason, array $created = [], array $queries = []): array {
        return ['id' => $id, 'status' => $status, 'reason' => $reason, 'created' => $created, 'queries' => $queries];
    }

    /**
     * Migrate one legacy block instance.
     *
     * @param \stdClass $inst The block_instances row.
     * @param bool $dryrun Whether to avoid writing.
     * @return array<string,mixed> Outcome, see {@see result()}.
     */
    private static function migrate_instance(\stdClass $inst, bool $dryrun): array {
        $id = (int) $inst->id;
        $context = \context::instance_by_id((int) $inst->parentcontextid, IGNORE_MISSING);
        if (!$context || $context->contextlevel !== CONTEXT_COURSE) {
            return self::result($id, 'skipped', get_string('crblocks:reasoncontext', 'report_sql'));
        }

        $queryids = self::course_queryids((int) $context->instanceid);
        if (!$queryids) {
            return self::result($id, 'skipped', get_string('crblocks:reasonnoreports', 'report_sql'));
        }

        $created = [];
        foreach ($queryids as $queryid) {
            if (self::find_replacement($inst, $queryid)) {
                continue;
            }
            $created[] = $dryrun ? 0 : self::create_replacement($inst, $queryid);
        }

        if (!$dryrun) {
            self::delete_instance($inst);
        }
        return self::result($id, 'migrated', '', $created, $queryids);
    }

    /**
     * Imported queries whose source CR report belonged to a course.
     *
     * @param int $courseid Course id.
     * @return int[] Sorted query ids.
     */
    private static function course_queryids(int $courseid): array {
        global $DB;

        $mapped = $DB->get_records_select(
            'config_plugins',
            'plugin = :plugin AND ' . $DB->sql_like('name', ':p'),
            ['plugin' => 'report_sql', 'p' => cr_import::MAP_PREFIX . '%']
        );
        $queryids = [];
        foreach ($mapped as $row) {
            $crid = (int) substr($row->name, strlen(cr_import::MAP_PREFIX));
            $crcourse = $DB->get_field('block_configurable_reports', 'courseid', ['id' => $crid]);
            $queryid = (int) $row->value;
            $matches = $crcourse !== false && (int) $crcourse === $courseid;
            if ($matches && $DB->record_exists(query::TABLE, ['id' => $queryid])) {
                $queryids[] = $queryid;
            }
        }
        sort($queryids);
        return $queryids;
    }

    /**
     * Find a replacement block already placed for a query alongside an old instance.
     *
     * @param \stdClass $inst Old instance row.
     * @param int $queryid Target query id.
     * @return bool
     */
    private static function find_replacement(\stdClass $inst, int $queryid): bool {
        global $DB;

        $rows = $DB->get_records('block_instances', [
            'blockname' => self::NEW_BLOCK,
            'parentcontextid' => $inst->parentcontextid,
            'defaultregion' => $inst->defaultregion,
            'pagetypepattern' => $inst->pagetypepattern,
            'subpagepattern' => $inst->subpagepattern,
        ]);
        foreach ($rows as $row) {
            $raw = base64_decode((string) $row->configdata);
            $config = (object) (@unserialize($raw, ['allowed_classes' => [\stdClass::class]]) ?: []);
            if ((int) ($config->queryid ?? 0) === $queryid) {
                return true;
            }
        }
        return false;
    }

    /**
     * Create a block_sqlreports instance with the same placement as an old block.
     *
     * @param \stdClass $inst Old instance row.
     * @param int $queryid Query the new block displays.
     * @return int New instance id.
     */
    private static function create_replacement(\stdClass $inst, int $queryid): int {
        global $DB;

        $now = time();
        $new = (object) [
            'blockname' => self::NEW_BLOCK,
            'parentcontextid' => $inst->parentcontextid,
            'showinsubcontexts' => $inst->showinsubcontexts,
            'requiredbytheme' => 0,
            'pagetypepattern' => $inst->pagetypepattern,
            'subpagepattern' => $inst->subpagepattern,
            'defaultregion' => $inst->defaultregion,
            'defaultweight' => $inst->defaultweight,
            'configdata' => base64_encode(serialize((object) ['queryid' => $queryid])),
            'timecreated' => $now,
            'timemodified' => $now,
        ];
        $new->id = $DB->insert_record('block_instances', $new);
        \context_block::instance($new->id);
        return (int) $new->id;
    }

    /**
     * Remove a legacy instance without needing its (possibly uninstalled) plugin code.
     *
     * @param \stdClass $inst Old instance row.
     */
    private static function delete_instance(\stdClass $inst): void {
        global $DB;

        \context_helper::delete_instance(CONTEXT_BLOCK, (int) $inst->id);
        $DB->delete_records('block_positions', ['blockinstanceid' => $inst->id]);
        $DB->delete_records('block_instances', ['id' => $inst->id]);
    }
}
