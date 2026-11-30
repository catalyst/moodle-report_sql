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

/**
 * Replace block_configurable_reports block instances with block_sqlreports instances.
 *
 * Run after importing the Configurable Reports (import_cr.php). Works from database rows only,
 * so it still runs once the Configurable Reports plugin code has been removed. Safe to re-run.
 *
 * Usage (from Moodle root):
 *   php report/sql/cli/migrate_cr_blocks.php --dry-run
 *   php report/sql/cli/migrate_cr_blocks.php
 *
 * @package   report_sql
 * @copyright 2026 Marcus Green
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

[$options, $unrecognised] = cli_get_params(
    ['help' => false, 'dry-run' => false],
    ['h' => 'help']
);

if ($unrecognised) {
    cli_error(get_string('cliunknowoption', 'core_admin', implode("\n  ", $unrecognised)));
}

if ($options['help']) {
    cli_writeln(<<<'HELP'
Replace block_configurable_reports blocks with block_sqlreports blocks.

Each old block becomes one block_sqlreports block in "list" display mode, in the same
region/weight/page pattern, keeping its title and its course/global report list settings.
Imported queries are drafts: publish them and set an audience so they appear in the list.
BCR permissions are not migrated.

Options:
  -h, --help   Print this help.
  --dry-run    Show what would change without writing.
HELP);
    exit(0);
}

$result = \report_sql\local\cr_block_migrate::migrate((bool) $options['dry-run']);

foreach ($result['blocks'] as $info) {
    $detail = $info['status'] === 'migrated' ? count($info['created']) . ' new block(s)' : $info['reason'];
    cli_writeln("Block {$info['id']}: {$info['status']} - {$detail}");
}
if ($result['drafts']) {
    cli_writeln('Queries still needing publishing: ' . implode(', ', $result['drafts']));
}
if ($options['dry-run']) {
    cli_writeln('Dry run: nothing was changed.');
}
