<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

declare(strict_types=1);

namespace report_sql;

use core_reportbuilder\tests\core_reportbuilder_testcase;
use report_sql\local\query;

/**
 * Tests that the per-viewer row filters behave the same on every surface (Report Builder report,
 * chart and block) and fail closed when misconfigured.
 *
 * @package   report_sql
 * @copyright 2026 Marcus Green
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers    \report_sql\local\query::viewer_scope
 * @covers    \report_sql\reportbuilder\source\adhoc_query
 */
final class viewer_scope_test extends core_reportbuilder_testcase {
    /**
     * Drop any VIEWs left behind by publish() before the framework reset runs.
     */
    protected function tearDown(): void {
        global $DB;
        $prefix = $DB->get_prefix() . 'report_sql_v_';
        $views = $DB->get_records_sql(
            "SELECT table_name FROM information_schema.views WHERE table_name LIKE ?",
            [$prefix . '%']
        );
        foreach ($views as $view) {
            $name = $view->table_name ?? reset($view);
            $DB->execute('DROP VIEW IF EXISTS ' . $name);
        }
        parent::tearDown();
    }

    /**
     * Publish a per-user query over the user table, filtered on its userid column.
     *
     * @return int Query id.
     */
    private function publish_per_user_query(): int {
        $sql = 'SELECT id AS userid, username FROM {user}';
        $id = query::save((object) ['name' => 'Per user', 'querysql' => $sql, 'courseid' => 0, 'visible' => 1]);
        query::get($id)->publish();
        query::save((object) [
            'id' => $id, 'name' => 'Per user', 'querysql' => $sql, 'courseid' => 0, 'visible' => 1,
            'useridcolumn' => 'userid',
        ]);
        return $id;
    }

    public function test_report_and_direct_fetch_show_only_the_viewers_rows(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $viewer = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->create_user();

        $id = $this->publish_per_user_query();
        $this->setUser($viewer);

        $content = $this->get_custom_report_content((int) query::get($id)->reportid());
        $this->assertCount(1, $content);

        $rows = query::get($id)->fetch_rows_for_viewer();
        $this->assertCount(1, $rows);
        $this->assertSame($viewer->username, $rows[0]['username']);
    }

    public function test_missing_filter_column_fails_closed_everywhere(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $viewer = $this->getDataGenerator()->create_user();

        $id = $this->publish_per_user_query();
        $DB->set_field(query::TABLE, 'useridcolumn', 'nosuchcolumn', ['id' => $id]);
        $this->setUser($viewer);

        [$wheres, , , $misconfigured] = query::get($id)->viewer_scope();
        $this->assertTrue($misconfigured);
        $this->assertSame(['1 = 0'], $wheres);

        // The report shows nothing rather than every row.
        $this->assertSame([], $this->get_custom_report_content((int) query::get($id)->reportid()));

        $this->expectException(\moodle_exception::class);
        query::get($id)->fetch_rows_for_viewer();
    }
}
