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
 * Export API help page: the exact URLs and parameters for downloading one report's rows.
 *
 * @package    report_sql
 * @author     Brendan Heywood <brendan@catalyst-au.net>
 * @copyright  2026 Catalyst IT
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');

use report_sql\local\query;

$id = required_param('id', PARAM_INT);

require_login();
report_sql_require_enabled();

$context = context_system::instance();
$url = new moodle_url('/report/sql/export_api.php', ['id' => $id]);
$PAGE->set_context($context);
$PAGE->set_url($url);
$PAGE->set_pagelayout('report');

$q = query::get($id);
$rec = $q->record();

// Same denial for "unpublished" and "not allowed" so draft queries are not discoverable.
if (!$q->current_user_can_view_report()) {
    throw new moodle_exception('nopermissions', 'error', '', get_string('exportapi', 'report_sql'));
}

$name = format_string($rec->name);
$PAGE->navbar->add(get_string('pluginname', 'report_sql'), new moodle_url('/report/sql/index.php'));
if (!empty($rec->reportid)) {
    $PAGE->navbar->add($name, new moodle_url('/reportbuilder/view.php', ['id' => (int) $rec->reportid]));
} else {
    $PAGE->navbar->add($name);
}
$PAGE->navbar->add(get_string('exportapi', 'report_sql'));
$PAGE->set_title(get_string('exportapi:title', 'report_sql', $name));
$PAGE->set_heading($name);

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('exportapi:title', 'report_sql', $name));
echo html_writer::div(
    html_writer::link(
        new moodle_url('/report/sql/index.php'),
        get_string('back'),
        ['class' => 'btn btn-secondary']
    ),
    'mb-3'
);

if (!$q->download_visible()) {
    echo $OUTPUT->notification(get_string('exportapi:unavailable', 'report_sql'), 'warning');
    echo $OUTPUT->footer();
    exit;
}

$enabled = array_keys(core_plugin_manager::instance()->get_enabled_plugins('dataformat'));
$base = $CFG->wwwroot . '/%s/' . $context->id . '/report_sql/download/' . (int) $id;
$browserurl = sprintf($base, 'pluginfile.php');
$wsurl = sprintf($base, 'webservice/pluginfile.php') . '?token=YOURTOKEN';
$curl = 'curl ' . escapeshellarg($wsurl);

echo html_writer::tag('p', get_string('exportapi:intro', 'report_sql', $name));

echo $OUTPUT->heading(get_string('exportapi:urlws', 'report_sql'), 3);
echo html_writer::tag('pre', s($wsurl), ['class' => 'border rounded p-3 bg-light']);
echo $OUTPUT->heading(get_string('exportapi:curl', 'report_sql'), 3);
echo html_writer::tag('pre', s($curl), ['class' => 'border rounded p-3 bg-light']);
echo $OUTPUT->heading(get_string('exportapi:urlbrowser', 'report_sql'), 3);
echo html_writer::tag('pre', s($browserurl), ['class' => 'border rounded p-3 bg-light']);

echo $OUTPUT->heading(get_string('exportapi:params', 'report_sql'), 3);
$table = new html_table();
$table->attributes['class'] = 'generaltable';
$table->head = [get_string('name'), get_string('description')];
$table->data = [
    [html_writer::tag('code', 'token'), s(get_string('exportapi:paramtoken', 'report_sql'))],
    [html_writer::tag('code', 'dataformat'), get_string('exportapi:paramdataformat', 'report_sql', (object) [
        'url' => (new moodle_url('/admin/settings.php', ['section' => 'managedataformats']))->out(),
        'default' => s((string) reset($enabled)),
        'formats' => s(implode(', ', $enabled)),
    ])],
];
echo html_writer::table($table);

echo $OUTPUT->heading(get_string('exportapi:token', 'report_sql'), 3);
$serviceid = $DB->get_field('external_services', 'id', ['shortname' => 'report_sql_export']);
$tokensteplinks = [
    1 => new moodle_url('/admin/settings.php', ['section' => 'webservicesoverview']),
    2 => new moodle_url('/admin/webservice/service_users.php', ['id' => (int) $serviceid]),
    3 => new moodle_url('/admin/webservice/tokens.php', ['action' => 'create']),
];
echo html_writer::tag('ol', implode('', array_map(
    static fn(int $n): string => html_writer::tag(
        'li',
        get_string("exportapi:tokenstep{$n}", 'report_sql', s($tokensteplinks[$n]->out()))
    ),
    [1, 2, 3]
)));

echo $OUTPUT->footer();
