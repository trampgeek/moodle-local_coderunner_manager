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
 * Unit tests for the reparenting target menu.
 *
 * @package   local_coderunner_manager
 * @copyright 2026 Richard Lobb, The University of Canterbury
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coderunner_manager;

use local_coderunner_manager\form\reparent_target_form;
use qtype_coderunner\v6\override_set;

defined('MOODLE_INTERNAL') || die();

/**
 * The menu that chooses what to move questions onto.
 *
 * The reason this form exists is that the hand-built menu it replaced could
 * only offer the course's own question types and the site's -- so the thing an
 * author most wants, moving a course's questions onto a type in a shared
 * prototype course, was the one thing it could not express. These tests are
 * about what the menu offers, which is the whole of the change.
 */
#[\PHPUnit\Framework\Attributes\CoversClass(reparent_target_form::class)]
#[\PHPUnit\Framework\Attributes\Group('local_coderunner_manager')]
final class reparent_target_form_test extends \advanced_testcase {
    /** @var prototype_repository the repository. */
    private prototype_repository $repo;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->repo = new prototype_repository();
    }

    /**
     * Build the form the way reparent.php does.
     *
     * @param int $sourceid the prototype being moved away from.
     * @param int $courseid the scope the viewer is browsing in.
     * @return reparent_target_form the form.
     */
    private function form(int $sourceid, int $courseid): reparent_target_form {
        return new reparent_target_form(null, [
            'id' => $sourceid,
            'courseid' => $courseid ?: null,
            'incourse' => null,
            'entries' => [11, 22],
            'menucourseid' => $courseid ?: (int) SITEID,
            'exclude' => array_merge([$sourceid], $this->repo->descendant_ids($sourceid)),
        ]);
    }

    /**
     * The rendered form, as a string to look for options in.
     *
     * @param reparent_target_form $form the form.
     * @return string its HTML.
     */
    private function rendered(reparent_target_form $form): string {
        ob_start();
        $form->display();
        return (string) ob_get_clean();
    }

    /**
     * The course menu offers a course whose prototypes the author may manage,
     * which is what the hand-built menu could not do.
     */
    public function test_another_course_is_offered_as_a_scope(): void {
        $mine = (int) $this->getDataGenerator()->create_course()->id;
        $shared = $this->getDataGenerator()->create_course(['shortname' => 'SharedProtos']);

        $source = $this->repo->create('old_type', $mine, new override_set([], 'old_type'));
        $this->repo->create('shared_type', (int) $shared->id, new override_set([], 'shared_type'));

        $html = $this->rendered($this->form($source->id, $mine));

        $this->assertStringContainsString(
            'SharedProtos',
            $html,
            "A course whose prototypes the author manages has to be offered as a scope."
        );
        $this->assertStringContainsString(
            'targetcourse',
            $html,
            'The course menu itself has to be there.'
        );
    }

    /**
     * The source and its descendants are not offered.
     *
     * A question cannot be moved to the type it already uses, and moving it
     * onto a descendant of that type would make the type its own ancestor. The
     * menu therefore cannot offer a choice the plan would refuse.
     */
    public function test_the_source_and_its_descendants_are_excluded(): void {
        $mine = (int) $this->getDataGenerator()->create_course()->id;

        $source = $this->repo->create('old_type', $mine, new override_set([], 'old_type'));
        $child = $this->repo->create('old_type_child', $mine, new override_set([], 'old_type_child'), $source->id);
        $other = $this->repo->create('somewhere_else', $mine, new override_set([], 'somewhere_else'));

        $html = $this->rendered($this->form($source->id, $mine));

        $this->assertStringContainsString('somewhere_else', $html, 'An unrelated type must be offered.');
        // Matched as an <option> rather than as a bare value: the source's id
        // is also the hidden `id` field's value, legitimately, so a plain
        // substring test for it can never pass.
        $this->assertDoesNotMatchRegularExpression(
            '~<option[^>]*value="' . $source->id . '"~',
            $html,
            'The type being moved away from must not be offered.'
        );
        $this->assertDoesNotMatchRegularExpression(
            '~<option[^>]*value="' . $child->id . '"~',
            $html,
            'Nor one derived from it, which would make it its own ancestor.'
        );
        $this->assertMatchesRegularExpression(
            '~<option[^>]*value="' . $other->id . '"~',
            $html,
            'And the fixture is only a fixture if an unrelated type really is an option.'
        );
    }

    /**
     * The selection travels as one field rather than one per question.
     *
     * A course can hold thousands, and a hidden input each would be past
     * `max_input_vars`.
     */
    public function test_the_selection_travels_as_one_field(): void {
        $mine = (int) $this->getDataGenerator()->create_course()->id;
        $source = $this->repo->create('old_type', $mine, new override_set([], 'old_type'));

        $html = $this->rendered($this->form($source->id, $mine));

        $this->assertMatchesRegularExpression(
            '~name="selection"[^>]*value="11,22"~',
            $html,
            'The whole selection travels as one value.'
        );
        $this->assertStringNotContainsString('entries[]', $html, 'And not one field per question.');
    }

    /**
     * Choosing nothing is refused, because the placeholder cleans to a value a
     * required rule would accept.
     */
    public function test_choosing_nothing_is_refused(): void {
        $mine = (int) $this->getDataGenerator()->create_course()->id;
        $source = $this->repo->create('old_type', $mine, new override_set([], 'old_type'));

        $form = $this->form($source->id, $mine);
        $errors = $form->validation(
            ['target' => 0, 'entries' => '11,22'],
            []
        );

        $this->assertArrayHasKey(
            reparent_target_form::TARGET_GROUP,
            $errors,
            'An unchosen question type has to be refused here: PARAM_INT makes it "0", which passes a required rule.'
        );
    }
}
