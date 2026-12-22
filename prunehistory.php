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
 * Trim prototype change histories back to their most recent versions.
 *
 * @package   local_coderunner_manager
 * @copyright 2026 Richard Lobb, The University of Canterbury
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_coderunner_manager\prototype_repository;

require_once(__DIR__ . '/../../config.php');
// The repository resolves chains through the question type's classes.
require_once($CFG->dirroot . '/question/type/coderunner/questiontype.php');

// The page is its own dry run. Design section 9 asks for a prune script "like
// the existing script for removing old question versions", and that one offers
// a preview button beside a delete button. Here the table of what would go
// *is* the page: nobody can reach the button without having been shown the
// count, which is the property the preview button exists to give.
// Changing how many to keep re-shows it, so the number can be tried before it
// is used.
//
// Scoped like the library it is reached from: with a course id it trims that
// course's own prototypes, and a teacher who may manage prototypes there may
// do it -- a type they wrote and have edited a dozen times is theirs to tidy,
// and pruning its history is strictly less than the deletion they can already
// perform. Without one it is the site's own library plus every course's, which
// is a maintenance pass over the installation and stays with administrators.
$courseid = optional_param('courseid', 0, PARAM_INT);
$sitewide = !$courseid || $courseid == SITEID;
if ($sitewide) {
    require_login();
    $context = context_system::instance();
} else {
    require_login($courseid);
    $context = context_course::instance($courseid);
}
require_capability('qtype/coderunner:management', $context);
if ($sitewide && !is_siteadmin()) {
    throw new moodle_exception('siteprototypesareadminonly', 'local_coderunner_manager');
}

/** @var int How many versions to keep when the page is first opened. */
const DEFAULT_KEEP = 10;

$keep = max(1, optional_param('keep', DEFAULT_KEEP, PARAM_INT));
$confirm = optional_param('confirm', 0, PARAM_BOOL);

$scopeparams = $sitewide ? [] : ['courseid' => $courseid];
$url = new moodle_url('/local/coderunner_manager/prunehistory.php', $scopeparams);
$listurl = new moodle_url('/local/coderunner_manager/index.php', $scopeparams);

$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_title(get_string('prunehistory', 'local_coderunner_manager'));
$PAGE->set_heading(get_string('prunehistory', 'local_coderunner_manager'));
$PAGE->navbar->add(get_string('prototypelist', 'local_coderunner_manager'), $listurl);
$PAGE->navbar->add(get_string('prunehistory', 'local_coderunner_manager'));

$repo = new prototype_repository();

// Site-wide, every prototype on the site with the course libraries included,
// because the maintenance pass is over the whole installation and a history
// that has grown is as likely to be a course's as the site's. In a course,
// only what that course owns -- not what `list_for_course()` would add, since
// the site prototypes it may build on are not its to trim.
$prototypes = $sitewide
    ? $repo->all_prototypes()
    : $repo->owned_by_course($courseid);

if ($confirm) {
    require_sesskey();

    $done = $sitewide
        ? $repo->prune_all_histories($keep)
        : $repo->prune_histories_for_course($courseid, $keep);

    redirect(
        new moodle_url($url, $scopeparams + ['keep' => $keep]),
        $done['versions'] > 0
            ? get_string('prunehistorydone', 'local_coderunner_manager', (object) [
                'versions' => $done['versions'],
                'prototypes' => $done['prototypes'],
            ])
            : get_string('prunehistorynothing', 'local_coderunner_manager'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// What a prune would remove, per prototype. Only the rows with something to
// lose are listed: a table of every prototype saying "0" buries the answer.
$rows = [];
$total = 0;
foreach ($prototypes as $prototype) {
    $prunable = $repo->prunable_versions($prototype->id, $keep);
    if (!$prunable) {
        continue;
    }
    $total += count($prunable);
    $rows[] = [
        'prototype' => $prototype,
        'going' => count($prunable),
        'remaining' => count($repo->history($prototype->id)) - count($prunable),
        'oldest' => end($prunable)->version,
        'newest' => reset($prunable)->version,
    ];
}

echo $OUTPUT->header();
echo html_writer::tag('p', get_string('prunehistory_intro', 'local_coderunner_manager'));
if (!$sitewide) {
    // Worth saying, because the library this page is reached from lists the
    // site prototypes alongside the course's own, so their absence here would
    // otherwise read as a fault.
    echo html_writer::tag('p', get_string('prunehistory_intro_course', 'local_coderunner_manager'));
}

// The control for how many to keep, which re-renders the table rather than
// pruning: a GET, because looking costs nothing and the result is worth a
// bookmark.
echo html_writer::start_tag('form', ['method' => 'get', 'action' => $url->out(false), 'class' => 'mb-3']);
if (!$sitewide) {
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'courseid', 'value' => $courseid]);
}
echo html_writer::tag('label', get_string('prunehistorykeep', 'local_coderunner_manager'), [
    'for' => 'id_keep',
    'class' => 'me-2',
]);
echo html_writer::empty_tag('input', [
    'type' => 'number',
    'name' => 'keep',
    'id' => 'id_keep',
    'value' => $keep,
    'min' => 1,
    'class' => 'form-control d-inline-block w-auto me-2',
]);
echo html_writer::tag('button', get_string('prunehistoryrecount', 'local_coderunner_manager'), [
    'type' => 'submit',
    'class' => 'btn btn-secondary',
]);
echo html_writer::end_tag('form');

if (!$rows) {
    echo $OUTPUT->notification(
        get_string('prunehistorynothing', 'local_coderunner_manager'),
        'notifymessage'
    );
    echo $OUTPUT->single_button($listurl, get_string('back'), 'get');
    echo $OUTPUT->footer();
    exit;
}

$table = new html_table();
$table->attributes['class'] = 'table table-sm table-striped';
$table->head = array_merge(
    [get_string('headerprototype', 'local_coderunner_manager')],
    $sitewide ? [get_string('headerscope', 'local_coderunner_manager')] : [],
    [
        get_string('prunehistoryremoving', 'local_coderunner_manager'),
        get_string('prunehistoryremaining', 'local_coderunner_manager'),
    ]
);
foreach ($rows as $row) {
    $prototype = $row['prototype'];
    $table->data[] = array_merge(
        [
            html_writer::link(
                new moodle_url('/local/coderunner_manager/edit.php', ['id' => $prototype->id]),
                s($prototype->name)
            ),
        ],
        // Constant in a course, where every row is that course's own.
        $sitewide
            ? [
                $prototype->is_site_prototype()
                    ? get_string('scopesite', 'local_coderunner_manager')
                    : format_string($DB->get_field('course', 'shortname', ['id' => $prototype->courseid])),
            ]
            : [],
        [
            get_string('prunehistoryrange', 'local_coderunner_manager', (object) [
                'count' => $row['going'],
                'from' => $row['oldest'],
                'to' => $row['newest'],
            ]),
            $row['remaining'],
        ]
    );
}
echo html_writer::table($table);

echo $OUTPUT->notification(
    get_string('prunehistorywarning', 'local_coderunner_manager', (object) [
        'versions' => $total,
        'prototypes' => count($rows),
    ]),
    \core\output\notification::NOTIFY_WARNING
);

echo html_writer::div(
    $OUTPUT->single_button(
        new moodle_url($url, $scopeparams + ['keep' => $keep, 'confirm' => 1, 'sesskey' => sesskey()]),
        get_string('prunehistorybutton', 'local_coderunner_manager')
    ) . $OUTPUT->single_button($listurl, get_string('cancel'), 'get'),
    'd-flex gap-2'
);

echo $OUTPUT->footer();
