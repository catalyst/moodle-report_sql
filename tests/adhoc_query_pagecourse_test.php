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

use core_reportbuilder\manager;
use core_reportbuilder\table\custom_report_table_view;
use PHPUnit\Framework\Attributes\CoversClass;
use report_sql\local\query;
use report_sql\reportbuilder\source\adhoc_query;

/**
 * Tests the page-course filter on the Report Builder datasource, i.e. when a report is opened from a link
 * carrying a pagecourseid parameter (as the SQL block's report list does).
 *
 * @package   report_sql
 * @copyright 2026 Kevin Pham <kevinpham@catalyst-au.net>
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(adhoc_query::class)]
final class adhoc_query_pagecourse_test extends \advanced_testcase {
    /**
     * Drop VIEWs left by publish() before the framework reset tries to DROP TABLE them.
     */
    protected function tearDown(): void {
        global $DB;
        foreach (\report_sql\local\sql\view::list_views($DB->get_prefix() . 'report_sql_v_') as $name) {
            $DB->execute('DROP VIEW IF EXISTS ' . $name);
        }
        unset($_GET['pagecourseid']);
        parent::tearDown();
    }

    /**
     * Publish a course-listing query with a page-course column and return its Report Builder report id.
     *
     * @return int
     */
    private function published_report(): int {
        $sql = 'SELECT id AS courseid, fullname FROM {course}';
        $id = query::save((object) [
            'name' => 'Page course', 'querysql' => $sql, 'courseid' => 0, 'visible' => 1,
        ]);
        query::get($id)->publish();
        query::save((object) [
            'id' => $id, 'name' => 'Page course', 'querysql' => $sql, 'courseid' => 0, 'visible' => 1,
            'pagecoursecolumn' => 'courseid',
        ]);
        return (int) query::get($id)->record()->reportid;
    }

    /**
     * Fullnames of the rows the report renders for the current request.
     *
     * @param int $reportid
     * @return string[]
     */
    private function rendered_fullnames(int $reportid): array {
        // The datasource is cached per request; rebuild it so it re-reads the pagecourseid parameter.
        manager::reset_caches();
        $table = custom_report_table_view::create($reportid);
        $table->setup();
        $table->query_db(100, false);
        $names = [];
        foreach ($table->rawdata as $row) {
            foreach ((array) $row as $value) {
                $names[] = (string) $value;
            }
        }
        return $names;
    }

    public function test_pagecourseid_param_limits_report_to_that_course(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $a = $this->getDataGenerator()->create_course(['fullname' => 'Alpha course']);
        $this->getDataGenerator()->create_course(['fullname' => 'Beta course']);
        $reportid = $this->published_report();

        $_GET['pagecourseid'] = (string) $a->id;
        $names = $this->rendered_fullnames($reportid);
        $this->assertContains('Alpha course', $names);
        $this->assertNotContains('Beta course', $names);
    }

    public function test_no_pagecourseid_param_leaves_report_unscoped(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->getDataGenerator()->create_course(['fullname' => 'Alpha course']);
        $this->getDataGenerator()->create_course(['fullname' => 'Beta course']);
        $reportid = $this->published_report();

        $names = $this->rendered_fullnames($reportid);

        $this->assertContains('Alpha course', $names);
        $this->assertContains('Beta course', $names);
    }

    public function test_pagecourseid_ignored_when_query_has_no_pagecourse_column(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->getDataGenerator()->create_course(['fullname' => 'Alpha course']);
        $b = $this->getDataGenerator()->create_course(['fullname' => 'Beta course']);
        $sql = 'SELECT id AS courseid, fullname FROM {course}';
        $id = query::save((object) ['name' => 'Plain', 'querysql' => $sql, 'courseid' => 0, 'visible' => 1]);
        query::get($id)->publish();

        $_GET['pagecourseid'] = (string) $b->id;
        $names = $this->rendered_fullnames((int) query::get($id)->record()->reportid);

        $this->assertContains('Alpha course', $names);
        $this->assertContains('Beta course', $names);
    }

    public function test_pagecourseid_for_inaccessible_or_missing_course_returns_no_rows(): void {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $mine = $gen->create_course(['fullname' => 'Alpha course']);
        $hidden = $gen->create_course(['fullname' => 'Beta course', 'visible' => 0]);
        $reportid = $this->published_report();
        $this->setUser($gen->create_and_enrol($mine, 'student'));

        $_GET['pagecourseid'] = (string) $hidden->id;
        $this->assertSame([], $this->rendered_fullnames($reportid));

        $_GET['pagecourseid'] = '99999999';
        $this->assertSame([], $this->rendered_fullnames($reportid));

        $_GET['pagecourseid'] = (string) $mine->id;
        $this->assertContains('Alpha course', $this->rendered_fullnames($reportid));
    }

    public function test_site_id_means_no_page_course_scope(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->getDataGenerator()->create_course(['fullname' => 'Alpha course']);
        $reportid = $this->published_report();

        $_GET['pagecourseid'] = (string) SITEID;
        $this->assertContains('Alpha course', $this->rendered_fullnames($reportid));
    }

    public function test_from_request_normalises_the_parameter(): void {
        $_GET['pagecourseid'] = (string) SITEID;
        $this->assertSame(0, \report_sql\local\page_course::from_request());

        $_GET['pagecourseid'] = '-4';
        $this->assertSame(0, \report_sql\local\page_course::from_request());

        $_GET['pagecourseid'] = '7';
        $this->assertSame(7, \report_sql\local\page_course::from_request());
    }

    public function test_missing_filter_columns_fail_closed(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->getDataGenerator()->create_course(['fullname' => 'Alpha course']);
        $reportid = $this->published_report();
        $queryid = (int) get_config('report_sql', 'queryid_for_report_' . $reportid);

        // A configured filter column that is no longer in the view must hide everything, not everything-unfiltered.
        $DB->set_field('report_sql_query', 'coursecolumn', 'gone', ['id' => $queryid]);
        $this->assertSame([], $this->rendered_fullnames($reportid));
    }
}
