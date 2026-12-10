<?php
// This file is part of CodeRunner - http://coderunner.org.nz
//
// CodeRunner is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// CodeRunner is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with CodeRunner.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Move selected questions from one CodeRunner question type to another.
 *
 * Open item 25. Reached from the two *what depends on this* pages, which carry
 * the selection here: whole courses from the usage report, or named questions
 * from the per-course list. Both arrive as question bank entry ids, because an
 * entry is what survives a question being edited between two requests.
 *
 * @package   local_coderunner_manager
 * @copyright 2026 Richard Lobb, The University of Canterbury
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_coderunner_manager\prototype_candidates;
use local_coderunner_manager\prototype_repository;
use local_coderunner_manager\scope_picker;
use local_coderunner_manager\reparenter;

require_once(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/question/type/coderunner/questiontype.php');

$id = required_param('id', PARAM_INT);
$courseid = optional_param('courseid', 0, PARAM_INT);
// Where to go back to, which is whichever of the two reports sent us here.
// A negative default rather than null, because `optional_param()` wants three
// arguments and because zero is a real course id here -- it is what the report
// calls the question banks that belong to no course, so it cannot double as
// "the usage report sent us".
$incourse = optional_param('incourse', -1, PARAM_INT);
$incourse = $incourse < 0 ? null : $incourse;
$target = optional_param('target', 0, PARAM_INT);
$confirm = optional_param('confirm', 0, PARAM_BOOL);
$entryids = array_map('intval', optional_param_array('entries', [], PARAM_INT));
// The usage report selects whole courses rather than named questions, and a
// course can hold thousands of them: posting one hidden field per question
// would be a long way past `max_input_vars` and would make the selection
// unreadable in the bargain. So that page posts course ids and they are
// expanded here, against the library as it is now.
$courseids = array_map('intval', optional_param_array('courses', [], PARAM_INT));

$repo = new prototype_repository();

require_login($courseid ?: null);
$context = $courseid ? context_course::instance($courseid) : context_system::instance();
require_capability('qtype/coderunner:management', $context);
require_sesskey();

$scope = $courseid ? ['courseid' => $courseid] : [];
$listurl = new moodle_url('/local/coderunner_manager/index.php', $scope);
$usageurl = new moodle_url('/local/coderunner_manager/usage.php', ['id' => $id] + $scope);
$backurl = $incourse === null
    ? $usageurl
    : new moodle_url('/local/coderunner_manager/questions.php', ['id' => $id, 'incourse' => $incourse] + $scope);

$prototype = $repo->get($id);
if ($prototype === null) {
    redirect(
        $listurl,
        get_string('prototypenotfound', 'local_coderunner_manager', $id),
        null,
        \core\output\notification::NOTIFY_ERROR
    );
}

// A course selection, expanded to the questions it stands for. Only the direct
// dependants: a question that depends through a child prototype is not a
// question of this type, which is {@see reparenter}'s rule and is applied here
// too so that the count the next page shows is the count that will move.
if (!$entryids && $courseids) {
    foreach ($courseids as $selectedcourse) {
        foreach ($repo->dependant_questions($id, $selectedcourse) as $row) {
            if ((int) $row->prototypeid === $id) {
                $entryids[] = (int) $row->entryid;
            }
        }
    }
    $entryids = array_values(array_unique($entryids));
}

// Nothing ticked. Said rather than shown as an empty table, because an empty
// selection is a slip and the remedy is on the page they came from.
if (!$entryids) {
    redirect(
        $backurl,
        get_string('reparentnoneselected', 'local_coderunner_manager'),
        null,
        \core\output\notification::NOTIFY_WARNING
    );
}

$url = new moodle_url('/local/coderunner_manager/reparent.php', ['id' => $id] + $scope);
$title = get_string('reparenttitle', 'local_coderunner_manager', $prototype->name);

$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_title($title);
$PAGE->set_heading($title);
$PAGE->navbar->add(get_string('prototypelist', 'local_coderunner_manager'), $listurl);
$PAGE->navbar->add(get_string('usageof', 'local_coderunner_manager', $prototype->name), $usageurl);
$PAGE->navbar->add(get_string('reparentnav', 'local_coderunner_manager'));

$reparenter = new reparenter($repo);

/**
 * The hidden fields that carry the selection through each step.
 *
 * @param int $id the source prototype.
 * @param array $scope the viewer's browsing scope.
 * @param int|null $incourse the course the questions page was listing, if any.
 * @param int[] $entryids the selection.
 * @return string the rendered inputs.
 */
function reparent_hidden_fields(int $id, array $scope, ?int $incourse, array $entryids): string {
    $out = '';
    $fields = ['id' => $id, 'sesskey' => sesskey()] + $scope;
    if ($incourse !== null) {
        $fields['incourse'] = $incourse;
    }
    foreach ($fields as $name => $value) {
        $out .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $name, 'value' => $value]);
    }
    foreach ($entryids as $entryid) {
        $out .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'entries[]', 'value' => $entryid]);
    }

    return $out;
}

// Step 3 of 3: the author has seen the plan and said yes.
if ($confirm && $target) {
    $done = $reparenter->apply($id, $target, $entryids);
    if ($done['problem'] !== null) {
        redirect(
            $backurl,
            get_string($done['problem'], 'local_coderunner_manager'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
    $to = $repo->get($target);
    redirect(
        $backurl,
        get_string('reparentdone', 'local_coderunner_manager', (object) [
            'count' => $done['moved'],
            'name' => $to ? $to->name : '',
        ]),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

echo $OUTPUT->header();

// Step 1 of 3: which question type to move them to. The menu is the picker's
// own, so what may be chosen here is what may be chosen in the question editor
// -- the source itself excepted, since moving a question to where it already is
// would be a no-op the plan would have to explain.
if (!$target) {
    // Built by the picker the prototype editor and the question form both use,
    // rather than assembled here: it is the one place that spells the library's
    // group headings and its indentation, so the menu an author chooses a
    // target from looks like the menu they choose a parent from. The source and
    // everything below it are excluded, which is the same exclusion the
    // prototype editor makes to stop a prototype inheriting from itself -- and
    // it means the menu cannot offer a choice {@see reparenter::plan()} would
    // then refuse.
    $excluded = array_merge([$id], $repo->descendant_ids($id));
    $picker = new scope_picker('target', 'targetcourse', $excluded, new prototype_candidates($repo));
    $menucourse = $courseid ?: (int) SITEID;
    // `html_writer::select()` does not take option groups as
    // [heading => options]. Each group must be a *one-entry array* whose key is
    // the heading, because it reads them as `select_optgroup(key($label),
    // current($label))` -- hand it a map and it takes the first option's id for
    // the heading and the first label for the options, then fails trying to
    // iterate a string.
    $options = [];
    foreach ($picker->optgroups($menucourse, null, $menucourse) as $heading => $groupoptions) {
        $options[] = [$heading => $groupoptions];
    }

    echo html_writer::tag('p', get_string('reparentchooseintro', 'local_coderunner_manager', (object) [
        'count' => count($entryids),
        'name' => s($prototype->name),
    ]));

    if (!$options) {
        echo $OUTPUT->notification(
            get_string('reparentnotargets', 'local_coderunner_manager'),
            \core\output\notification::NOTIFY_WARNING
        );
        echo html_writer::tag('p', html_writer::link($backurl, get_string('back')));
        echo $OUTPUT->footer();
        exit;
    }

    echo html_writer::tag(
        'form',
        reparent_hidden_fields($id, $scope, $incourse, $entryids)
            . html_writer::div(
                html_writer::label(
                    get_string('reparenttargetlabel', 'local_coderunner_manager'),
                    'reparent-target'
                )
                . html_writer::select($options, 'target', '', ['' => 'choosedots'], ['id' => 'reparent-target']),
                'mb-3'
            )
            . html_writer::div(
                html_writer::tag(
                    'button',
                    get_string('continue'),
                    ['type' => 'submit', 'class' => 'btn btn-primary']
                ) . html_writer::link($backurl, get_string('cancel'), ['class' => 'btn btn-secondary']),
                'd-flex gap-2'
            ),
        ['method' => 'post', 'action' => $url->out(false)]
    );

    echo $OUTPUT->footer();
    exit;
}

// Step 2 of 3: what it would do.
$plan = $reparenter->plan($id, $target, $entryids);

if ($plan['problem'] !== null) {
    echo $OUTPUT->notification(
        get_string($plan['problem'], 'local_coderunner_manager'),
        \core\output\notification::NOTIFY_ERROR
    );
    echo html_writer::tag('p', html_writer::link($backurl, get_string('back')));
    echo $OUTPUT->footer();
    exit;
}

echo html_writer::tag('p', get_string('reparentplanintro', 'local_coderunner_manager', (object) [
    'count' => count($plan['movable']),
    'from' => s($plan['source']->name),
    'to' => s($plan['target']->name),
]));

if ($plan['movable']) {
    $table = new html_table();
    $table->attributes['class'] = 'table table-sm table-striped';
    $table->head = [
        get_string('usagequestion', 'local_coderunner_manager'),
        get_string('usagecategory', 'local_coderunner_manager'),
    ];
    foreach ($plan['movable'] as $row) {
        $table->data[] = [s($row->name), s($row->categoryname)];
    }
    echo html_writer::table($table);
} else {
    echo $OUTPUT->notification(
        get_string('reparentnothingmovable', 'local_coderunner_manager'),
        \core\output\notification::NOTIFY_WARNING
    );
}

if ($plan['withheld']) {
    echo $OUTPUT->notification(
        get_string('reparentwithheld', 'local_coderunner_manager', count($plan['withheld'])),
        \core\output\notification::NOTIFY_WARNING
    );
}

// Item 25's compatibility check, as a warning and not a gate: see
// reparenter::differences() for why it cannot be a gate.
if ($plan['differences']) {
    echo $OUTPUT->heading(get_string('reparentdifferences', 'local_coderunner_manager'), 3);
    echo html_writer::tag('p', get_string('reparentdifferencesintro', 'local_coderunner_manager'));
    $difftable = new html_table();
    $difftable->attributes['class'] = 'table table-sm';
    $difftable->head = [
        get_string('reparentfield', 'local_coderunner_manager'),
        s($plan['source']->name),
        s($plan['target']->name),
    ];
    foreach ($plan['differences'] as $field => $values) {
        $difftable->data[] = [s($field), s($values['from']), s($values['to'])];
    }
    echo html_writer::table($difftable);
} else {
    echo $OUTPUT->notification(
        get_string('reparentnodifferences', 'local_coderunner_manager'),
        'notifymessage'
    );
}

if (!$plan['movable']) {
    echo html_writer::tag('p', html_writer::link($backurl, get_string('back')));
    echo $OUTPUT->footer();
    exit;
}

echo html_writer::tag(
    'form',
    reparent_hidden_fields($id, $scope, $incourse, $entryids)
        . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'target', 'value' => $target])
        . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'confirm', 'value' => 1])
        . html_writer::div(
            html_writer::tag(
                'button',
                get_string('reparentconfirmbutton', 'local_coderunner_manager'),
                ['type' => 'submit', 'class' => 'btn btn-primary']
            ) . html_writer::link($backurl, get_string('cancel'), ['class' => 'btn btn-secondary']),
            'd-flex gap-2'
        ),
    ['method' => 'post', 'action' => $url->out(false)]
);

echo $OUTPUT->footer();
