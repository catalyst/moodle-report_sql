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

/**
 * Render the bundled user documentation (docs/userdocs.md) in the browser.
 *
 * @package   report_sql
 * @copyright 2026 Marcus Green
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

require_once($CFG->libdir . '/adminlib.php');

$context = context_system::instance();

// Registered in the admin tree (settings.php) under the SQL Report category, gated by report/sql:author,
// so only authors get the page and the primary/secondary navigation and breadcrumb are set.
admin_externalpage_setup('report_sql_docs', '', null, new moodle_url('/report/sql/docs.php'));
$PAGE->add_body_class('limitedwidth');
$PAGE->set_title(get_string('userdocs', 'report_sql'));
$PAGE->set_heading(get_string('reportsources', 'report_sql'));

$markdown = file_get_contents(__DIR__ . '/docs/userdocs.md');

// The markdown references images by bare filename (e.g. logo.png); they live in docs/. Rewrite both
// markdown image syntax ![alt](file.png) and raw <img src="file.png"> to absolute plugin URLs so they
// resolve once the doc is served from docs.php rather than the docs/ directory.
$docsbase = (new moodle_url('/report/sql/docs/'))->out(false);
$markdown = preg_replace_callback(
    '/!\[([^\]]*)\]\((?!https?:\/\/)([^)]+)\)/',
    function ($m) use ($docsbase) {
        return '![' . $m[1] . '](' . $docsbase . ltrim($m[2], '/') . ')';
    },
    $markdown
);
$markdown = preg_replace_callback(
    '/<img\b([^>]*?)\bsrc="(?!https?:\/\/)([^"]+)"/i',
    function ($m) use ($docsbase) {
        return '<img' . $m[1] . 'src="' . $docsbase . ltrim($m[2], '/') . '"';
    },
    $markdown
);

echo $OUTPUT->header();
$html = format_text($markdown, FORMAT_MARKDOWN, ['context' => $context, 'noclean' => true]);

// Moodle's markdown renderer emits headings without id attributes, so the in-page table-of-contents
// anchors (GitHub-style #slug links) have nothing to jump to. Inject a GitHub-compatible slug id on
// every heading so the TOC and cross-references work. GitHub's slugger: lowercase, drop anything that
// is not a letter/number/space/hyphen, then spaces -> hyphens; duplicate slugs get a -1, -2 … suffix.
$seen = [];
$slugger = function (string $text) use (&$seen): string {
    $text = html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8');
    $slug = strtolower(trim($text));
    $slug = preg_replace('/[^\p{L}\p{N} \-]+/u', '', $slug); // Drop punctuation (keep spaces/hyphens).
    $slug = str_replace(' ', '-', $slug);
    $base = $slug;
    $i = 0;
    while (isset($seen[$slug])) {
        $slug = $base . '-' . (++$i);
    }
    $seen[$slug] = true;
    return $slug;
};
$html = preg_replace_callback(
    '/<h([1-6])>(.*?)<\/h\1>/s',
    function ($m) use ($slugger) {
        return '<h' . $m[1] . ' id="' . s($slugger($m[2])) . '">' . $m[2] . '</h' . $m[1] . '>';
    },
    $html
);

// The "Contents" list stays where it is in the document, below the logo and intro, as the inline copy. A
// second copy is added to float in the left margin when the page has room for it (as in mod_cms's type edit
// page): absolutely positioned outside a relative wrapper, sticky within it. The report_sql/docs_toc module
// detects the room and toggles between the two copies (see styles.css).
$floating = '';
if (preg_match('/<h2 id="contents">.*?<\/ol>(\s*<hr\s*\/?>)?/s', $html, $m)) {
    $toc = preg_replace('/<hr\s*\/?>\s*$/', '', $m[0]);
    // The inline copy carries the rule after the list, so hiding it leaves a single divider.
    $html = str_replace($m[0], html_writer::div($m[0], 'rs-docs-toc-inline'), $html);
    $floating = html_writer::tag(
        'nav',
        html_writer::div($toc, 'position-sticky overflow-auto', ['style' => 'top: 9rem; max-height: calc(100vh - 10rem);']),
        [
            'class' => 'rs-docs-toc position-absolute top-0 bottom-0 end-100 me-3',
            'style' => 'width: 16rem;',
            'aria-label' => get_string('userdocs', 'report_sql'),
        ]
    );
    $PAGE->requires->js_call_amd('report_sql/docs_toc', 'init');
}
echo html_writer::div(
    $floating . $OUTPUT->box($html, 'generalbox rs-docs'),
    'position-relative',
    ['data-region' => 'rs-docs']
);
echo $OUTPUT->footer();
