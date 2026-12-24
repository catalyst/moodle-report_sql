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

use PHPUnit\Framework\Attributes\CoversClass;
use report_sql\local\sql\validator;

/**
 * Unit tests for the SQL validator.
 *
 * @package   report_sql
 * @copyright 2026 Marcus Green
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(validator::class)]
final class sql_validator_test extends \advanced_testcase {
    /**
     * Data provider of SQL strings that must pass validation.
     *
     * @return array
     */
    public static function valid_provider(): array {
        return [
            'simple SELECT' => ['SELECT id, fullname FROM {course}'],
            'WITH CTE'      => ['WITH x AS (SELECT id FROM {course}) SELECT * FROM x'],
            'aggregate'     => ['SELECT COUNT(*) c FROM {user}'],
            'trailing semi' => ['SELECT 1;'],
            'JOIN with ON'  => ['SELECT u.id FROM {user} u JOIN {user_enrolments} ue ON ue.userid = u.id'],
            'LEFT JOIN ON'  => ['SELECT u.id FROM {user} u LEFT JOIN {role} r ON r.id = u.id'],
            'CROSS JOIN'    => ['SELECT a.id FROM {course} a CROSS JOIN {user} b'],
            'comma join'    => ['SELECT a.id FROM {course} a, {user} b WHERE a.id = b.id'],
            'JOIN USING'    => ['SELECT u.id FROM {user} u JOIN {role} r USING (id)'],
            'UNION'         => ['SELECT id FROM {user} UNION SELECT id FROM {course}'],
            'UNION ALL'     => ['SELECT id FROM {user} UNION ALL SELECT id FROM {course}'],
            'three-way UNION' => [
                'SELECT id FROM {user} UNION SELECT id FROM {course} UNION ALL SELECT id FROM {role}',
            ],
            'REPLACE function' => ["SELECT REPLACE(fullname, 'x', 'y') AS n FROM {course}"],
        ];
    }

    /**
     * Valid SQL is accepted by the validator.
     *
     * The cases are looped over rather than using a data provider so the test behaves the same on
     * PHPUnit 9.6 (Moodle 4.5) and PHPUnit 11 (Moodle 5.x).
     */
    public function test_valid(): void {
        foreach (self::valid_provider() as $casename => [$sql]) {
            $this->assertNotEmpty(validator::validate($sql), (string) $casename);
        }
    }

    /**
     * Data provider of SQL strings that must fail validation.
     *
     * @return array
     */
    public static function invalid_provider(): array {
        return [
            'empty'           => [''],
            'INSERT'          => ['INSERT INTO {course} VALUES (1)'],
            'UPDATE'          => ['UPDATE {course} SET fullname = \'x\''],
            'DELETE'          => ['DELETE FROM {course}'],
            'DROP'            => ['DROP TABLE {course}'],
            'multi statement' => ['SELECT 1; SELECT 2'],
            'bare multi statement' => ['SELECT 1 SELECT 2'],
            'REPLACE statement' => ['REPLACE {course} VALUES (1)'],
            'SELECT INTO'     => ['SELECT * INTO foo FROM {user}'],
            'denied table'    => ['SELECT * FROM {config}'],
            'EXECUTE'         => ['EXECUTE my_proc'],
            'CREATE VIEW'     => ['CREATE VIEW foo AS SELECT 1'],
            'JOIN missing ON' => ['SELECT u.firstname FROM {user} u JOIN {user_enrolments} ue.userid = u.id'],
            'LEFT JOIN no ON' => ['SELECT u.id FROM {user} u LEFT JOIN {role} r'],
        ];
    }

    /**
     * Invalid SQL is rejected by the validator.
     *
     * The cases are looped over rather than using a data provider so the test behaves the same on
     * PHPUnit 9.6 (Moodle 4.5) and PHPUnit 11 (Moodle 5.x).
     */
    public function test_invalid(): void {
        foreach (self::invalid_provider() as $casename => [$sql]) {
            try {
                validator::validate($sql);
                $this->fail('Expected exception for ' . $casename);
            } catch (\moodle_exception $e) {
                $this->assertInstanceOf(\moodle_exception::class, $e, (string) $casename);
            }
        }
    }

    public function test_comment_only_select_passes(): void {
        // Comment-stripped form is "SELECT 1", with no trailing keyword. Should still pass.
        $this->assertNotEmpty(validator::validate('SELECT 1 /* harmless */'));
    }

    public function test_auto_brace_is_idempotent(): void {
        // The editor always shows braced SQL, so re-saving must not double-brace already-braced tables.
        $once = validator::auto_brace('SELECT id FROM user JOIN course ON course.id = user.id');
        $this->assertSame($once, validator::auto_brace($once));
        $this->assertStringNotContainsString('{{', $once);
        $this->assertStringContainsString('{user}', $once);
        $this->assertStringContainsString('{course}', $once);
    }

    public function test_prefixed_tables_are_saved_with_braces(): void {
        global $CFG;
        // Imported SQL may use the real DB prefix (or the generic mdl_) — both save as {table}.
        $sql = "SELECT u.id FROM {$CFG->prefix}user u JOIN mdl_course c ON c.id = u.id "
            . "WHERE {$CFG->prefix}user.deleted = 0 AND u.username = '{$CFG->prefix}user'";
        $this->assertSame(
            "SELECT u.id FROM {user} u JOIN {course} c ON c.id = u.id WHERE {user}.deleted = 0 "
                . "AND u.username = '{$CFG->prefix}user'",
            validator::validate($sql)
        );
    }

    public function test_docs_style_prefix_is_saved_with_braces(): void {
        // The Moodle docs examples write tables as prefix_user.
        $this->assertSame(
            "SELECT u.id FROM {user} u JOIN {course} c ON c.id = u.id WHERE {user}.deleted = 0 AND u.name = 'prefix_user'",
            validator::validate(
                "SELECT u.id FROM prefix_user u JOIN prefix_course c ON c.id = u.id "
                . "WHERE prefix_user.deleted = 0 AND u.name = 'prefix_user'"
            )
        );
    }

    public function test_string_literal_does_not_evade_keyword_scan(): void {
        // String literals are blanked before scan, so "DROP" inside a literal won't trigger.
        $this->assertNotEmpty(validator::validate("SELECT 'DROP TABLE x' AS s"));
    }

    public function test_doubled_like_wildcard_is_not_mistaken_for_token(): void {
        // A LIKE pattern with doubled wildcards (e.g. '%%smi%%') sits inside a string literal,
        // which is blanked before the placeholder scan, so it must not be rejected as an
        // unfilled %%...%% token.
        $this->assertNotEmpty(
            validator::validate("SELECT id FROM {user} WHERE username LIKE '%%smi%%'")
        );
    }

    public function test_double_hash_inside_string_literal_is_allowed(): void {
        // A literal '##' inside a string is not an unfilled ad-hoc artifact; only a bare ##
        // (outside any string) should be rejected.
        $this->assertNotEmpty(
            validator::validate("SELECT id, '##' AS label FROM {user}")
        );
    }

    public function test_context_level_token_is_supported(): void {
        // Token %%CONTEXT_COURSE%% is a recognised token, so validation must not reject it as an
        // unfilled placeholder.
        $this->assertNotEmpty(
            validator::validate('SELECT id FROM {context} WHERE contextlevel = %%CONTEXT_COURSE%%')
        );
    }

    public function test_group_concat_token_is_supported(): void {
        global $DB;
        // Token %%GROUP_CONCAT(...)%% is recognised by shape, so validation must not reject it as an
        // unfilled placeholder (including the DISTINCT + comma-in-separator form). SQL Server has no DISTINCT
        // form of STRING_AGG, so there the DISTINCT form is rejected with a clear error instead.
        if ($DB->get_dbfamily() === 'mssql') {
            $this->expectException(\moodle_exception::class);
            $this->expectExceptionMessage(get_string('errgroupconcatdistinctmssql', 'report_sql'));
        }
        $this->assertNotEmpty(
            validator::validate(
                "SELECT cc.id, %%GROUP_CONCAT(DISTINCT c.format, ', ')%% AS formats "
                . 'FROM {course} c JOIN {course_categories} cc ON cc.id = c.category GROUP BY cc.id'
            )
        );
    }

    public function test_viewer_token_is_supported(): void {
        // Token %%VIEWER(expr)%% is recognised by shape, so validation must not reject it as an
        // unfilled placeholder (it is resolved at view-build and adopted as the per-user filter).
        $this->assertNotEmpty(
            validator::validate('SELECT %%VIEWER(id)%% AS viewerid, username FROM {user}')
        );
    }

    public function test_teaches_and_pagecourse_tokens_are_supported(): void {
        // The teacher-course and page-course filter tokens are recognised by shape (resolved at
        // view-build, adopted as coursecolumn / pagecoursecolumn), so validation must not reject them.
        $this->assertNotEmpty(
            validator::validate('SELECT %%TEACHES(id)%% AS courseid, fullname FROM {course}')
        );
        $this->assertNotEmpty(
            validator::validate('SELECT %%PAGECOURSE(id)%% AS courseid, fullname FROM {course}')
        );
    }

    public function test_unknown_context_token_is_rejected(): void {
        // A made-up %%CONTEXT_*%% name is not in the supported set and must be rejected.
        $this->expectException(\moodle_exception::class);
        validator::validate('SELECT id FROM {context} WHERE contextlevel = %%CONTEXT_GALAXY%%');
    }

    public function test_join_without_on_reports_specific_error(): void {
        global $DB;

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage($DB->get_dbfamily() === 'postgres'
            ? get_string('errparse', 'report_sql', '')
            : get_string('errjoinnoon', 'report_sql'));
        validator::validate('SELECT u.firstname FROM {user} u JOIN {user_enrolments} ue.userid = u.id');
    }

    public function test_denied_column_rejected_even_when_aliased(): void {
        $this->resetAfterTest();
        set_config('denycolumns', 'password,secret,sesskey', 'report_sql');

        // Aliasing the denied source column must not slip it past the denylist.
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('errdeniedcolumn', 'report_sql', 'password'));
        validator::validate('SELECT password AS pw FROM {user}');
    }

    public function test_denied_column_in_literal_is_allowed(): void {
        $this->resetAfterTest();
        set_config('denycolumns', 'password,secret,sesskey', 'report_sql');

        // The denied word only appears inside a string literal, which is blanked before the scan.
        $this->assertNotEmpty(validator::validate("SELECT id, 'password' AS label FROM {user}"));
    }

    /**
     * Data provider of SQL using quoted identifiers (PostgreSQL / MySQL ANSI_QUOTES) to reach denied objects.
     *
     * @return array
     */
    public static function quoted_identifier_bypass_provider(): array {
        return [
            'quoted prefixed denied table'   => ['SELECT * FROM "{prefix}config"'],
            'quoted denied table and column' => ['SELECT "token" FROM "{prefix}external_tokens"'],
            'quoted denied column'           => ['SELECT "password" FROM {user}'],
            'quoted aliased denied column'   => ['SELECT "password" AS pw FROM {user}'],
            'backtick denied column'         => ['SELECT `password` FROM {user}'],
            'backtick prefixed denied table' => ['SELECT * FROM `{prefix}config`'],
        ];
    }

    /**
     * Quoted identifiers must not hide denied tables or columns from the denylist.
     *
     * The cases are looped over rather than using a data provider so the test behaves the same on
     * PHPUnit 9.6 (Moodle 4.5) and PHPUnit 11 (Moodle 5.x).
     */
    public function test_quoted_identifier_cannot_bypass_denylist(): void {
        global $CFG;
        $this->resetAfterTest();
        set_config('denycolumns', 'password,secret,sesskey,token', 'report_sql');

        // Each SQL contains a {prefix} placeholder for the real table prefix.
        foreach (self::quoted_identifier_bypass_provider() as $casename => [$sql]) {
            try {
                validator::validate(str_replace('{prefix}', $CFG->prefix, $sql));
                $this->fail('Expected exception for ' . $casename);
            } catch (\moodle_exception $e) {
                $this->assertInstanceOf(\moodle_exception::class, $e, (string) $casename);
            }
        }
    }

    public function test_denytable_setting_adds_custom_table(): void {
        $this->resetAfterTest();
        // A table not in the built-in baseline is rejected once the admin adds it to 'denytables'.
        set_config('denytables', validator::default_denytables() . ',my_secret_table', 'report_sql');

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('errdeniedtable', 'report_sql', 'my_secret_table'));
        validator::validate('SELECT id FROM {my_secret_table}');
    }

    public function test_denytable_setting_can_remove_baseline_entry(): void {
        $this->resetAfterTest();
        // The setting is the single source of truth: dropping a baseline entry re-exposes that table.
        // Seed it with everything except 'config'.
        $tables = array_diff(explode(',', validator::default_denytables()), ['config']);
        set_config('denytables', implode(',', $tables), 'report_sql');

        $this->assertNotEmpty(validator::validate('SELECT id FROM {config}'));
    }

    public function test_denytable_baseline_applies_when_setting_unset(): void {
        $this->resetAfterTest();
        // With no 'denytables' saved, the built-in baseline still blocks a protected table.
        set_config('denytables', null, 'report_sql');

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('errdeniedtable', 'report_sql', 'sessions'));
        validator::validate('SELECT id FROM {sessions}');
    }

    public function test_config_php_denytables_add_to_setting(): void {
        $this->resetAfterTest();
        // Case-insensitive, comma or space separated; the setting's own entries still apply.
        set_config('denytablesextra', 'Plugin_Secrets, other_secrets', 'report_sql');
        $this->assertSame(['plugin_secrets', 'other_secrets'], validator::config_denytables());

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('errdeniedtable', 'report_sql', 'plugin_secrets'));
        validator::validate('SELECT id FROM {plugin_secrets}');
    }

    public function test_config_php_denytables_still_apply_when_setting_cleared(): void {
        $this->resetAfterTest();
        // An admin emptying the UI list cannot unblock what config.php denies.
        set_config('denytables', '', 'report_sql');
        set_config('denytablesextra', 'config', 'report_sql');

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('errdeniedtable', 'report_sql', 'config'));
        validator::validate('SELECT id FROM {config}');
    }

    public function test_qualified_table_reference_is_rejected(): void {
        // A schema-qualified (dotted) table name is never braced by auto_brace() and so would
        // slip past the {tablename} DENY_TABLES scan, reaching the wider DB surface. Reject it.
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('errqualifiedtable', 'report_sql', 'information_schema.columns'));
        validator::validate('SELECT * FROM information_schema.columns');
    }

    public function test_qualified_table_in_comma_list_is_rejected(): void {
        // The dotted reference is the *second* table in a comma FROM-list, so a single
        // FROM/JOIN regex would miss it — the parse-tree walk still catches it.
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('errqualifiedtable', 'report_sql', 'mysql.user'));
        validator::validate('SELECT * FROM {user} u, mysql.user m');
    }

    public function test_qualified_table_in_join_is_rejected(): void {
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('errqualifiedtable', 'report_sql', 'information_schema.tables'));
        validator::validate('SELECT t.id FROM {user} u JOIN information_schema.tables t ON t.id = u.id');
    }

    public function test_qualified_table_in_subquery_is_rejected(): void {
        // Nested inside a derived-table subquery — the recursive walk reaches it.
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('errqualifiedtable', 'report_sql', 'mysql.user'));
        validator::validate('SELECT x.id FROM (SELECT id FROM mysql.user) x');
    }

    public function test_qualified_column_reference_still_allowed(): void {
        // A dotted *column* reference (alias.column) is expr_type=colref, not a table position,
        // so it must not be mistaken for a schema-qualified table.
        $sql = 'SELECT u.id, u.firstname FROM {user} u WHERE u.deleted = 0';
        $this->assertNotEmpty(validator::validate($sql));
    }

    public function test_cte_reference_still_allowed(): void {
        // A CTE name referenced in FROM is a bare (dotless) word, so it passes the dotted-table check.
        $sql = 'WITH recent AS (SELECT id FROM {user}) SELECT id FROM recent';
        $this->assertNotEmpty(validator::validate($sql));
    }

    public function test_mixed_case_quoted_alias_no_longer_warns(): void {
        $sql = 'SELECT ue.userid, c.shortname AS "Course_Shortname" '
            . 'FROM {user_enrolments} ue JOIN {enrol} e ON ue.enrolid = e.id '
            . 'JOIN {course} c ON e.courseid = c.id';

        validator::validate($sql);
        // Mixed-case aliases are now lowercased at view-build time, not warned about.
        $this->assertEmpty(validator::get_warnings());
    }

    public function test_normalise_aliases_lowercases_quoted_alias_on_postgres(): void {
        global $DB;
        $sql = 'SELECT c.shortname AS "Course_Shortname" FROM {course} c';
        $out = \report_sql\local\sql\view::normalise_aliases($sql);

        if ($DB->get_dbfamily() === 'postgres') {
            // PostgreSQL: double-quoted alias is lowercased to match RB's case-folded reference.
            $this->assertStringContainsString('AS "course_shortname"', $out);
        } else {
            // MySQL/MariaDB fold case anyway, so the alias is left as written.
            $this->assertStringContainsString('AS "Course_Shortname"', $out);
        }
    }

    public function test_placeholders(): void {
        $names = validator::placeholders(
            'SELECT id FROM {course} WHERE category = :cat AND timecreated > :since AND :cat = :cat'
        );
        $this->assertSame(['cat', 'since'], $names);
    }

    /**
     * The %%USERID%% family of tokens gets the dedicated message steering authors to the
     * "Restrict to viewing user" form field, not the generic unfilled-placeholder hint.
     *
     * The cases are looped over rather than using a data provider so the test behaves the same on
     * PHPUnit 9.6 (Moodle 4.5) and PHPUnit 11 (Moodle 5.x).
     */
    public function test_userid_placeholder_reports_specific_error(): void {
        foreach (self::userid_token_provider() as $casename => [$token]) {
            try {
                validator::validate("SELECT id FROM {user} WHERE id = {$token}");
                $this->fail('Expected exception for ' . $casename);
            } catch (\moodle_exception $e) {
                $this->assertStringContainsString(
                    get_string('errplaceholderuserid', 'report_sql', $token),
                    $e->getMessage(),
                    (string) $casename
                );
            }
        }
    }

    /**
     * Case and spelling variants the validator routes to errplaceholderuserid.
     *
     * @return array<string, array{string}>
     */
    public static function userid_token_provider(): array {
        return [
            'upper'          => ['%%USERID%%'],
            'lower'          => ['%%userid%%'],
            'mixed'          => ['%%UserId%%'],
            'underscore'     => ['%%USER_ID%%'],
            'plural'         => ['%%USERIDS%%'],
            'underscoreplur' => ['%%USER_IDS%%'],
            'inner spaces'   => ['%% USERID %%'],
        ];
    }

    /**
     * A near-miss token that is not the userid family still gets the generic placeholder error.
     */
    public function test_non_userid_placeholder_reports_generic_error(): void {
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('errplaceholder', 'report_sql', '%%FILTER_USERS%%'));
        validator::validate('SELECT id FROM {user} WHERE id = %%FILTER_USERS%%');
    }

    /**
     * A ? inside a %%...%% token is accepted: the token is resolved away by
     * {@see \report_sql\local\sql\view::resolve_placeholders()} before the SQL reaches the
     * database, so that ? never becomes a positional bind parameter. Pins the exemption the
     * client-side mirror in amd/src/sqlfix.js has to reproduce.
     *
     * The cases are looped over rather than using a data provider so the test behaves the same on
     * PHPUnit 9.6 (Moodle 4.5) and PHPUnit 11 (Moodle 5.x).
     */
    public function test_questionmark_inside_token_is_allowed(): void {
        foreach (self::token_questionmark_provider() as $casename => [$sql]) {
            $this->assertNotEmpty(validator::validate($sql), (string) $casename);
        }
    }

    /**
     * Tokens whose arguments legitimately carry a ? — every useful Moodle URL is a view.php?id= form.
     *
     * @return array<string, array{string}>
     */
    public static function token_questionmark_provider(): array {
        return [
            'LINK two-arg' => [
                "SELECT %%LINK(u.id, '/user/view.php?id={}')%% AS profile FROM {user} u",
            ],
            'LINK three-arg' => [
                "SELECT u.id AS userid, %%LINK(u.firstname, userid, '/user/view.php?id={}')%% AS n " .
                    'FROM {user} u',
            ],
            'LINK with multi-param path' => [
                "SELECT %%LINK(c.id, '/mod/forum/view.php?id={}&p=1')%% AS c FROM {course} c",
            ],
            'token beside a clean literal' => [
                "SELECT %%LINK(u.id, '/user/view.php?id={}')%% AS p, 'plain' AS t FROM {user} u",
            ],
        ];
    }

    /**
     * A ? outside any token is still rejected — the database layer would read it as a positional
     * bind parameter and fail with a parameter-count error.
     *
     * The cases are looped over rather than using a data provider so the test behaves the same on
     * PHPUnit 9.6 (Moodle 4.5) and PHPUnit 11 (Moodle 5.x).
     */
    public function test_bare_questionmark_is_rejected(): void {
        foreach (self::bare_questionmark_provider() as $casename => [$sql]) {
            try {
                validator::validate($sql);
                $this->fail('Expected exception for ' . $casename);
            } catch (\moodle_exception $e) {
                $this->assertStringContainsString(
                    get_string('errquestionmark', 'report_sql'),
                    $e->getMessage(),
                    (string) $casename
                );
            }
        }
    }

    /**
     * A ? that has to stay rejected, including one sitting alongside a token that exempts its own.
     *
     * @return array<string, array{string}>
     */
    public static function bare_questionmark_provider(): array {
        return [
            'literal URL' => [
                "SELECT CONCAT('/course/view.php?id=', c.id) AS url FROM {course} c",
            ],
            'bare placeholder' => [
                'SELECT id FROM {user} WHERE id = ?',
            ],
            'bare literal beside a token' => [
                "SELECT %%LINK(u.id, '/user/view.php?id={}')%% AS p, " .
                    "CONCAT('/x.php?y=', u.id) AS u FROM {user} u",
            ],
        ];
    }

    /**
     * An off-site %%LINK()%% path is not an error — the query publishes and the column still shows
     * its value — but the link is silently dropped by view::link_columns(). Validation warns so the
     * author is told why instead of seeing a token that looks broken.
     */
    public function test_offsite_link_path_warns(): void {
        validator::validate(
            "SELECT %%LINK(u.id, 'https://example.com/view.php?id={}')%% AS p FROM {user} u"
        );
        $this->assertContains(
            get_string('warnlinkoffsite', 'report_sql', 'https://example.com/view.php?id={}'),
            validator::get_warnings()
        );
    }

    /**
     * A %%LINK()%% token whose column cannot be named — no alias, and an expression with no trailing
     * identifier to fall back on — is skipped the same way, and warns the same way.
     */
    public function test_unnameable_link_column_warns(): void {
        validator::validate("SELECT %%LINK(COUNT(*), '/user/view.php?id={}')%% FROM {user} u");
        $this->assertContains(
            get_string('warnlinkunnamed', 'report_sql', 'COUNT(*)'),
            validator::get_warnings()
        );
    }

    /**
     * A well-formed %%LINK()%% token warns about nothing — the warning must not fire on the happy path.
     */
    public function test_valid_link_token_produces_no_warning(): void {
        validator::validate("SELECT %%LINK(u.id, '/user/view.php?id={}')%% AS profile FROM {user} u");
        $this->assertSame([], validator::get_warnings());
    }

    /**
     * A `/*` in one string literal and a `*` `/` in a later one must not pair up as a block comment.
     *
     * Stripping block comments before string literals blanks everything between the two literals,
     * hiding the subquery on the denied config table from every denylist scan.
     */
    public function test_comment_markers_in_strings_cannot_hide_denied_table(): void {
        $this->resetAfterTest();
        set_config('denytables', validator::default_denytables(), 'report_sql');

        $this->expectException(\moodle_exception::class);
        validator::validate("SELECT '/*' AS a, (SELECT value FROM {config} LIMIT 1) AS b, '*/' AS c FROM {user}");
    }

    /**
     * Functions that run SQL held in a string must be rejected, since the string hides the table from the denylist.
     *
     * The E'' escape spells "config" as \x63onfig, so the table name never appears in the SQL text.
     */
    public function test_query_to_xml_cannot_run_dynamic_sql(): void {
        $this->resetAfterTest();
        set_config('denytables', validator::default_denytables(), 'report_sql');

        $this->expectException(\moodle_exception::class);
        validator::validate("SELECT query_to_xml(E'select * from mdl_\\x63onfig', true, true, '') FROM {user}");
    }

    /**
     * Calls hidden in nested expressions, quoted names and FROM must also be rejected.
     *
     * @return array
     */
    public static function denied_function_provider(): array {
        return [
            'qualified quoted' => ["SELECT pg_catalog.\"query_to_xml\"('select 1', true, true, '')"],
            'nested' => ["SELECT COALESCE((SELECT query_to_xml('select 1', true, true, '')), NULL)"],
            'from function' => ["SELECT * FROM query_to_xml('select 1', true, true, '')"],
            'comment markers' => ["SELECT '/*' AS a, query_to_xml('select 1', true, true, '') AS b, '*/' AS c"],
            'table exporter' => ["SELECT table_to_xml('config', true, true, '')"],
            'schema exporter' => ["SELECT schema_to_xml('public', true, true, '')"],
            'database exporter' => ["SELECT database_to_xml(true, true, '')"],
            'cursor exporter' => ["SELECT cursor_to_xml('cursorname', 1, true, true, '')"],
            'query schema' => ["SELECT QUERY_TO_XMLSCHEMA('select 1', true, true, '')"],
            'query and schema' => ["SELECT query_to_xml_and_xmlschema('select 1', true, true, '')"],
        ];
    }

    /**
     * Forbidden functions fail through the shared entry point on both database families.
     *
     * The cases are looped over rather than using a data provider so the test behaves the same on
     * PHPUnit 9.6 (Moodle 4.5) and PHPUnit 11 (Moodle 5.x).
     */
    public function test_denied_function(): void {
        foreach (self::denied_function_provider() as $casename => [$sql]) {
            try {
                validator::validate($sql);
                $this->fail('Expected function call to be rejected: ' . $casename);
            } catch (\moodle_exception $e) {
                $this->assertSame('errdeniedfunction', $e->errorcode, (string) $casename);
            }
        }
    }

    /**
     * Names in literals, comments and aliases are not function calls.
     */
    public function test_function_policy_preserves_plain_xml_and_names(): void {
        $this->assertNotEmpty(validator::validate("SELECT 'query_to_xml(' AS label /* query_to_xml() */"));
        $this->assertNotEmpty(validator::validate('SELECT 1 AS query_to_xml'));
        $this->assertNotEmpty(validator::validate("SELECT xmlconcat('<a/>'::xml, '<b/>'::xml) AS result"));
    }

    /**
     * Comment and quoting tricks, as MySQL reads them (the only dialect which needs the comments removed for parsing)
     *
     * @return array[] [sql, expected result with comments replaced by a space]
     */
    public static function strip_comments_provider(): array {
        return [
            'line comment' => ["SELECT 1 -- x", "SELECT 1  "],
            'line comment with tab' => ["SELECT 1 --\tx\nFROM t", "SELECT 1  \nFROM t"],
            'line comment at end of input' => ["SELECT 1 --", "SELECT 1  "],
            'line comment with crlf' => ["SELECT 1 -- x\r\nFROM t", "SELECT 1  \nFROM t"],
            'hash comment' => ["SELECT 1 # x\nFROM t", "SELECT 1  \nFROM t"],
            'dashes without space are arithmetic' => ["SELECT 1--1 FROM t", "SELECT 1--1 FROM t"],
            'dashes with letters are arithmetic' => ["SELECT 1--x INTO OUTFILE 'a'", "SELECT 1--x INTO OUTFILE 'a'"],
            'block comment as whitespace' => ["SELECT/**/1", "SELECT 1"],
            'block comment splitting a keyword' => ["SEL/**/ECT 1", "SEL ECT 1"],
            'multiline block comment' => ["SELECT 1 /* a\nb */ FROM t", "SELECT 1   FROM t"],
            'block comments do not nest' => ["SELECT 1 /* a /* b */ c */", "SELECT 1   c */"],
            'comment hiding a second statement' => ["SELECT 1 /* ; DROP TABLE t; */", "SELECT 1  "],
            'comment start inside a block comment' => ["SELECT /* -- */ 1", "SELECT   1"],
            'unterminated block comment is left alone' => ["SELECT 1 /* x", "SELECT 1 /* x"],
            'dashes in single quotes' => ["SELECT '-- x' FROM t", "SELECT '-- x' FROM t"],
            'hash in single quotes' => ["SELECT '# x' FROM t", "SELECT '# x' FROM t"],
            'block comment in single quotes' => ["SELECT '/* x */' FROM t", "SELECT '/* x */' FROM t"],
            'dashes in double quotes' => ['SELECT "-- x" FROM t', 'SELECT "-- x" FROM t'],
            'comment markers in backticks' => ["SELECT `a -- /* #` FROM t", "SELECT `a -- /* #` FROM t"],
            'doubled single quote' => ["SELECT 'it''s -- not' FROM t -- yes", "SELECT 'it''s -- not' FROM t  "],
            'backslash escaped quote' => ["SELECT 'it\\'s -- not' FROM t -- yes", "SELECT 'it\\'s -- not' FROM t  "],
            'quote in a comment' => ["SELECT 1 -- it's\nFROM t", "SELECT 1  \nFROM t"],
            'quote in a block comment' => ["SELECT /* ' */ 1 /* ' */", "SELECT   1  "],
            'string after a comment' => ["SELECT 1 /* a */, '/* b */'", "SELECT 1  , '/* b */'"],
        ];
    }

    /**
     * Comments are removed, but not when they are inside strings or quoted identifiers
     *
     * The cases are looped over rather than using a data provider so the test behaves the same on
     * PHPUnit 9.6 (Moodle 4.5) and PHPUnit 11 (Moodle 5.x).
     */
    public function test_strip_comments(): void {
        foreach (self::strip_comments_provider() as $casename => [$sql, $expected]) {
            $this->assertSame($expected, validator::strip_comments($sql), (string) $casename);
        }
    }

    /**
     * MySQL runs executable comments, which the parser would not see
     *
     * The cases are looped over rather than using a data provider so the test behaves the same on
     * PHPUnit 9.6 (Moodle 4.5) and PHPUnit 11 (Moodle 5.x).
     */
    public function test_strip_comments_rejects_executable_comments(): void {
        foreach (self::executable_comments_provider() as $casename => [$sql]) {
            try {
                validator::strip_comments($sql);
                $this->fail('Expected exception for ' . $casename);
            } catch (\moodle_exception $e) {
                $this->assertInstanceOf(\moodle_exception::class, $e, (string) $casename);
            }
        }
    }

    /**
     * Executable comment variants
     *
     * @return string[][]
     */
    public static function executable_comments_provider(): array {
        return [
            'versioned' => ['SELECT /*!50000 1 */ FROM t'],
            'unversioned' => ['SELECT /*! 1 */ FROM t'],
            'after a string' => ["SELECT 'a' /*!50000 , 2 */ FROM t"],
            'after a line comment' => ["SELECT 1 -- x\n/*! , 2 */"],
        ];
    }
}
