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
 * What an import would do, shown to the author before it does it.
 *
 * @package   local_coderunner_manager
 * @copyright 2026 Richard Lobb, The University of Canterbury
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coderunner_manager\output;

use qtype_coderunner\v6\prototype_import;

/**
 * The import preview: one row per prototype, and what will become of it.
 *
 * **A table of rows rather than a diff of fields**, which is the choice worth
 * recording. A prototype's content is a template of some hundreds of lines and
 * a set of support files, and a field-by-field diff of a library release would
 * be pages of it -- the author would scroll past it, which is the same as not
 * showing it. What they need before saying yes is the shape of the change:
 * which of their prototypes gain a version, which arrive new, which the file
 * leaves alone, and whether anything is refused. Per-version detail already
 * exists one click away, in each prototype's own change history, and that is
 * where a reader who wants the fields should end up.
 *
 * The rows keep the file's order, which is parents before children, so a
 * library reads as its author assembled it.
 *
 * **A collision is a question, not an announcement.** Where the file holds a
 * prototype this library already has under a different content, the row carries
 * the three answers as radio buttons -- leave it, add a version, import it as a
 * separate question type -- and the page is a form rather than a confirmation
 * button, because the answers have to travel with the confirmation. The default
 * is *add a version*, which is what a newer release of a library means and what
 * this page did before it asked.
 *
 * **A collision found by name alone reads differently**, because its evidence
 * is weaker: the file's identifier is one this site has never seen, and only
 * the author knows whether the shared name means a shared question type. Such a
 * row says so in as many words, wears a badge of its own rather than borrowing
 * *New version*, and defaults to leaving the local copy alone. The default
 * comes from {@see prototype_import::default_choice()} rather than being
 * decided here, so that the button shown checked is the one an unanswered form
 * would act on.
 */
class import_plan {
    /**
     * The preview page: the plan, and the two buttons under it.
     *
     * @param array $plan as {@see prototype_import::plan()} returns it.
     * @param int $draftid the draft area holding the file, carried to the
     *      confirmation so that the file is read again rather than remembered.
     * @param \moodle_url $url this page.
     * @param \moodle_url $listurl the library, to go back to.
     * @return string the rendered page.
     */
    public static function render(array $plan, int $draftid, \moodle_url $url, \moodle_url $listurl): string {
        global $OUTPUT;

        if ($plan['problem'] !== null) {
            // Nothing to show and nothing to confirm: the file is not a
            // library. Said here rather than as an exception, because choosing
            // the wrong file is a slip.
            return $OUTPUT->notification(
                get_string('importproblem_' . $plan['problem'], 'local_coderunner_manager'),
                \core\output\notification::NOTIFY_ERROR
            ) . $OUTPUT->single_button($listurl, get_string('back'), 'get');
        }

        $refusals = array_filter(array_column($plan['entries'], 'reason'));

        $out = \html_writer::tag('p', get_string('importplanintro', 'local_coderunner_manager'));
        $out .= self::table($plan['entries']);

        if (!empty($plan['namedonly'])) {
            // Said rather than passed over: the file names more prototypes
            // than this table has rows, and an author who counted them would
            // otherwise wonder which went missing.
            $out .= \html_writer::tag(
                'p',
                $plan['namedonly'] === 1
                    ? get_string('importignoringbuiltin', 'local_coderunner_manager')
                    : get_string('importignoringbuiltins', 'local_coderunner_manager', $plan['namedonly']),
                ['class' => 'text-muted']
            );
        }

        foreach ($refusals as $reason) {
            $out .= $OUTPUT->notification($reason, \core\output\notification::NOTIFY_ERROR);
        }

        if ($refusals) {
            // Refusing one prototype refuses the file: half an imported
            // library is worse than none, which is Moodle's own stop-on-error
            // rule. So there is nothing to confirm.
            $out .= $OUTPUT->notification(
                get_string('importrefused', 'local_coderunner_manager'),
                \core\output\notification::NOTIFY_WARNING
            );
            return $out . $OUTPUT->single_button($listurl, get_string('back'), 'get');
        }

        // A form of our own rather than two `single_button()`s, because the
        // answers to any collisions are inside it and have to be posted with
        // the confirmation. Cancel is a link styled as a button for the same
        // reason: `single_button()` renders a form, and a form inside a form
        // is not a thing a browser will send.
        $hidden = '';
        foreach (['draftid' => $draftid, 'confirm' => 1, 'sesskey' => sesskey()] as $name => $value) {
            $hidden .= \html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $name, 'value' => $value]);
        }

        return \html_writer::tag(
            'form',
            $hidden . $out . \html_writer::div(
                \html_writer::tag(
                    'button',
                    get_string('importconfirmbutton', 'local_coderunner_manager'),
                    ['type' => 'submit', 'class' => 'btn btn-primary']
                ) . \html_writer::link($listurl, get_string('cancel'), ['class' => 'btn btn-secondary']),
                'd-flex gap-2'
            ),
            ['method' => 'post', 'action' => $url->out(false)]
        );
    }

    /**
     * The plan as a table.
     *
     * @param array $entries the plan's entries.
     * @return string the rendered table.
     */
    private static function table(array $entries): string {
        $table = new \html_table();
        $table->attributes['class'] = 'table table-sm table-striped';
        $table->head = [
            get_string('headerprototype', 'local_coderunner_manager'),
            get_string('importheaderhere', 'local_coderunner_manager'),
            get_string('importheaderfile', 'local_coderunner_manager'),
            get_string('importheaderaction', 'local_coderunner_manager'),
        ];

        foreach ($entries as $entry) {
            $table->data[] = [
                s($entry['name']),
                $entry['localversion'] === null
                    ? \html_writer::tag('span', get_string('importnothere', 'local_coderunner_manager'), [
                        'class' => 'text-muted',
                    ])
                    : get_string('importversion', 'local_coderunner_manager', $entry['localversion']),
                get_string('importversion', 'local_coderunner_manager', $entry['fileversion']),
                self::action_cell($entry),
            ];
        }

        return \html_writer::table($table);
    }

    /**
     * What will become of one prototype: a badge, and a choice where there is
     * one to make.
     *
     * The badge is coloured, because the outcomes are not equally interesting:
     * an author scanning a release wants to see at a glance which of their own
     * prototypes are about to change.
     *
     * **Only a collision asks anything.** A prototype that is not here has to
     * be created, and one the file matches exactly has nothing to import, so
     * for those the badge is the whole story -- though an *unchanged* row says
     * why, since "nothing happened" is the outcome an author is most likely to
     * read as a fault.
     *
     * @param array $entry one plan entry.
     * @return string the rendered cell.
     */
    private static function action_cell(array $entry): string {
        global $DB;

        $action = $entry['action'];
        $classes = [
            prototype_import::CREATE => 'bg-success',
            prototype_import::VERSION => 'bg-primary',
            prototype_import::UNCHANGED => 'bg-secondary',
            prototype_import::REFUSE => 'bg-danger',
        ];

        // A collision found by name alone is not announced as a new version,
        // because by default it will not be one: the row is a question, and
        // the badge says which question. An *unchanged* row keeps its own
        // badge, since nothing will happen to it whatever the identities say.
        $byname = !empty($entry['matchedbyname']);
        $asquestion = $byname && $action === prototype_import::VERSION;
        $cell = \html_writer::tag(
            'span',
            $asquestion
                ? get_string('importaction_samename', 'local_coderunner_manager')
                : get_string('importaction_' . $action, 'local_coderunner_manager'),
            ['class' => 'badge ' . ($asquestion ? 'bg-warning text-dark' : ($classes[$action] ?? 'bg-secondary'))]
        );

        if ($byname) {
            $cell .= \html_writer::div(
                get_string('importmatchedbyname', 'local_coderunner_manager', (object) [
                    'name' => s($entry['name']),
                    'incoming' => s($entry['uuid']),
                    'local' => s((string) $entry['localuuid']),
                ]),
                'small text-muted'
            );
        }

        if (!empty($entry['forkedfrom'])) {
            // A create whose identifier is already held elsewhere on the site.
            // Said on the row rather than in a notification, because which
            // prototype it is matters and a notification would not say.
            $holder = $entry['forkedfrom'];
            $course = (int) $holder->courseid === (int) SITEID
                ? get_string('scopesite', 'local_coderunner_manager')
                : format_string(
                    $DB->get_field('course', 'shortname', ['id' => $holder->courseid]) ?: ''
                );
            $cell .= \html_writer::div(
                get_string('importforked', 'local_coderunner_manager', (object) [
                    'name' => s($holder->name),
                    'course' => s($course),
                ]),
                'small text-muted'
            );
        }

        if ($action === prototype_import::UNCHANGED) {
            // The explanation, and then the choices after all: *add as a new
            // question type* is the one answer worth giving to a file that
            // holds what is here already, and it is how an exported type is
            // used to duplicate one. Offering nothing here is what made an
            // export-and-reimport round trip appear to do nothing at all.
            return $cell . \html_writer::div(
                get_string('importunchangedwhy', 'local_coderunner_manager'),
                'small text-muted'
            ) . self::choices($entry);
        }

        if ($action !== prototype_import::VERSION) {
            return $cell;
        }

        return $cell . self::choices($entry);
    }

    /**
     * The three answers to one collision, as a radio group.
     *
     * Keyed by the file's uuid rather than by the row's position, because the
     * plan is rebuilt when the import is applied: a row number would be a
     * promise about an ordering that nothing keeps.
     *
     * What *add a version* means depends on what it is answering, which is
     * {@see version_label()}'s business rather than this method's.
     *
     * @param array $entry one plan entry, which must be a collision.
     * @return string the rendered radio group.
     */
    private static function choices(array $entry): string {
        $name = 'choice[' . $entry['uuid'] . ']';
        $default = prototype_import::default_choice($entry);
        $allowed = prototype_import::allowed_choices($entry);
        $labels = array_intersect_key([
            prototype_import::CHOICE_VERSION => self::version_label($entry),
            prototype_import::CHOICE_FRESH => get_string(
                'importchoice_fresh',
                'local_coderunner_manager',
                $entry['freshname']
            ),
            prototype_import::CHOICE_SKIP => get_string('importchoice_skip', 'local_coderunner_manager'),
        ], array_flip($allowed));

        $out = '';
        if (!in_array(prototype_import::CHOICE_VERSION, $allowed, true)) {
            // Said rather than simply left out: an author who has read the
            // page's own description is expecting the offer, and "it is not
            // yours to change" is a shorter road to an administrator than a
            // missing radio button.
            $out .= \html_writer::div(
                get_string('importnotyourstoversion', 'local_coderunner_manager', s($entry['name'])),
                'small text-muted'
            );
        }
        foreach ($labels as $value => $label) {
            $id = 'choice_' . $value . '_' . $entry['uuid'];
            $attributes = [
                'type' => 'radio',
                'name' => $name,
                'value' => $value,
                'id' => $id,
                'class' => 'form-check-input',
            ];
            if ($value === $default) {
                $attributes['checked'] = 'checked';
            }
            $out .= \html_writer::div(
                \html_writer::empty_tag('input', $attributes)
                    . \html_writer::tag('label', $label, ['for' => $id, 'class' => 'form-check-label ms-1']),
                'form-check'
            );
        }

        return \html_writer::tag('fieldset', \html_writer::tag(
            'legend',
            get_string('importchoicelegend', 'local_coderunner_manager', s($entry['name'])),
            ['class' => 'visually-hidden']
        ) . $out, ['class' => 'mt-1']);
    }

    /**
     * The *add a version* answer, worded for the collision it answers.
     *
     * Three wordings rather than one, because the answer means three different
     * commitments. For a built-in it is also a split, which is worth saying
     * before rather than leaving to be discovered: CodeRunner's own copy stays
     * on the site under a ` (stock) ` name and goes on being updated by each
     * release, with the imported content sitting over it. For a prototype
     * matched by name alone it is the author asserting that the two names mean
     * one question type, which is the thing the identifiers could not settle,
     * so the label says that rather than describing a mechanism.
     *
     * @param array $entry one plan entry.
     * @return string the label.
     */
    private static function version_label(array $entry): string {
        if ($entry['builtin']) {
            return get_string(
                'importchoice_versionbuiltin',
                'local_coderunner_manager',
                get_string('stockname', 'local_coderunner_manager', $entry['name'])
            );
        }

        return empty($entry['matchedbyname'])
            ? get_string('importchoice_version', 'local_coderunner_manager')
            : get_string('importchoice_versionsamename', 'local_coderunner_manager');
    }

    /**
     * What an import did, as one sentence for the library page.
     *
     * @param array $done as {@see prototype_import::apply()} returns it.
     * @return array{message: string, refused: bool} the notification's text,
     *      and whether it is a failure.
     */
    public static function outcome(array $done): array {
        if ($done['problem'] !== null) {
            return [
                'message' => get_string('importproblem_' . $done['problem'], 'local_coderunner_manager'),
                'refused' => true,
            ];
        }
        if ($done['refused']) {
            return [
                'message' => get_string('importrefused', 'local_coderunner_manager'),
                'refused' => true,
            ];
        }

        // Only the clauses that happened, so that a run which added two
        // prototypes says so rather than burying it among three zeroes. In
        // the order of how much an author needs to know about it.
        $clauses = [];
        foreach (['created', 'versioned', 'fresh', 'skipped', 'unchanged'] as $kind) {
            $count = count($done[$kind] ?? []);
            if ($count > 0) {
                $clauses[] = get_string('importoutcome_' . $kind, 'local_coderunner_manager', $count);
            }
        }

        return [
            'message' => $clauses
                ? get_string('importdone', 'local_coderunner_manager', implode(', ', $clauses))
                : get_string('importdonenothing', 'local_coderunner_manager'),
            'refused' => false,
        ];
    }
}
