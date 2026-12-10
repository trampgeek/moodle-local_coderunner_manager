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
 * Unit tests for moving questions from one question type to another.
 *
 * @package   local_coderunner_manager
 * @copyright 2026 Richard Lobb, The University of Canterbury
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coderunner_manager;

use qtype_coderunner\v6\override_set;

defined('MOODLE_INTERNAL') || die();

/**
 * Open item 25's two halves: what a reparenting would move, and moving it.
 */
#[\PHPUnit\Framework\Attributes\CoversClass(reparenter::class)]
#[\PHPUnit\Framework\Attributes\Group('local_coderunner_manager')]
final class reparenter_test extends \advanced_testcase {
    /** @var prototype_repository prototype storage. */
    private prototype_repository $repo;

    /** @var reparenter the class under test. */
    private reparenter $reparenter;

    /** @var prototype the type questions are moved off. */
    private prototype $source;

    /** @var prototype the type they are moved onto. */
    private prototype $target;

    /** @var prototype a child of the source, to test the direct-only rule. */
    private prototype $child;

    /** @var \stdClass the course holding the questions. */
    private \stdClass $course;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();

        $this->repo = new prototype_repository();
        $this->reparenter = new reparenter($this->repo);

        $this->source = $this->repo->create(
            'old_type',
            SITEID,
            new override_set(['template' => 'OLD', 'penaltyregime' => '10, 20, ...'], 'old_type')
        );
        $this->target = $this->repo->create(
            'new_type',
            SITEID,
            new override_set(['template' => 'NEW', 'penaltyregime' => '10, 20, ...'], 'new_type')
        );
        $this->child = $this->repo->create(
            'old_type_child',
            SITEID,
            new override_set([], 'old_type_child'),
            $this->source->id
        );

        $this->course = $this->getDataGenerator()->create_course();
    }

    /**
     * A question in the course, built on the given prototype.
     *
     * @param int $prototypeid the prototype it depends on.
     * @param string $name the question's name.
     * @return \stdClass the question.
     */
    private function make_question(int $prototypeid, string $name): \stdClass {
        global $DB;

        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $generator->create_question_category(
            ['contextid' => \context_course::instance($this->course->id)->id]
        );
        $question = $generator->create_question('coderunner', null, [
            'category' => $category->id,
            'name' => $name,
        ]);
        $DB->set_field('question_coderunner_options', 'prototypeid', $prototypeid, ['questionid' => $question->id]);

        return $question;
    }

    /**
     * The question bank entry of a question, which is what a selection names.
     *
     * @param \stdClass $question the question.
     * @return int the entry id.
     */
    private function entryid(\stdClass $question): int {
        global $DB;

        return (int) $DB->get_field_sql("
            SELECT qv.questionbankentryid
              FROM {question_versions} qv
             WHERE qv.questionid = ?", [$question->id]);
    }

    /**
     * The prototype a question's options row records.
     *
     * @param \stdClass $question the question.
     * @return int the prototype id.
     */
    private function prototype_of(\stdClass $question): int {
        global $DB;

        return (int) $DB->get_field('question_coderunner_options', 'prototypeid', ['questionid' => $question->id]);
    }

    /**
     * The plain case: a selected question moves, and nothing else does.
     */
    public function test_a_selected_question_moves(): void {
        $moving = $this->make_question($this->source->id, 'Moving');
        $staying = $this->make_question($this->source->id, 'Staying');

        $done = $this->reparenter->apply($this->source->id, $this->target->id, [$this->entryid($moving)]);

        $this->assertSame(1, $done['moved']);
        $this->assertNull($done['problem']);
        $this->assertSame($this->target->id, $this->prototype_of($moving));
        $this->assertSame(
            $this->source->id,
            $this->prototype_of($staying),
            'A question nobody ticked must not move.'
        );
    }

    /**
     * The plan names what would move, and writes nothing.
     */
    public function test_the_plan_writes_nothing(): void {
        $question = $this->make_question($this->source->id, 'Previewed');

        $plan = $this->reparenter->plan($this->source->id, $this->target->id, [$this->entryid($question)]);

        $this->assertNull($plan['problem']);
        $this->assertCount(1, $plan['movable']);
        $this->assertSame('Previewed', $plan['movable'][0]->name);
        $this->assertSame([], $plan['withheld']);
        $this->assertSame(
            $this->source->id,
            $this->prototype_of($question),
            'Planning must not move anything.'
        );
    }

    /**
     * A question depending through a child is withheld, not moved.
     *
     * The usage report lists it, because it does depend on the source; but it
     * is a question of the *child's* type, and moving it would take it off the
     * type its author chose.
     */
    public function test_a_question_on_a_child_type_is_withheld(): void {
        $direct = $this->make_question($this->source->id, 'Direct');
        $viachild = $this->make_question($this->child->id, 'Via the child');

        $plan = $this->reparenter->plan($this->source->id, $this->target->id, [
            $this->entryid($direct),
            $this->entryid($viachild),
        ]);

        $this->assertCount(1, $plan['movable']);
        $this->assertSame('Direct', $plan['movable'][0]->name);
        $this->assertCount(1, $plan['withheld']);
        $this->assertSame('Via the child', $plan['withheld'][0]->name);

        $done = $this->reparenter->apply($this->source->id, $this->target->id, [
            $this->entryid($direct),
            $this->entryid($viachild),
        ]);

        $this->assertSame(1, $done['moved']);
        $this->assertSame(1, $done['withheld']);
        $this->assertSame(
            $this->child->id,
            $this->prototype_of($viachild),
            "A question on a child type must keep the child."
        );
    }

    /**
     * Every stored version of a moved question moves with it.
     *
     * Otherwise deleting the source afterwards -- which is the point of the
     * exercise -- would break the question's own history.
     */
    public function test_every_version_of_a_question_moves(): void {
        global $DB;

        $question = $this->make_question($this->source->id, 'Versioned');
        $entryid = $this->entryid($question);

        // A second version of the same entry, as an edit would leave.
        $second = $this->getDataGenerator()->get_plugin_generator('core_question')->create_question(
            'coderunner',
            null,
            ['category' => $DB->get_field_sql("
                SELECT qbe.questioncategoryid
                  FROM {question_bank_entries} qbe
                 WHERE qbe.id = ?", [$entryid]), 'name' => 'Versioned']
        );
        // Both fields in one update: setting the entry id first would leave two
        // rows claiming version 1 of it, which the unique key refuses.
        $DB->update_record('question_versions', (object) [
            'id' => $DB->get_field('question_versions', 'id', ['questionid' => $second->id]),
            'questionbankentryid' => $entryid,
            'version' => 2,
        ]);
        $DB->set_field('question_coderunner_options', 'prototypeid', $this->source->id, [
            'questionid' => $second->id,
        ]);

        $done = $this->reparenter->apply($this->source->id, $this->target->id, [$entryid]);

        $this->assertSame(1, $done['moved'], 'One question, however many versions it has.');
        $this->assertSame($this->target->id, $this->prototype_of($question));
        $this->assertSame(
            $this->target->id,
            $this->prototype_of($second),
            'The older version must move too, or the question is half on each type.'
        );
    }

    /**
     * The settings that resolve differently are reported, and the ones that
     * agree are not.
     */
    public function test_the_plan_reports_the_settings_that_change(): void {
        $question = $this->make_question($this->source->id, 'Compared');

        $plan = $this->reparenter->plan($this->source->id, $this->target->id, [$this->entryid($question)]);

        $this->assertArrayHasKey('template', $plan['differences'], 'The templates differ and must be named.');
        $this->assertSame('OLD', $plan['differences']['template']['from']);
        $this->assertSame('NEW', $plan['differences']['template']['to']);
        $this->assertArrayNotHasKey(
            'penaltyregime',
            $plan['differences'],
            'A setting the two types agree about is not a difference.'
        );
    }

    /**
     * Two types that resolve identically report no differences at all.
     */
    public function test_identical_types_report_no_differences(): void {
        $twin = $this->repo->create(
            'twin_type',
            SITEID,
            new override_set(['template' => 'OLD', 'penaltyregime' => '10, 20, ...'], 'twin_type')
        );
        $question = $this->make_question($this->source->id, 'Compared');

        $plan = $this->reparenter->plan($this->source->id, $twin->id, [$this->entryid($question)]);

        $this->assertNull($plan['problem']);
        $this->assertSame([], $plan['differences']);
    }

    /**
     * Moving to the type the questions already use is refused.
     */
    public function test_moving_to_the_same_type_is_refused(): void {
        $question = $this->make_question($this->source->id, 'Unmoved');

        $plan = $this->reparenter->plan($this->source->id, $this->source->id, [$this->entryid($question)]);

        $this->assertSame('reparentproblem_same', $plan['problem']);
    }

    /**
     * Moving onto a descendant of the source is refused.
     *
     * It would make the source its own ancestor, and the questions would
     * resolve through a chain that cannot terminate. Not reachable from the
     * picker, but this is the door a posted id arrives at.
     */
    public function test_moving_onto_a_descendant_is_refused(): void {
        $question = $this->make_question($this->source->id, 'Unmoved');

        $plan = $this->reparenter->plan($this->source->id, $this->child->id, [$this->entryid($question)]);

        $this->assertSame('reparentproblem_descendant', $plan['problem']);

        $done = $this->reparenter->apply($this->source->id, $this->child->id, [$this->entryid($question)]);
        $this->assertSame(0, $done['moved']);
        $this->assertSame(
            $this->source->id,
            $this->prototype_of($question),
            'A refused plan must write nothing.'
        );
    }

    /**
     * A prototype deleted between the preview and the confirmation is refused.
     */
    public function test_a_vanished_prototype_is_refused(): void {
        $question = $this->make_question($this->source->id, 'Unmoved');
        $entryid = $this->entryid($question);
        $gone = $this->repo->create('doomed', SITEID, new override_set([], 'doomed'));
        $goneid = $gone->id;
        $this->repo->delete($gone);

        $plan = $this->reparenter->plan($this->source->id, $goneid, [$entryid]);

        $this->assertSame('reparentproblem_gone', $plan['problem']);
        $this->assertSame($this->source->id, $this->prototype_of($question));
    }

    /**
     * A teacher may not move questions out of a course they do not manage.
     *
     * Managing the prototype those questions use is not permission to change
     * them, which is the same rule the questions page makes before listing a
     * course at all.
     */
    public function test_a_question_in_an_unmanaged_course_is_withheld(): void {
        $question = $this->make_question($this->source->id, 'Not theirs');
        $entryid = $this->entryid($question);

        // A teacher of some other course entirely.
        $elsewhere = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $elsewhere->id, 'editingteacher');
        $this->setUser($teacher);

        $plan = $this->reparenter->plan($this->source->id, $this->target->id, [$entryid]);
        $this->assertSame([], $plan['movable']);
        $this->assertCount(1, $plan['withheld']);

        $done = $this->reparenter->apply($this->source->id, $this->target->id, [$entryid]);
        $this->assertSame(0, $done['moved']);

        $this->setAdminUser();
        $this->assertSame(
            $this->source->id,
            $this->prototype_of($question),
            'Nothing may be moved out of a course the user does not manage.'
        );
    }

    /**
     * An entry id nobody selected, or one that depends on nothing, is ignored.
     */
    public function test_an_unrelated_entry_id_is_ignored(): void {
        $question = $this->make_question($this->source->id, 'Mine');

        $done = $this->reparenter->apply($this->source->id, $this->target->id, [
            $this->entryid($question),
            999999,
        ]);

        $this->assertSame(1, $done['moved']);
        $this->assertSame(0, $done['withheld'], 'An id that matches no dependant is not a withheld question.');
    }
}
