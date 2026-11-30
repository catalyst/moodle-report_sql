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
 * A Configurable Reports block lists reports as links, so each old block becomes one
 * block_sqlreports block in its "list" display mode (block_sqlreports `ReportList`), placed
 * identically. The block's title, "display course reports" (`displayreportslist`) and "display
 * global reports" (`displayglobalreports`) settings carry over to `title`, `showcoursereports` and
 * `showsitereports`. Which reports appear is then decided by block_sqlreports at view time. BCR
 * permissions are not migrated; imported queries are drafts and still need publishing and an
 * audience before they appear in the list.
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
     * Idempotent: a list block already present at the same placement is not duplicated.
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
        if (!$instances) {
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

        foreach ($instances as $inst) {
            $out['blocks'][(int) $inst->id] = self::migrate_instance($inst, $dryrun);
        }
        $out['drafts'] = self::unpublished_imports();
        return $out;
    }

    /**
     * Build an outcome record.
     *
     * @param int $id Old block instance id.
     * @param string $status migrated|skipped.
     * @param string $reason Human readable detail.
     * @param int[] $created New block instance ids (0 placeholders in a dry run).
     * @return array<string,mixed>
     */
    private static function result(int $id, string $status, string $reason, array $created = []): array {
        return ['id' => $id, 'status' => $status, 'reason' => $reason, 'created' => $created];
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
        $old = self::decode_config((string) $inst->configdata);
        $config = (object) [
            'displaymode' => 'list',
            'showsitereports' => (int) !empty($old->displayglobalreports),
            'showcoursereports' => (int) (!isset($old->displayreportslist) || $old->displayreportslist),
        ];
        if (!empty($old->title)) {
            $config->title = (string) $old->title;
        }

        $created = [];
        if (!self::has_replacement($inst)) {
            $created[] = $dryrun ? 0 : self::create_replacement($inst, $config);
        }
        if (!$dryrun) {
            self::delete_instance($inst);
        }
        return self::result($id, 'migrated', '', $created);
    }

    /**
     * Decode a block_instances configdata value.
     *
     * @param string $configdata Base64 serialised config.
     * @return \stdClass
     */
    private static function decode_config(string $configdata): \stdClass {
        $raw = base64_decode($configdata);
        $config = $raw === '' ? false : @unserialize($raw, ['allowed_classes' => [\stdClass::class]]);
        return $config instanceof \stdClass ? $config : new \stdClass();
    }

    /**
     * Ids of queries imported from Configurable Reports that are not yet published.
     *
     * @return int[]
     */
    private static function unpublished_imports(): array {
        global $DB;

        $mapped = $DB->get_records_select(
            'config_plugins',
            'plugin = :plugin AND ' . $DB->sql_like('name', ':p'),
            ['plugin' => 'report_sql', 'p' => cr_import::MAP_PREFIX . '%']
        );
        $drafts = [];
        foreach ($mapped as $row) {
            $status = $DB->get_field(query::TABLE, 'status', ['id' => (int) $row->value]);
            if ($status !== false && $status !== query::STATUS_PUBLISHED) {
                $drafts[(int) $row->value] = (int) $row->value;
            }
        }
        return array_values($drafts);
    }

    /**
     * Whether a list-mode replacement is already placed alongside an old instance.
     *
     * @param \stdClass $inst Old instance row.
     * @return bool
     */
    private static function has_replacement(\stdClass $inst): bool {
        global $DB;

        $rows = $DB->get_records('block_instances', [
            'blockname' => self::NEW_BLOCK,
            'parentcontextid' => $inst->parentcontextid,
            'defaultregion' => $inst->defaultregion,
            'defaultweight' => $inst->defaultweight,
            'pagetypepattern' => $inst->pagetypepattern,
            'subpagepattern' => $inst->subpagepattern,
        ]);
        foreach ($rows as $row) {
            if ((self::decode_config((string) $row->configdata)->displaymode ?? '') === 'list') {
                return true;
            }
        }
        return false;
    }

    /**
     * Create a block_sqlreports instance with the same placement as an old block.
     *
     * @param \stdClass $inst Old instance row.
     * @param \stdClass $config New block configuration.
     * @return int New instance id.
     */
    private static function create_replacement(\stdClass $inst, \stdClass $config): int {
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
            'configdata' => base64_encode(serialize($config)),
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
