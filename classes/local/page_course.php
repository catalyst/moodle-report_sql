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

namespace report_sql\local;

/**
 * The course a report was opened from, as carried by the pagecourseid URL parameter.
 *
 * Shared by the data report and chart report datasources so both scope their rows the same way.
 * This is a convenience scope that only ever narrows rows; it is not an access control.
 *
 * @package   report_sql
 * @copyright 2026 Kevin Pham <kevinpham@catalyst-au.net>
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class page_course {
    /** Name of the URL parameter the SQL block adds to its report links. */
    public const PARAM = 'pagecourseid';

    /**
     * Course id the viewer opened a report from, or 0 when none.
     *
     * An explicit parameter always wins and is remembered in the session for that report. Report
     * Builder's AJAX requests (sorting, paging, filtering) and its download script carry no parameter,
     * so they reuse the remembered value. Opening /reportbuilder/view.php directly without the
     * parameter clears it. Any other page that renders the report (e.g. a block) neither reads nor
     * changes the remembered value.
     *
     * @param int $reportid Report Builder report id.
     * @return int
     */
    public static function requested(int $reportid): int {
        global $SCRIPT;

        $param = optional_param(self::PARAM, null, PARAM_INT);
        if ($param !== null) {
            return self::remember(reportid: $reportid, courseid: $param);
        }
        if (defined('AJAX_SCRIPT') && AJAX_SCRIPT || $SCRIPT === '/reportbuilder/download.php') {
            return self::remembered($reportid);
        }
        if ($SCRIPT === '/reportbuilder/view.php') {
            return self::remember(reportid: $reportid, courseid: 0);
        }
        return 0;
    }

    /**
     * The normalised course id from the pagecourseid URL parameter alone, with no session involved.
     *
     * For scripts that read the parameter directly (e.g. chart.php), so they agree with
     * {@see requested()} on what counts as unscoped: 0, negatives and the site id.
     *
     * @return int Course id, or 0 when there is no course scope.
     */
    public static function from_request(): int {
        $courseid = optional_param(self::PARAM, 0, PARAM_INT);
        return $courseid === (int) SITEID ? 0 : max(0, $courseid);
    }

    /**
     * Remember the course a report is being shown for, so Report Builder's follow-up requests keep it.
     *
     * @param int $reportid Report Builder report id.
     * @param int $courseid Course id; 0 or the site id means no course scope.
     * @return int The normalised course id that was stored.
     */
    public static function remember(int $reportid, int $courseid): int {
        global $SESSION;

        $courseid = $courseid === (int) SITEID ? 0 : max(0, $courseid);
        $SESSION->report_sql_pagecourse[$reportid] = $courseid;
        return $courseid;
    }

    /**
     * The course remembered for a report in this session.
     *
     * @param int $reportid Report Builder report id.
     * @return int
     */
    private static function remembered(int $reportid): int {
        global $SESSION;

        return (int) ($SESSION->report_sql_pagecourse[$reportid] ?? 0);
    }

    /**
     * Whether the current user may access a course, so the parameter cannot be used to probe other courses.
     *
     * @param int $courseid Course id from the request.
     * @return bool
     */
    public static function can_access(int $courseid): bool {
        global $DB;

        $course = $DB->get_record('course', ['id' => $courseid]);
        return $course && can_access_course($course, null, '', true);
    }
}
