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
 * Choosing the question type to move questions onto.
 *
 * @package   local_coderunner_manager
 * @copyright 2026 Richard Lobb, The University of Canterbury
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coderunner_manager\form;

use local_coderunner_manager\scope_picker;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/formslib.php');

/**
 * Step one of reparenting: which question type to move the questions to.
 *
 * **A form rather than a hand-built menu, so that another course's question
 * types can be offered.** The first version of this step rendered its own
 * `select` from `groups_for_course()`, which answers with the course's own
 * prototypes and the site's -- and so could not express the thing the author
 * most wanted, moving a course's questions onto a type in a shared-prototype
 * course. {@see scope_picker} already solves that for the prototype editor and
 * the question form: a course menu beside the type menu, with the courses the
 * author may manage prototypes in, and a hidden no-submit button that rebuilds
 * the form when the course changes. It needs a `MoodleQuickForm` to wire the
 * two together, which is the whole reason this class exists.
 *
 * **The selection travels as a sequence, not as one field per question.** The
 * questions page can list thousands, and a hidden input each would be past
 * `max_input_vars` and unreadable besides. A comma-separated list of question
 * bank entry ids is one field, `PARAM_SEQUENCE` cleans it, and the report pages
 * keep posting ordinary checkbox arrays -- the conversion happens once, where
 * the selection first arrives. The carried field has a name of its own,
 * `selection`, because `optional_param_array()` raises a debugging message if
 * it is handed a scalar, and a debugging message is an exception under Behat.
 */
class reparent_target_form extends \moodleform {
    /** @var string The chosen question type. */
    const TARGET_FIELD = 'target';

    /** @var string The course whose library the type menu is showing. */
    const TARGET_COURSE_FIELD = 'targetcourse';

    /** @var string The group holding both menus. */
    const TARGET_GROUP = 'targetgroup';

    /** @var string The hidden button that rebuilds the form on a course change. */
    const RELOAD_BUTTON = 'targetreload';

    /**
     * The two menus, the carried selection, and the buttons.
     */
    protected function definition() {
        $mform = $this->_form;

        foreach (['id', 'courseid', 'incourse'] as $name) {
            if ($this->_customdata[$name] !== null) {
                $mform->addElement('hidden', $name, $this->_customdata[$name]);
                $mform->setType($name, PARAM_INT);
            }
        }

        // The selection, as one field. See the class comment.
        $mform->addElement('hidden', 'selection', implode(',', $this->_customdata['entries']));
        $mform->setType('selection', PARAM_SEQUENCE);

        // Registered unconditionally and before the button is created, which is
        // the order `prototype_form` arrived at the hard way: a registration
        // that can be skipped by some path through the request leaves a press
        // saving the form instead of rebuilding it.
        $mform->registerNoSubmitButton(self::RELOAD_BUTTON);

        [$elements, $separators] = $this->picker()->elements(
            $mform,
            (int) $this->_customdata['menucourseid'],
            null
        );
        $mform->addGroup(
            $elements,
            self::TARGET_GROUP,
            get_string('reparenttargetlabel', 'local_coderunner_manager'),
            $separators,
            false
        );
        $mform->setType(self::TARGET_FIELD, PARAM_INT);

        $this->add_action_buttons(true, get_string('continue'));

        // After the action buttons, although the menu it serves is above them:
        // a browser's implicit submission presses the *first* submit button, so
        // a hidden one any earlier would rebuild the form whenever the author
        // pressed Enter. The script finds it by id, so its position is
        // immaterial to it.
        $mform->addElement(
            'submit',
            self::RELOAD_BUTTON,
            get_string('reparenttargetreload', 'local_coderunner_manager'),
            ['class' => 'visually-hidden']
        );
    }

    /**
     * Settle what the two menus show, now that the form holds its data.
     *
     * The same reason as the prototype editor's: on a no-submit reload
     * formslib fills every element from a submission that is one render out of
     * date, so a type in the course the author has just switched to would read
     * as *Choose...*. See {@see scope_picker::settle()}.
     */
    public function definition_after_data() {
        parent::definition_after_data();

        $this->picker()->settle(
            $this->_form,
            self::TARGET_GROUP,
            (int) $this->_customdata['menucourseid'],
            null
        );
    }

    /**
     * A question type must actually be chosen.
     *
     * The placeholder cleans to 0 through `PARAM_INT`, which is a non-empty
     * string and so passes a required rule; the refusal has to be here. The
     * prototype editor's parent menu carries the same pair for the same reason.
     *
     * @param array $data submitted data.
     * @param array $files submitted files.
     * @return array errors, field name => message.
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);

        if (empty($data[self::TARGET_FIELD])) {
            $errors[self::TARGET_GROUP] = get_string('reparenttargetrequired', 'local_coderunner_manager');
        }

        return $errors;
    }

    /**
     * The picker, built the same way wherever it is asked for.
     *
     * The source and everything below it are excluded: a question cannot be
     * moved to the type it already uses, and moving it onto a descendant of
     * that type would make the type its own ancestor. Excluding them here means
     * the menu cannot offer a choice the plan would then refuse.
     *
     * @return scope_picker the pair of menus.
     */
    protected function picker(): scope_picker {
        return new scope_picker(
            self::TARGET_FIELD,
            self::TARGET_COURSE_FIELD,
            $this->_customdata['exclude'] ?? []
        );
    }

    /**
     * Ask the page to rebuild the form when the course menu changes.
     *
     * **Only the course menu is watched, which is where this differs from the
     * prototype editor.** The module reloads whenever the menu it is given
     * changes, and the editor gives it the *prototype* menu as well, because
     * changing a parent there changes every inherited value the form shows.
     * Here there is nothing to rebuild when the target changes -- the menu is
     * the answer, not a filter on the rest of the form -- so watching it would
     * submit the page the moment a type was chosen and skip the preview
     * entirely. Behat caught exactly that.
     *
     * The course menu is drawn only where the author has somewhere to borrow
     * from, so the module's own early return covers its absence.
     *
     * Called by the page rather than from the definition, so that building a
     * form has no side effects on $PAGE and can be done in a test.
     */
    public static function require_reload_on_change(): void {
        global $PAGE;

        $PAGE->requires->js_call_amd(
            'qtype_coderunner/prototypereload',
            'init',
            ['id_' . self::TARGET_COURSE_FIELD, 'id_' . self::RELOAD_BUTTON]
        );
    }
}
