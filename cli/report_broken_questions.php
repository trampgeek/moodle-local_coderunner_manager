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
 * Report the questions whose prototype cannot be resolved, and why.
 *
 * A question with a null `prototypeid` is broken: it reports *Missing or broken
 * prototype* when attempted and shows a banner in the editor. The name it is
 * asking for is in `coderunnertype`, and what can be done about it depends on
 * what holds that name, which is what this prints. Three answers come up:
 *
 *  - **Nothing holds the name.** Create a prototype called that and every
 *    question waiting for it resolves on the spot
 *    ({@see \local_coderunner_manager\prototype_installer::sweep_for_new_name()}).
 *  - **A prototype of the name exists, but only in some other course.** A name
 *    match across courses is deliberately not followed, because a question is
 *    built on another course's prototype only by an author's choice. Create one
 *    in the asking course or at site scope, or point the questions at the
 *    prototype they should use.
 *  - **The name is wrong**, which no amount of installing will mend: the
 *    question wants a type it never had. Either choose the right type in the
 *    question's own form, or -- for many questions at once -- create a
 *    prototype of the wrong name whose parent is the right one, so that the
 *    sweep adopts it for all of them.
 *
 * There is deliberately no link to this from the management pages. It answers a
 * question an administrator has to know enough to ask, and its output is a
 * diagnosis rather than an action.
 *
 * Reports only. Nothing here writes.
 *
 * Usage:
 *   php report_broken_questions.php [--courseid=N] [--questions]
 *
 * @package   local_coderunner_manager
 * @copyright 2026 Richard Lobb, The University of Canterbury
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require_once(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');
// The question type's prototype_contexts() lives in questiontype.php rather
// than in its classes/ directory, so Moodle's class loader cannot find it: it
// is loaded only by whatever requires that file, and a CLI script has not.
require_once($CFG->dirroot . '/question/type/coderunner/questiontype.php');

use core_question\local\bank\question_version_status;
use local_coderunner_manager\prototype_repository;

[$options, $unrecognised] = cli_get_params(
    ['courseid' => 0, 'questions' => false, 'help' => false],
    ['c' => 'courseid', 'q' => 'questions', 'h' => 'help']
);

if ($options['help'] || $unrecognised) {
    cli_writeln("Report the questions whose prototype cannot be resolved, and why.

Grouped by the question type name each one is asking for, and within that by
the course the questions are in, because what holds a name is decided per
course. Nothing is written.

Options:
  -c, --courseid=N  Only questions in this course.
  -q, --questions   List each question, not just the counts.
  -h, --help        Print this help.
");
    exit(0);
}

/**
 * The CodeRunner 5 prototype questions of a name that a course can see.
 *
 * The same rules as `qtype_coderunner::get_prototype()`: hidden versions are
 * excluded both when finding each prototype's most recent version and when
 * matching it, so one deleted from the bank does not count.
 *
 * @param string $name the question type name.
 * @param int $courseid the course asking.
 * @return int how many it can see.
 */
function coderunner_visible_prototype_questions(string $name, int $courseid): int {
    global $DB;

    $contextids = \qtype_coderunner::prototype_contexts(\context_course::instance($courseid));
    if (!$contextids) {
        return 0;
    }
    [$incontexts, $params] = $DB->get_in_or_equal($contextids, SQL_PARAMS_NAMED, 'ctx');
    $params['name'] = $name;
    $params['hidden'] = question_version_status::QUESTION_STATUS_HIDDEN;
    $params['hidden2'] = question_version_status::QUESTION_STATUS_HIDDEN;

    return $DB->count_records_sql("
        SELECT COUNT(1)
          FROM {question_coderunner_options} qco
          JOIN {question} q ON qco.questionid = q.id
          JOIN {question_versions} qv ON qv.questionid = q.id
          JOIN {question_bank_entries} qbe ON qv.questionbankentryid = qbe.id
          JOIN {question_categories} qc ON qc.id = qbe.questioncategoryid
         WHERE (qv.version = (SELECT MAX(v.version)
                                FROM {question_versions} v
                               WHERE v.questionbankentryid = qbe.id
                                 AND v.status <> :hidden))
           AND qv.status <> :hidden2
           AND qco.prototypetype <> 0
           AND qco.coderunnertype = :name
           AND qc.contextid $incontexts", $params);
}

$rows = $DB->get_records_sql("
    SELECT qco.id, qco.questionid, qco.coderunnertype, qc.contextid, q.name,
           qv.version, qbe.id AS entryid,
           (SELECT MAX(v.version)
              FROM {question_versions} v
             WHERE v.questionbankentryid = qbe.id) AS latestversion
      FROM {question_coderunner_options} qco
      JOIN {question} q ON qco.questionid = q.id
      JOIN {question_versions} qv ON qv.questionid = q.id
      JOIN {question_bank_entries} qbe ON qv.questionbankentryid = qbe.id
      JOIN {question_categories} qc ON qc.id = qbe.questioncategoryid
     WHERE qco.prototypetype = 0 AND qco.prototypeid IS NULL
  ORDER BY qco.coderunnertype, qco.questionid");

// Grouped name => course => the versions asking for it there. The course is
// part of the grouping because the answer is: a name held at site scope serves
// every course, one held in a course serves only that course, and a question
// at system level has no course at all.
$wanted = [];
$coursenames = [];
foreach ($rows as $row) {
    $context = \context::instance_by_id((int) $row->contextid, IGNORE_MISSING);
    $coursecontext = $context ? $context->get_course_context(false) : false;
    $courseid = $coursecontext ? (int) $coursecontext->instanceid : 0;
    if ($options['courseid'] && $courseid !== (int) $options['courseid']) {
        continue;
    }
    if ($courseid && !isset($coursenames[$courseid])) {
        $coursenames[$courseid] = (string) $DB->get_field('course', 'shortname', ['id' => $courseid]);
    }
    $wanted[$row->coderunnertype][$courseid][] = $row;
}

if (!$wanted) {
    cli_writeln('No question is waiting for a prototype. Nothing to report.');
    exit(0);
}

$totalversions = 0;
$totalcurrent = 0;

foreach ($wanted as $name => $bycourse) {
    $prototypes = $DB->get_records(prototype_repository::PROTOTYPES, ['name' => $name], 'courseid');
    $prototypequestions = $DB->count_records_select(
        'question_coderunner_options',
        'prototypetype <> 0 AND coderunnertype = ?',
        [$name]
    );

    $versions = array_sum(array_map('count', $bycourse));
    $totalversions += $versions;
    cli_writeln(sprintf('%s: %d question version(s) with no prototype', $name, $versions));

    if ($prototypes) {
        $scopes = [];
        foreach ($prototypes as $prototype) {
            $scopes[] = $prototype->courseid == SITEID
                ? sprintf('site (id %d)', $prototype->id)
                : sprintf('course %d (id %d)', $prototype->courseid, $prototype->id);
        }
        cli_writeln('    prototypes of this name: ' . implode(', ', $scopes));
    } else {
        cli_writeln('    prototypes of this name: none');
    }
    if ($prototypequestions) {
        cli_writeln(sprintf(
            '    CodeRunner 5 prototype questions of this name, site-wide: %d',
            $prototypequestions
        ));
    }

    foreach ($bycourse as $courseid => $courserows) {
        $current = 0;
        foreach ($courserows as $row) {
            if ((int) $row->version === (int) $row->latestversion) {
                $current++;
            }
        }
        $totalcurrent += $current;

        $where = $courseid
            ? sprintf('course %d (%s)', $courseid, $coursenames[$courseid])
            : 'no course (a system-level bank)';
        cli_writeln(sprintf(
            '    %s: %d version(s), of which %d current',
            $where,
            count($courserows),
            $current
        ));

        if (!$courseid) {
            cli_writeln('        a question outside any course cannot be resolved by name; move it or repoint it');
            continue;
        }

        $visible = coderunner_visible_prototype_questions($name, $courseid);
        $inscope = false;
        foreach ($prototypes as $prototype) {
            if ((int) $prototype->courseid === $courseid || (int) $prototype->courseid === (int) SITEID) {
                $inscope = true;
            }
        }

        if ($inscope) {
            cli_writeln('        a prototype of this name IS in scope here, so these should have resolved:'
                . ' run the prototype install task, or save the prototype again');
        } else if ($prototypes) {
            cli_writeln('        a prototype of this name exists, but not in this course or at site scope:'
                . ' create one here, or repoint these questions');
        } else if ($visible > 1) {
            cli_writeln(sprintf(
                '        %d CodeRunner 5 prototype questions of this name are visible here, so none can be chosen',
                $visible
            ));
        } else {
            cli_writeln('        nothing holds this name here: create a prototype called \''
                . $name . '\' and these resolve, or repoint them if the name is wrong');
        }

        if ($options['questions']) {
            foreach ($courserows as $row) {
                cli_writeln(sprintf(
                    '        q%-8d v%-3d %s%s',
                    $row->questionid,
                    $row->version,
                    $row->name,
                    (int) $row->version === (int) $row->latestversion ? '' : '  [superseded]'
                ));
            }
        }
    }
    cli_writeln('');
}

cli_writeln(str_repeat('-', 70));
cli_writeln(sprintf(
    '%d question version(s) with no prototype, %d of them current, over %d name(s).',
    $totalversions,
    $totalcurrent,
    count($wanted)
));
