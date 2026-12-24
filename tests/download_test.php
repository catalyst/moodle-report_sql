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

use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\CoversMethod;
use report_sql\local\query;

/**
 * Tests for downloading a published query through the plugin file API (and so web services).
 *
 * @package   report_sql
 * @copyright 2026 Marcus Green
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversFunction('report_sql_serve_download')]
#[CoversMethod(query::class, 'download_url')]
#[CoversMethod(query::class, 'export_data')]
final class download_test extends \advanced_testcase {
    /**
     * Drop leftover VIEWs before the framework reset (which cannot DROP TABLE a VIEW).
     */
    protected function tearDown(): void {
        global $DB;
        foreach (\report_sql\local\sql\view::list_views($DB->get_prefix() . 'report_sql_v_') as $name) {
            $DB->execute('DROP VIEW IF EXISTS ' . $name);
        }
        parent::tearDown();
    }

    /**
     * Save and publish a query as admin.
     *
     * @param array $extra Form-data overrides.
     * @return query
     */
    private function published(array $extra = []): query {
        global $CFG;
        require_once($CFG->dirroot . '/report/sql/lib.php');
        $this->setAdminUser();
        $id = query::save((object) array_merge([
            'name'     => 'Download me',
            'querysql' => "SELECT id AS uid, %%CASE(username, upper)%% AS uname, "
                . "%%TIMESTAMP(timecreated, yyyy)%% AS created FROM {user} WHERE username = 'dltest'",
            'courseid' => 0,
            'visible'  => 1,
        ], $extra));
        $query = query::get($id);
        $query->publish();
        return $query;
    }

    /**
     * The download URL is a plugin file URL carrying the dataformat; a WS client just swaps the script.
     *
     * @return void
     */
    public function test_download_url(): void {
        $this->resetAfterTest();
        $query = $this->published();

        $url = $query->download_url('json');
        $this->assertStringContainsString(
            '/pluginfile.php/' . \context_system::instance()->id . '/report_sql/download/' . $query->id(),
            $url->out(false)
        );
        $this->assertSame('json', $url->get_param('dataformat'));
        $this->assertSame('csv', $query->download_url()->get_param('dataformat'));
    }

    /**
     * Export data uses the report's display formatting for timestamp and case columns.
     *
     * @return void
     */
    public function test_export_data_formats_columns(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user(['username' => 'dltest', 'timecreated' => 1700000000]);
        $query = $this->published();

        [$columns, $stream] = $query->export_data();
        // A lazy stream, not a materialised array.
        $this->assertInstanceOf(\Generator::class, $stream);
        $rows = iterator_to_array($stream, false);
        $this->assertSame(['uid', 'uname', 'created'], $columns);
        $this->assertCount(1, $rows);
        $this->assertEquals($user->id, $rows[0][0]);
        $this->assertSame('DLTEST', $rows[0][1]);
        $this->assertSame('2023', $rows[0][2]);
    }

    /**
     * A user outside the report's audience is refused.
     *
     * @return void
     */
    public function test_download_denied_without_access(): void {
        $this->resetAfterTest();
        $query = $this->published(['visible' => 0]);
        $_GET['dataformat'] = 'csv';

        $this->setUser($this->getDataGenerator()->create_user());
        $this->expectException(\moodle_exception::class);
        report_sql_serve_download([(string) $query->id()]);
    }

    /**
     * An unknown dataformat is rejected before any output.
     *
     * @return void
     */
    public function test_download_rejects_unknown_dataformat(): void {
        $this->resetAfterTest();
        $query = $this->published();
        $_GET['dataformat'] = 'nosuchformat';

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('errdataformat', 'report_sql', 'nosuchformat'));
        report_sql_serve_download([(string) $query->id()]);
    }

    /**
     * A missing query falls through to a 404; a query with downloads disabled is refused.
     *
     * @return void
     */
    public function test_download_missing_and_disabled(): void {
        $this->resetAfterTest();
        $query = $this->published(['download_visible' => 0]);
        $_GET['dataformat'] = 'csv';

        $this->assertFalse(report_sql_serve_download(['99999']));

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('downloaddisabled', 'report_sql'));
        report_sql_serve_download([(string) $query->id()]);
    }

    /**
     * With no dataformat requested, the first enabled format is used; an unknown one is refused.
     *
     * @return void
     */
    public function test_resolve_dataformat_defaults_to_first_enabled(): void {
        $this->resetAfterTest();
        $enabled = \core_plugin_manager::instance()->get_enabled_plugins('dataformat');
        $this->assertSame((string) array_key_first($enabled), report_sql_resolve_dataformat(''));
        $this->assertSame('json', report_sql_resolve_dataformat('json'));

        $this->expectException(\moodle_exception::class);
        report_sql_resolve_dataformat('nosuchformat');
    }
}
