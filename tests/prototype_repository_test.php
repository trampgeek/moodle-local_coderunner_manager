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
 * Unit tests for prototype storage.
 *
 * @package   local_coderunner_manager
 * @copyright 2026 Richard Lobb, The University of Canterbury
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coderunner_manager;

use qtype_coderunner\v6\override_set;

/**
 * Tests that prototype storage keeps its invariants: names unique across a
 * course and the site, no cycles in the parent links, every save a new version,
 * and chains that resolve against each ancestor's current version.
 */
#[\PHPUnit\Framework\Attributes\CoversClass(prototype_repository::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(prototype::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(prototype_version::class)]
#[\PHPUnit\Framework\Attributes\Group('local_coderunner_manager')]
final class prototype_repository_test extends \advanced_testcase {
    /** @var prototype_repository the repository under test. */
    private prototype_repository $repo;

    /** @var int a course to scope prototypes to. */
    private int $courseid;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->repo = new prototype_repository();
        $this->courseid = (int) $this->getDataGenerator()->create_course()->id;
    }

    /**
     * Creating a prototype gives it a first version, a stable identifier, and
     * the values it was created with.
     */
    public function test_create_makes_a_first_version(): void {
        $prototype = $this->repo->create(
            'python3',
            SITEID,
            new override_set(['template' => 'PY3', 'language' => 'python3']),
            summary: 'Runs Python 3.'
        );

        $this->assertNotEquals(0, $prototype->id);
        $this->assertSame('python3', $prototype->name);
        $this->assertTrue($prototype->is_site_prototype());
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $prototype->uuid);

        $version = $prototype->currentversion;
        $this->assertNotNull($version);
        $this->assertSame(1, $version->version);
        $this->assertTrue($version->is_root());
        $this->assertSame('PY3', $version->overrides->get('template'));
        $this->assertSame('Runs Python 3.', $version->summary);
    }

    /**
     * An empty string in the overrides survives the round trip through JSON as
     * an override, not as an absent field. This is the rule the whole design
     * rests on, so it is worth checking at the storage boundary too.
     */
    public function test_an_empty_override_survives_storage(): void {
        $created = $this->repo->create(
            'blanker',
            $this->courseid,
            new override_set(['testsplitterre' => '', 'template' => 'x'])
        );

        $reloaded = $this->repo->get_or_fail($created->id)->currentversion->overrides;
        $this->assertTrue($reloaded->has('testsplitterre'));
        $this->assertSame('', $reloaded->get('testsplitterre'));
        $this->assertFalse($reloaded->has('grader'), 'An unmentioned field must stay absent.');
    }

    /**
     * Every save is a new version and nothing is overwritten, so earlier states
     * remain readable.
     */
    public function test_each_save_adds_a_version(): void {
        $prototype = $this->repo->create('p', $this->courseid, new override_set(['template' => 'first']));

        $prototype = $this->repo->save_new_version(
            $prototype,
            new override_set(['template' => 'second']),
            commitmessage: 'Changed the template.'
        );

        $this->assertSame(2, $prototype->currentversion->version);
        $this->assertSame('second', $prototype->currentversion->overrides->get('template'));
        $this->assertSame('Changed the template.', $prototype->currentversion->commitmessage);

        $history = $this->repo->history($prototype->id);
        $this->assertSame([2, 1], array_keys($history));
        $this->assertSame('first', $history[1]->overrides->get('template'));
    }

    /**
     * A name may not be reused within a course.
     */
    public function test_a_name_cannot_repeat_within_a_course(): void {
        $this->repo->create('dup', $this->courseid, new override_set());

        $this->expectException(\moodle_exception::class);
        $this->repo->create('dup', $this->courseid, new override_set());
    }

    /**
     * A course prototype may not take the name of a site prototype, so a course
     * can never shadow a site one.
     */
    public function test_a_course_prototype_cannot_shadow_a_site_prototype(): void {
        $this->repo->create('python3', SITEID, new override_set());

        $this->assertSame('nameinuseatsite', $this->repo->name_clash('python3', $this->courseid));
        $this->expectException(\moodle_exception::class);
        $this->repo->create('python3', $this->courseid, new override_set());
    }

    /**
     * And a new site prototype may not take a name a course already uses, since
     * names must be unique across the two taken together.
     */
    public function test_a_site_prototype_cannot_take_a_name_a_course_uses(): void {
        $this->repo->create('mytype', $this->courseid, new override_set());

        $this->assertSame('nameinuseincourse', $this->repo->name_clash('mytype', SITEID));
        $this->expectException(\moodle_exception::class);
        $this->repo->create('mytype', SITEID, new override_set());
    }

    /**
     * Two different courses may use the same name, since the picker lists
     * another course's prototypes under that course's name.
     */
    public function test_two_courses_may_use_the_same_name(): void {
        $other = (int) $this->getDataGenerator()->create_course()->id;

        $first = $this->repo->create('shared', $this->courseid, new override_set());
        $second = $this->repo->create('shared', $other, new override_set());

        $this->assertNotEquals($first->id, $second->id);
        $this->assertNull($this->repo->name_clash('shared', $other, $second->id));
    }

    /**
     * Renaming is not a content change, so it does not create a version.
     */
    public function test_renaming_does_not_create_a_version(): void {
        $prototype = $this->repo->create('oldname', $this->courseid, new override_set());

        $renamed = $this->repo->rename($prototype, 'newname');

        $this->assertSame('newname', $renamed->name);
        $this->assertSame(1, $renamed->currentversion->version);
        $this->assertCount(1, $this->repo->history($renamed->id));
    }

    /**
     * A rename onto an existing name is refused.
     */
    public function test_renaming_onto_an_existing_name_is_refused(): void {
        $this->repo->create('taken', $this->courseid, new override_set());
        $other = $this->repo->create('free', $this->courseid, new override_set());

        $this->expectException(\moodle_exception::class);
        $this->repo->rename($other, 'taken');
    }

    /**
     * A prototype cannot be its own parent.
     */
    public function test_a_prototype_cannot_be_its_own_parent(): void {
        $prototype = $this->repo->create('self', $this->courseid, new override_set());

        $this->expectException(\moodle_exception::class);
        $this->repo->save_new_version($prototype, new override_set(), $prototype->id);
    }

    /**
     * Nor can it take a descendant as its parent, which is the cycle that is
     * actually easy to create by accident.
     */
    public function test_a_descendant_cannot_become_the_parent(): void {
        $root = $this->repo->create('root', $this->courseid, new override_set());
        $child = $this->repo->create('child', $this->courseid, new override_set(), $root->id);
        $grandchild = $this->repo->create('grandchild', $this->courseid, new override_set(), $child->id);

        $this->expectException(\moodle_exception::class);
        $this->repo->save_new_version($root, new override_set(), $grandchild->id);
    }

    /**
     * Changing a parent affects only the new version; earlier versions keep the
     * parent they were saved with.
     */
    public function test_an_earlier_version_keeps_its_own_parent(): void {
        $first = $this->repo->create('first', $this->courseid, new override_set());
        $second = $this->repo->create('second', $this->courseid, new override_set());
        $child = $this->repo->create('child', $this->courseid, new override_set(), $first->id);

        $child = $this->repo->save_new_version($child, new override_set(), $second->id);

        $history = $this->repo->history($child->id);
        $this->assertSame($second->id, $history[2]->parentid);
        $this->assertSame($first->id, $history[1]->parentid);
    }

    /**
     * A chain resolves root first, through each ancestor's current version.
     */
    public function test_a_chain_resolves_root_first(): void {
        $root = $this->repo->create(
            'python3',
            SITEID,
            new override_set(['template' => 'PY3', 'language' => 'python3', 'cputimelimitsecs' => 5])
        );
        $middle = $this->repo->create(
            'scratchpad',
            SITEID,
            new override_set(['template' => 'SCRATCH', 'uiplugin' => 'scratchpad']),
            $root->id
        );
        $leaf = $this->repo->create(
            'cosc131',
            $this->courseid,
            new override_set(['cputimelimitsecs' => 2]),
            $middle->id
        );

        $chain = $this->repo->chain_for($leaf->id, new override_set(['globalextra' => 'data'], 'the question'));
        $settings = $chain->resolve();

        $this->assertSame(4, $chain->depth());
        $this->assertSame('SCRATCH', $settings->get('template'));
        $this->assertSame('python3', $settings->get('language'));
        $this->assertSame(2, $settings->get('cputimelimitsecs'));
        $this->assertSame('data', $settings->get('globalextra'));
        $this->assertSame('the question', $settings->source_of('globalextra'));
        $this->assertStringStartsWith('scratchpad@', $settings->source_of('template'));
    }

    /**
     * A chain follows each ancestor to its *current* version, so editing an
     * ancestor changes what its descendants resolve to.
     */
    public function test_a_chain_follows_the_parents_current_version(): void {
        $root = $this->repo->create('root', $this->courseid, new override_set(['template' => 'old']));
        $child = $this->repo->create('child', $this->courseid, new override_set(), $root->id);

        $this->assertSame('old', $this->repo->chain_for($child->id)->resolve()->get('template'));

        $this->repo->save_new_version($root, new override_set(['template' => 'new']));

        $this->assertSame('new', $this->repo->chain_for($child->id)->resolve()->get('template'));
    }

    /**
     * Cycles can arrive in the tables through a restore rather than through this
     * API, so building a chain detects them rather than looping forever.
     */
    public function test_a_stored_cycle_is_detected_when_building_a_chain(): void {
        global $DB;

        $first = $this->repo->create('a', $this->courseid, new override_set());
        $second = $this->repo->create('b', $this->courseid, new override_set(), $first->id);
        // Write a cycle directly, as a bad restore could.
        $DB->set_field(
            prototype_repository::VERSIONS,
            'parentid',
            $second->id,
            ['id' => $first->currentversion->id]
        );

        $this->expectException(\coding_exception::class);
        $this->repo->chain_for($second->id);
    }

    /**
     * Children are found through each candidate's current version.
     */
    public function test_children_are_listed(): void {
        $root = $this->repo->create('root', $this->courseid, new override_set());
        $childa = $this->repo->create('childa', $this->courseid, new override_set(), $root->id);
        $childb = $this->repo->create('childb', $this->courseid, new override_set(), $root->id);
        $this->repo->create('unrelated', $this->courseid, new override_set());

        $children = $this->repo->children_of($root->id);

        $this->assertSame([$childa->id, $childb->id], array_keys($children));
    }

    /**
     * A prototype other prototypes derive from cannot be deleted.
     */
    public function test_a_prototype_in_use_cannot_be_deleted(): void {
        $root = $this->repo->create('root', $this->courseid, new override_set());
        $this->repo->create('child', $this->courseid, new override_set(), $root->id);

        $this->expectException(\moodle_exception::class);
        $this->repo->delete($root);
    }

    /**
     * A prototype questions depend on cannot be deleted.
     *
     * The case that matters most, because a question holds its prototype's id:
     * deleting one out from under a question leaves that question
     * unresolvable, which is the state the additive design exists to prevent.
     */
    public function test_a_prototype_with_questions_cannot_be_deleted(): void {
        $prototype = $this->repo->create('used', $this->courseid, new override_set());
        $this->make_dependent_question((int) $prototype->id);

        $reason = $this->repo->undeletable_reason($prototype);
        $this->assertNotNull($reason);
        $this->assertStringContainsString('used', $reason);

        $this->expectException(\moodle_exception::class);
        $this->repo->delete($prototype);
    }

    /**
     * The site defaults cannot be deleted whatever depends on it.
     */
    public function test_the_site_defaults_cannot_be_deleted(): void {
        global $DB;

        // Marked rather than installed: the real one is created by the install
        // task, which a unit test's empty tables have not run.
        $prototype = $this->repo->create('Site defaults', SITEID, new override_set());
        $DB->set_field(prototype_repository::PROTOTYPES, 'issitedefaults', 1, ['id' => $prototype->id]);
        $defaults = $this->repo->get_or_fail($prototype->id);

        $this->assertTrue($defaults->issitedefaults, 'The fixture is the site defaults.');
        $this->assertNotNull(
            $this->repo->undeletable_reason($defaults),
            'It sits at the root of every chain, so it is refused however little depends on it.'
        );
        $this->assertNotNull(
            $this->repo->undeletable_reason($defaults, ['questions' => 0, 'children' => 0]),
            'And refused even when a caller reports nothing depending on it.'
        );
    }

    /**
     * A prototype nothing depends on reports no reason, and goes.
     */
    public function test_an_unused_prototype_may_be_deleted(): void {
        $prototype = $this->repo->create('free', $this->courseid, new override_set());

        $this->assertNull($this->repo->undeletable_reason($prototype));

        $this->repo->delete($prototype);
        $this->assertNull($this->repo->get($prototype->id));
    }

    /**
     * Counts handed in are used in place of the queries.
     *
     * What lets a page decide every row's button without two queries a row.
     * Asserted because the shortcut is the one way the rule could come to
     * disagree with itself.
     */
    public function test_counts_may_be_supplied_instead_of_counted(): void {
        $prototype = $this->repo->create('free', $this->courseid, new override_set());

        $this->assertNull(
            $this->repo->undeletable_reason($prototype, ['questions' => 0, 'children' => 0])
        );
        $this->assertNotNull(
            $this->repo->undeletable_reason($prototype, ['questions' => 3, 'children' => 0]),
            'Questions reported by the caller refuse the deletion.'
        );
        $this->assertNotNull(
            $this->repo->undeletable_reason($prototype, ['questions' => 0, 'children' => 1]),
            'Children reported by the caller refuse it too.'
        );
    }

    /**
     * A question in this course that uses the given prototype.
     *
     * @param int $prototypeid the prototype it is to depend on.
     * @return \stdClass the question.
     */
    private function make_dependent_question(int $prototypeid): \stdClass {
        global $DB;

        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $generator->create_question_category(
            ['contextid' => \context_course::instance($this->courseid)->id]
        );
        $question = $generator->create_question('coderunner', null, [
            'category' => $category->id,
            'name' => 'Depends on it',
        ]);
        $DB->set_field('question_coderunner_options', 'prototypeid', $prototypeid, ['questionid' => $question->id]);

        return $question;
    }

    /**
     * Deleting an unused prototype removes its whole history.
     */
    public function test_deleting_removes_the_history(): void {
        global $DB;

        $prototype = $this->repo->create('doomed', $this->courseid, new override_set());
        $this->repo->save_new_version($prototype, new override_set(['template' => 'x']));

        $this->repo->delete($this->repo->get_or_fail($prototype->id));

        $this->assertNull($this->repo->get($prototype->id));
        $this->assertSame(0, $DB->count_records(prototype_repository::VERSIONS, ['prototypeid' => $prototype->id]));
    }

    /**
     * A course author is offered their own course's prototypes and the site
     * prototypes, and not another course's.
     */
    public function test_listing_for_a_course_includes_site_prototypes_only(): void {
        $other = (int) $this->getDataGenerator()->create_course()->id;

        $site = $this->repo->create('sitewide', SITEID, new override_set());
        $mine = $this->repo->create('mine', $this->courseid, new override_set());
        $theirs = $this->repo->create('theirs', $other, new override_set());

        $listed = array_keys($this->repo->list_for_course($this->courseid));

        $this->assertContains($site->id, $listed);
        $this->assertContains($mine->id, $listed);
        $this->assertNotContains($theirs->id, $listed);
    }

    /**
     * An identifier names one prototype per site, so a lookup by it returns at
     * most one holder, and a creating door asks for a fresh one rather than
     * making a second (decision 40).
     */
    public function test_finding_by_uuid_returns_the_one_holder(): void {
        $other = (int) $this->getDataGenerator()->create_course()->id;

        $original = $this->repo->create('orig', $this->courseid, new override_set());
        // A second holder of one identifier is what the unique index forbids
        // (decision 40), and what `identifier_for_new_copy()` keeps every
        // creating door from asking for.
        $this->assertSame(
            'nothing-holds-this',
            $this->repo->identifier_for_new_copy('nothing-holds-this'),
            'An identifier nobody holds is kept as it is.'
        );
        $fresh = $this->repo->identifier_for_new_copy($original->uuid);
        $this->assertNotSame($original->uuid, $fresh, 'One already held must yield a new one.');
        $copy = $this->repo->create('copy', $other, new override_set(), uuid: $fresh);

        $this->assertSame(
            [$original->id],
            array_keys($this->repo->find_by_uuid($original->uuid)),
            'An identifier names one prototype per site.'
        );
        $this->assertSame([$copy->id], array_keys($this->repo->find_by_uuid($fresh)));
    }

    /**
     * Asking for a prototype that does not exist is an error with a message,
     * not a null that propagates.
     */
    public function test_a_missing_prototype_fails_loudly(): void {
        $this->assertNull($this->repo->get(-1));
        $this->expectException(\moodle_exception::class);
        $this->repo->get_or_fail(-1);
    }

    /**
     * The library view asks how much depends on each prototype. Child
     * prototypes are counted from the parent recorded on each one's current
     * version, so a prototype re-parented in a later version counts against
     * its new parent and not its old one.
     */
    public function test_usage_counts_children(): void {
        $parent = $this->repo->create('parent', SITEID, new override_set([], 'parent'));
        $this->repo->create('child_a', SITEID, new override_set([], 'child_a'), $parent->id);
        $this->repo->create('child_b', SITEID, new override_set([], 'child_b'), $parent->id);
        $lonely = $this->repo->create('lonely', SITEID, new override_set([], 'lonely'));

        $counts = $this->repo->usage_counts([$parent->id, $lonely->id]);

        $this->assertSame(2, $counts[$parent->id]['children']);
        $this->assertSame(0, $counts[$lonely->id]['children']);
    }

    /**
     * Asked for a course, the counts separate the children in it from the
     * children anywhere.
     *
     * The library page showed the site-wide figure alone, so a prototype with
     * children in other courses read as having them in the course being
     * browsed -- reported from the test server on 16 November 2026. Both
     * numbers now sit in the cell, which needs both to be countable at once.
     */
    public function test_usage_counts_separates_children_in_one_course(): void {
        $course = $this->getDataGenerator()->create_course();
        $elsewhere = $this->getDataGenerator()->create_course();

        $parent = $this->repo->create('parent', SITEID, new override_set([], 'parent'));
        $this->repo->create('here_a', (int) $course->id, new override_set([], 'here_a'), $parent->id);
        $this->repo->create('here_b', (int) $course->id, new override_set([], 'here_b'), $parent->id);
        $this->repo->create('there', (int) $elsewhere->id, new override_set([], 'there'), $parent->id);
        $this->repo->create('atsite', SITEID, new override_set([], 'atsite'), $parent->id);

        $counts = $this->repo->usage_counts([$parent->id], (int) $course->id);

        $this->assertSame(4, $counts[$parent->id]['children']);
        $this->assertSame(2, $counts[$parent->id]['childrenincourse']);
    }

    /**
     * Without a course the per-course key is absent rather than zero.
     *
     * Zero would read as "no children in this course" when the truth is that
     * no course was named, and the library page distinguishes the two.
     */
    public function test_usage_counts_omits_the_course_key_when_no_course_is_given(): void {
        $parent = $this->repo->create('parent', SITEID, new override_set([], 'parent'));
        $this->repo->create('child', SITEID, new override_set([], 'child'), $parent->id);

        $counts = $this->repo->usage_counts([$parent->id]);

        $this->assertSame(1, $counts[$parent->id]['children']);
        $this->assertArrayNotHasKey('childrenincourse', $counts[$parent->id]);
    }

    /**
     * Every prototype asked about appears in the result, including those
     * nothing depends on, so a caller can index the result without checking.
     */
    public function test_usage_counts_includes_prototypes_with_no_dependants(): void {
        $prototype = $this->repo->create('unused', SITEID, new override_set([], 'unused'));

        $counts = $this->repo->usage_counts([$prototype->id]);

        $this->assertSame(['questions' => 0, 'children' => 0], $counts[$prototype->id]);
    }

    /**
     * Asking about nothing is not an error, since a course may have no
     * prototypes at all.
     */
    public function test_usage_counts_of_nothing(): void {
        $this->assertSame([], $this->repo->usage_counts([]));
    }

    /**
     * A past version can be read back for an editor to open.
     *
     * Bringing an earlier version back is an edit rather than an action of its
     * own, so the repository reads and the ordinary save path writes: there is
     * no `restore_version()`. What the editor needs of the repository is this
     * -- the version, by its number -- and that it brings back everything the
     * version held, the parent included, so that an undo of a re-parenting
     * undoes the re-parenting too.
     */
    public function test_a_past_version_can_be_read_back_for_editing(): void {
        $parent = $this->repo->create('parent', SITEID, new override_set([], 'parent'));
        $child = $this->repo->create('child', SITEID, new override_set(['template' => 'ONE'], 'child'), $parent->id);

        // Detach it and change it, as an author would before regretting it.
        $child = $this->repo->save_new_version($child, new override_set(['template' => 'TWO'], 'child'), null);
        $this->assertNull($child->parentid());

        $first = $this->repo->version_for_editing($child, 1);

        $this->assertSame('ONE', $first->overrides->get('template'));
        $this->assertSame($parent->id, $first->parentid, 'The parent it had has to come back with it.');
        $this->assertCount(2, $this->repo->history($child->id), 'Reading a version must write nothing.');
        $this->assertSame(
            2,
            $this->repo->get_or_fail($child->id)->currentversion->version,
            'And must not change which version is current.'
        );
    }

    /**
     * Asking for a version that does not exist is refused rather than silently
     * doing nothing.
     */
    public function test_reading_a_missing_version_is_refused(): void {
        $prototype = $this->repo->create('p', SITEID, new override_set([], 'p'));

        $this->expectException(\moodle_exception::class);
        $this->repo->version_for_editing($prototype, 99);
    }

    /**
     * The history reports a change of summary, documentation or support file.
     *
     * It reported neither for a long time: `changes_from()` compared the
     * parent and the overrides, so a version that changed only the
     * documentation said *No fields changed* -- denying a change the author
     * had just made. Found on 30 November while answering why a contentless
     * version could exist at all, and the two faults are related: the history
     * has to be able to describe every version it is willing to hold.
     */
    public function test_the_history_reports_every_kind_of_change(): void {
        $prototype = $this->repo->create(
            'p',
            SITEID,
            new override_set(['template' => 'T'], 'p'),
            null,
            'first summary',
            'first documentation'
        );
        $first = $prototype->currentversion;

        // Summary only.
        $prototype = $this->repo->save_new_version(
            $prototype,
            $first->overrides,
            $first->parentid,
            'second summary',
            'first documentation'
        );
        $this->assertSame(
            ['summary'],
            array_keys($this->repo->differences_between($prototype, $first, $prototype->currentversion))
        );

        // Documentation only.
        $second = $prototype->currentversion;
        $prototype = $this->repo->save_new_version(
            $prototype,
            $second->overrides,
            $second->parentid,
            $second->summary,
            'second documentation'
        );
        $this->assertSame(
            ['documentation'],
            array_keys($this->repo->differences_between($prototype, $second, $prototype->currentversion))
        );

        // A support file only.
        $third = $prototype->currentversion;
        $prototype = $this->repo->save_new_version(
            $prototype,
            $third->overrides,
            $third->parentid,
            $third->summary,
            $third->documentation,
            '',
            []
        );
        get_file_storage()->create_file_from_string([
            'contextid' => $this->repo->file_contextid($prototype),
            'component' => prototype_repository::COMPONENT,
            'filearea' => prototype_repository::FILEAREA,
            'itemid' => $prototype->currentversion->id,
            'filepath' => '/',
            'filename' => 'added.py',
        ], "NEW = 1\n");
        $this->assertSame(
            ['supportfiles'],
            array_keys($this->repo->differences_between($prototype, $third, $prototype->currentversion))
        );
    }

    /**
     * A save that would record nothing is reported as changing nothing.
     *
     * The guard the editor asks before it writes, so that the history can
     * never hold a version whose every field is the one before it. Compared
     * against the **current** version, because that is the one a new version
     * would follow.
     */
    public function test_a_save_that_changes_nothing_reports_no_differences(): void {
        $prototype = $this->repo->create(
            'p',
            SITEID,
            new override_set(['template' => 'T'], 'p'),
            null,
            'a summary',
            'some documentation'
        );
        $current = $prototype->currentversion;

        $this->assertSame(
            [],
            $this->repo->differences_from_current(
                $prototype,
                $current->overrides,
                $current->parentid,
                $current->summary,
                $current->documentation,
                []
            ),
            'Saving what is already stored records nothing.'
        );

        // And each kind of change on its own is seen.
        $this->assertSame(
            ['template'],
            array_keys($this->repo->differences_from_current(
                $prototype,
                new override_set(['template' => 'CHANGED'], 'p'),
                $current->parentid,
                $current->summary,
                $current->documentation,
                []
            ))
        );
        $this->assertSame(
            ['summary'],
            array_keys($this->repo->differences_from_current(
                $prototype,
                $current->overrides,
                $current->parentid,
                'a different summary',
                $current->documentation,
                []
            ))
        );
    }

    /**
     * Documentation carries the format it was written in, because it is edited
     * through Moodle's editor like any other text field and a site may not be
     * using HTML.
     */
    public function test_documentation_keeps_its_format(): void {
        $prototype = $this->repo->create(
            'p',
            SITEID,
            new override_set([], 'p'),
            null,
            '',
            '# Markdown documentation',
            false,
            '',
            false,
            [],
            FORMAT_MARKDOWN
        );

        // Moodle's FORMAT_ constants are defined as strings while the column
        // is an integer, so the cast is deliberate and the comparison says so.
        $this->assertSame((int) FORMAT_MARKDOWN, $prototype->currentversion->documentationformat);

        $reloaded = $this->repo->get_or_fail($prototype->id);
        $this->assertSame((int) FORMAT_MARKDOWN, $reloaded->currentversion->documentationformat);
    }

    /**
     * A new version keeps whatever format it is saved with, so editing
     * documentation cannot silently change how it is rendered.
     */
    public function test_a_new_version_keeps_the_format_it_is_given(): void {
        $prototype = $this->repo->create('p', SITEID, new override_set([], 'p'));
        $this->assertSame((int) FORMAT_HTML, $prototype->currentversion->documentationformat);

        $updated = $this->repo->save_new_version(
            $prototype,
            new override_set([], 'p'),
            null,
            '',
            'Plain text now',
            '',
            null,
            FORMAT_PLAIN
        );

        $this->assertSame((int) FORMAT_PLAIN, $updated->currentversion->documentationformat);
    }

    /**
     * The usage report counts questions that depend on a prototype through a
     * descendant as well as directly, because a change to the prototype
     * reaches them just the same.
     */
    public function test_dependants_include_those_reached_through_a_child(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course();
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $generator->create_question_category(
            ['contextid' => \context_course::instance($course->id)->id]
        );

        $parent = $this->repo->create('parent', SITEID, new override_set([], 'parent'));
        $child = $this->repo->create('child', SITEID, new override_set([], 'child'), $parent->id);

        // One question on each, so the parent's report must show both.
        foreach ([$parent->id, $child->id] as $prototypeid) {
            $question = $generator->create_question('coderunner', null, ['category' => $category->id]);
            $DB->set_field(
                'question_coderunner_options',
                'prototypeid',
                $prototypeid,
                ['questionid' => $question->id]
            );
        }

        $bycourse = $this->repo->dependants_by_course($parent->id);

        $this->assertCount(1, $bycourse, 'The two questions are in one course.');
        $this->assertSame((int) $course->id, $bycourse[0]['courseid']);
        $this->assertSame(2, $bycourse[0]['questions'], 'A question reached through the child was missed.');

        // The child's own report sees only its own.
        $this->assertSame(1, $this->repo->dependants_by_course($child->id)[0]['questions']);
    }

    /**
     * A prototype nothing uses reports nothing, rather than failing.
     */
    public function test_a_prototype_with_no_dependants_reports_none(): void {
        $prototype = $this->repo->create('unused', SITEID, new override_set([], 'unused'));

        $this->assertSame([], $this->repo->dependants_by_course($prototype->id));
    }

    /**
     * Pruning keeps the newest few versions and removes the rest.
     *
     * Design section 9's rule, counted by position from the newest rather than
     * by version number, since the numbers have gaps once this has run.
     */
    public function test_pruning_keeps_the_newest_versions(): void {
        $prototype = $this->versions_of('prunable', 6);
        $this->assertCount(6, $this->repo->history($prototype->id));

        $prunable = $this->repo->prunable_versions($prototype->id, 2);
        $this->assertSame([4, 3, 2, 1], array_map(fn($v) => $v->version, $prunable), 'Newest first.');

        $this->assertSame(4, $this->repo->prune_history($prototype, 2));
        $this->assertSame([6, 5], array_keys($this->repo->history($prototype->id)));

        // Idempotent: a second pass has nothing left to take.
        $this->assertSame(0, $this->repo->prune_history($this->repo->get_or_fail($prototype->id), 2));
    }

    /**
     * The published version and the draft survive wherever they sit.
     *
     * The whole of what "still in use" means, now that decision 11 has
     * deferred pinning attempts to versions: if either of these went, the
     * prototype would resolve to nothing or an author would lose work. The
     * fixture puts the published version *outside* the keep window, which a
     * draft does for free -- `save_draft()` leaves `currentversionid` on the
     * published row and points `draftversionid` at the newer one.
     */
    public function test_pruning_never_removes_the_current_version_or_the_draft(): void {
        $prototype = $this->versions_of('inuse', 4);
        $prototype = $this->repo->save_draft(
            $this->repo->get_or_fail($prototype->id),
            new override_set(['template' => 'A DRAFT'], 'inuse'),
            $prototype->currentversion->parentid
        );

        $current = $prototype->currentversion;
        $draft = $prototype->draftversion;
        $this->assertNotNull($draft, 'The fixture needs a draft to be worth anything.');
        $this->assertNotSame($current->id, $draft->id);

        // Keeping one would leave only the draft, which is the newest row, so
        // the published version survives on the in-use rule alone.
        $this->repo->prune_history($prototype, 1);

        $surviving = array_map(fn($v) => $v->id, $this->repo->history($prototype->id));
        $this->assertContains($current->id, $surviving, 'The published version must survive.');
        $this->assertContains($draft->id, $surviving, 'An unpublished draft must survive.');
        $this->assertCount(2, $surviving, 'And nothing else needed keeping.');
    }

    /**
     * A version's support files go with it, and the survivor keeps its own.
     *
     * Each version has a file area of its own, keyed by the version id, so
     * pruning has to take the area as well as the row or the files outlive
     * the history. The file API stores content by hash, so the copy a
     * surviving version holds keeps its content when an older version's
     * reference to the same bytes goes.
     */
    public function test_pruning_removes_a_versions_files_and_keeps_the_survivors(): void {
        $prototype = $this->repo->create('filey', SITEID, new override_set(['template' => 'V1'], 'filey'));
        $first = $prototype->currentversion;
        $this->write_file($prototype, $first->id, 'shared.py', "SHARED = 1\n");

        // Two more versions, each carrying the previous version's files
        // forward, which is what passing null for them means.
        for ($v = 2; $v <= 3; $v++) {
            $prototype = $this->repo->save_new_version(
                $this->repo->get_or_fail($prototype->id),
                new override_set(['template' => "V$v"], 'filey'),
                $first->parentid,
                '',
                '',
                "version $v",
                null
            );
        }
        $current = $prototype->currentversion;
        $this->write_file($prototype, $current->id, 'extra.py', "EXTRA = 1\n");

        $this->assertSame(['shared.py'], array_keys($this->repo->version_files($prototype, $first->id)));

        $this->assertSame(2, $this->repo->prune_history($prototype, 1));

        $this->assertSame(
            [],
            array_keys($this->repo->version_files($prototype, $first->id)),
            'A pruned version must take its file area with it.'
        );
        $survivors = $this->repo->version_files($prototype, $current->id);
        $this->assertSame(['extra.py', 'shared.py'], array_keys($survivors));
        $this->assertSame(
            "SHARED = 1\n",
            $survivors['shared.py']->get_content(),
            'Content shared with a pruned version must still be readable.'
        );
    }

    /**
     * The site-wide pass prunes every prototype and counts what it took.
     *
     * The page's confirm button calls exactly this, which is why the loop is
     * here: a page whose destructive half can only be exercised by trimming
     * every real history on an installation is a page that goes untested.
     */
    public function test_pruning_the_whole_site_counts_what_it_removed(): void {
        $this->versions_of('busy', 5);
        $this->versions_of('busier', 4);
        $this->versions_of('quiet', 2);

        $done = $this->repo->prune_all_histories(2);

        $this->assertSame(
            ['versions' => 5, 'prototypes' => 2],
            $done,
            'Three and two versions from the two with history, and the short one untouched.'
        );
        foreach (['busy' => 2, 'busier' => 2, 'quiet' => 2] as $name => $expected) {
            $prototype = $this->repo->find_by_name_for_course($name, SITEID);
            $this->assertCount($expected, $this->repo->history($prototype->id), "$name kept the wrong number.");
        }

        $this->assertSame(
            ['versions' => 0, 'prototypes' => 0],
            $this->repo->prune_all_histories(2),
            'A second pass has nothing to do.'
        );
    }

    /**
     * A course's pass trims that course's own types and nothing else.
     *
     * The rule the scoped pass exists for: a teacher who may manage
     * prototypes in their own course may prune the history of a type they
     * wrote, and must not reach a site type they can only build on. Seeing a
     * type is not owning it.
     */
    public function test_pruning_a_course_leaves_the_site_library_alone(): void {
        $course = $this->getDataGenerator()->create_course();
        $mine = $this->versions_of('mine', 5, $course->id);
        $theirs = $this->versions_of('theirs', 5);

        $done = $this->repo->prune_histories_for_course($course->id, 2);

        $this->assertSame(
            ['versions' => 3, 'prototypes' => 1],
            $done,
            'Only the course\'s own prototype should have lost anything.'
        );
        $this->assertCount(2, $this->repo->history($mine->id), 'The course\'s own type kept the wrong number.');
        $this->assertCount(
            5,
            $this->repo->history($theirs->id),
            'A site type must survive a course pruning its own library.'
        );
    }

    /**
     * What a course owns is not what a course may use.
     *
     * {@see prototype_repository::list_for_course()} adds the site prototypes,
     * because it answers *what may this course build on*. The scoped
     * maintenance pass needs the other question, and the two must not be
     * confused: answering the first would let a course trim the site's
     * history.
     */
    public function test_owned_by_course_excludes_what_the_course_only_borrows(): void {
        $course = $this->getDataGenerator()->create_course();
        $mine = $this->versions_of('mine', 1, $course->id);
        $theirs = $this->versions_of('theirs', 1);

        $owned = $this->repo->owned_by_course($course->id);
        $usable = $this->repo->list_for_course($course->id);

        $this->assertSame([$mine->id], array_keys($owned), 'Only the course\'s own.');
        $this->assertArrayHasKey($theirs->id, $usable, 'The site type is still one it may build on.');
    }

    /**
     * Keeping fewer than one version is a programming error, not a wipe.
     */
    public function test_pruning_refuses_to_keep_nothing(): void {
        $prototype = $this->versions_of('refused', 2);

        $this->expectException(\coding_exception::class);
        $this->repo->prunable_versions($prototype->id, 0);
    }

    /**
     * Put a support file on one of a prototype's versions.
     *
     * @param \local_coderunner_manager\prototype $prototype the prototype.
     * @param int $versionid the version whose area it belongs in.
     * @param string $filename the file's name.
     * @param string $content its content.
     */
    private function write_file($prototype, int $versionid, string $filename, string $content): void {
        get_file_storage()->create_file_from_string([
            'contextid' => $this->repo->file_contextid($prototype),
            'component' => prototype_repository::COMPONENT,
            'filearea' => prototype_repository::FILEAREA,
            'itemid' => $versionid,
            'filepath' => '/',
            'filename' => $filename,
        ], $content);
    }

    /**
     * A prototype with the given number of versions, each differing.
     *
     * @param string $name the prototype name.
     * @param int $count how many versions it should end up with.
     * @param int $courseid the course to create it in; the site by default.
     * @return \local_coderunner_manager\prototype the prototype.
     */
    private function versions_of(string $name, int $count, int $courseid = SITEID) {
        $prototype = $this->repo->create($name, $courseid, new override_set(['template' => 'V1'], $name));
        for ($v = 2; $v <= $count; $v++) {
            $prototype = $this->repo->save_new_version(
                $this->repo->get_or_fail($prototype->id),
                new override_set(['template' => "V$v"], $name),
                $prototype->currentversion->parentid,
                '',
                '',
                "version $v"
            );
        }

        return $prototype;
    }

    /**
     * A name used by this course's questions through a borrowed prototype is
     * taken, even though the prototype is not in this course's library.
     *
     * Decision 40. Each author did the right thing to reach this state -- the
     * import that would create the local copy deliberately does not look
     * outside the scope it imports into, so it cannot see the borrowed one --
     * which is why the name rule has to.
     */
    public function test_a_name_borrowed_by_this_courses_questions_is_taken(): void {
        global $DB;

        $mine = (int) $this->getDataGenerator()->create_course()->id;
        $theirs = (int) $this->getDataGenerator()->create_course()->id;

        // Their prototype, which my course's question will be built on.
        $borrowed = $this->repo->create('shared_type', $theirs, new override_set([], 'shared_type'));

        $this->assertNull(
            $this->repo->name_clash('shared_type', $mine),
            'Until a question here uses it, another course\'s name is no concern of this one.'
        );

        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $generator->create_question_category(
            ['contextid' => \context_course::instance($mine)->id]
        );
        $question = $generator->create_question('coderunner', null, [
            'category' => $category->id,
            'name' => 'Borrower',
        ]);
        $DB->set_field(
            'question_coderunner_options',
            'prototypeid',
            $borrowed->id,
            ['questionid' => $question->id]
        );

        $this->assertSame(
            'nameinuseborrowed',
            $this->repo->name_clash('shared_type', $mine),
            'A name this course\'s questions resolve is spoken for, wherever the prototype lives.'
        );
        $this->assertNull(
            $this->repo->name_clash('shared_type', (int) $this->getDataGenerator()->create_course()->id),
            'A third course, whose questions use nothing of that name, is unaffected.'
        );
    }

    /**
     * A copy that cannot keep its identifier records the one it gave up.
     *
     * The only record that a fork happened: the identifier it takes instead is
     * random, and nothing else distinguishes the copy from a question type
     * written independently here (decision 40). Asserted on
     * `restore_prototype()` because that is the one door every prototype
     * created from another site's description passes through -- the course
     * restore and both import doors -- which is what makes an unrecorded fork
     * impossible rather than merely unlikely.
     */
    public function test_a_forked_copy_records_the_identifier_it_gave_up(): void {
        $other = (int) $this->getDataGenerator()->create_course()->id;
        $original = $this->repo->create('held', $this->courseid, new override_set([], 'held'));

        $copy = $this->repo->restore_prototype(
            (object) ['name' => 'held', 'uuid' => $original->uuid],
            [['version' => 1, 'overrides' => '{}']],
            $other,
            1
        );

        $this->assertNotSame($original->uuid, $copy->uuid, 'The copy must take an identifier of its own.');
        $this->assertSame(
            $original->uuid,
            $copy->forkedfromuuid,
            'The identifier it gave up is the whole of what makes the fork visible later.'
        );
        $this->assertTrue($copy->is_fork());
        $this->assertSame(
            $copy->forkedfromuuid,
            $this->repo->get_or_fail($copy->id)->forkedfromuuid,
            'And it has to be on the row, not only on the object just returned.'
        );
    }

    /**
     * A prototype created as a copy records what it is a copy of.
     *
     * The library's *Duplicate* makes an ordinary prototype -- its own
     * identifier, its own version 1 -- and the only thing distinguishing it
     * from one written from scratch is this record, which is what the library
     * reads to say *an independent copy of X*. Third door to the same field,
     * after a fork on arrival and the repair.
     */
    public function test_a_created_copy_records_what_it_copied(): void {
        $source = $this->repo->create('original', $this->courseid, new override_set([], 'original'));

        $copy = $this->repo->create(
            'original (copy)',
            $this->courseid,
            new override_set([], 'original (copy)'),
            forkedfromuuid: $source->uuid
        );

        $this->assertNotSame($source->uuid, $copy->uuid, 'A copy is a question type of its own.');
        $this->assertSame($source->uuid, $copy->forkedfromuuid);
        $this->assertTrue($copy->is_fork());
        $this->assertSame(
            $source->uuid,
            $this->repo->get_or_fail($copy->id)->forkedfromuuid,
            'And the record has to be on the row, not only on the object returned.'
        );
        $this->assertNull(
            $this->repo->get_or_fail($source->id)->forkedfromuuid,
            'Copying must not mark the original as a copy of anything.'
        );
    }

    /**
     * A copy whose identifier is free keeps it, and is not a fork.
     *
     * The ordinary case -- the first restore of a course onto a site that has
     * never seen its prototypes -- and worth pinning beside the one above,
     * because a record that were always written would say nothing.
     */
    public function test_a_copy_that_keeps_its_identifier_is_not_a_fork(): void {
        $restored = $this->repo->restore_prototype(
            (object) ['name' => 'arrived', 'uuid' => 'e8e2a3c6-0000-4000-8000-000000000001'],
            [['version' => 1, 'overrides' => '{}']],
            $this->courseid,
            1
        );

        $this->assertSame('e8e2a3c6-0000-4000-8000-000000000001', $restored->uuid);
        $this->assertNull($restored->forkedfromuuid);
        $this->assertFalse($restored->is_fork());
    }

    /**
     * A restored prototype whose name is taken says so in its name.
     *
     * `python3 (restored)` rather than `python3 (2)`: the restore is the one
     * door at which nobody is watching when the rename happens, so the name is
     * the whole of what the library can say about it. An author who meets
     * `python3 (2)` is left to guess whether they made it.
     */
    public function test_a_restored_name_says_it_was_restored(): void {
        $this->assertSame(
            'untaken',
            $this->repo->name_for_restored_copy('untaken', $this->courseid),
            'A free name arrives unmarked: there is nothing to explain.'
        );

        $this->repo->create('contested', $this->courseid, new override_set([], 'contested'));
        $this->assertSame(
            'contested (restored)',
            $this->repo->name_for_restored_copy('contested', $this->courseid)
        );

        // The second restore of the same course, where the marked name is
        // taken as well: the numeric suffix is still the fallback.
        $this->repo->create('contested (restored)', $this->courseid, new override_set([], 'again'));
        $this->assertSame(
            'contested (restored) (2)',
            $this->repo->name_for_restored_copy('contested', $this->courseid)
        );
    }

    /**
     * Drop the unique index on `uuid`, so a test can manufacture duplicates.
     *
     * `make_uuids_unique()` exists for one moment only: a site upgrading to
     * the release that adds the index, which by definition does not have it
     * yet. So reproducing that schema is what testing the repair honestly
     * requires -- not a way round the constraint, but the state the repair was
     * written for. Moodle notices the schema change and rebuilds the test
     * database afterwards, which costs this test a little time and nothing
     * else.
     */
    private function allow_duplicate_identifiers(): void {
        global $DB;

        $dbman = $DB->get_manager();
        $table = new \xmldb_table(prototype_repository::PROTOTYPES);
        $unique = new \xmldb_index('uuid', XMLDB_INDEX_UNIQUE, ['uuid']);
        if ($dbman->index_exists($table, $unique)) {
            $dbman->drop_index($table, $unique);
        }
    }

    /**
     * Duplicated identifiers are repaired, keeping one row per identifier.
     *
     * The preparation for the unique index: the lowest id keeps the identifier
     * and the rest become clones of it.
     */
    public function test_duplicate_identifiers_are_repaired(): void {
        global $DB;

        $this->allow_duplicate_identifiers();

        $one = $this->repo->create('first', (int) SITEID, new override_set([], 'first'));
        $two = $this->repo->create('second', (int) SITEID, new override_set([], 'second'));
        // The state the index will forbid, reached the way a restore reached it.
        $DB->set_field(prototype_repository::PROTOTYPES, 'uuid', $one->uuid, ['id' => $two->id]);

        $renamed = $this->repo->make_uuids_unique();

        $this->assertSame([$two->id => 'second'], $renamed, 'The lowest id keeps the identifier.');
        $this->assertSame(
            $one->uuid,
            $this->repo->get_or_fail($one->id)->uuid,
            "The keeper's identifier must be untouched."
        );
        $this->assertNotSame($one->uuid, $this->repo->get_or_fail($two->id)->uuid);
        $this->assertSame(
            $one->uuid,
            $this->repo->get_or_fail($two->id)->forkedfromuuid,
            'A row the repair re-identifies is a fork, and the library says so from this record.'
        );
        $this->assertSame([], $this->repo->make_uuids_unique(), 'And it is idempotent.');
    }

    /**
     * The repair works on the schema it is actually run against.
     *
     * Which has neither the unique index nor `forkedfromuuid`: the upgrade
     * refuses to proceed at the step that adds the index, and the step adding
     * the column comes after it, so an administrator told to run the script
     * runs it before either exists. Writing the record unconditionally would
     * fail on exactly the one site that needs the repair, and the failure
     * would be a stopped upgrade with a column name in it.
     *
     * **The column is put back in a `finally`**, unlike the index the helper
     * above drops. A missing index changes nothing for any other test, while a
     * missing column fails every later test that reads one -- which is what
     * this test did when it was first written without the restore, and it
     * reported as four unrelated failures elsewhere in the suite.
     */
    public function test_the_repair_runs_without_the_fork_column(): void {
        global $DB;

        $this->allow_duplicate_identifiers();
        $dbman = $DB->get_manager();
        $table = new \xmldb_table(prototype_repository::PROTOTYPES);
        $field = new \xmldb_field('forkedfromuuid', XMLDB_TYPE_CHAR, '36', null, null, null, null, 'uuid');
        $dbman->drop_field($table, $field);

        try {
            $one = $this->repo->create('first', (int) SITEID, new override_set([], 'first'));
            $two = $this->repo->create('second', (int) SITEID, new override_set([], 'second'));
            $DB->set_field(prototype_repository::PROTOTYPES, 'uuid', $one->uuid, ['id' => $two->id]);

            $this->assertSame([$two->id => 'second'], $this->repo->make_uuids_unique());
            $this->assertNotSame(
                $one->uuid,
                $DB->get_field(prototype_repository::PROTOTYPES, 'uuid', ['id' => $two->id]),
                'The repair has to do its job whether or not it can record why.'
            );
        } finally {
            $dbman->add_field($table, $field);
        }
    }

    /**
     * A built-in keeps its identifier, whatever else shares it.
     *
     * Its uuid is derived from its name and is how `install_builtins()` finds
     * what to update, so re-identifying one would lose the site's built-in.
     */
    public function test_a_builtin_keeps_its_identifier(): void {
        global $DB;

        $this->allow_duplicate_identifiers();

        // The impostor is created first, so it holds the lower id: without the
        // built-in rule the ordinary lowest-id tie-break would keep *it* and
        // re-identify the built-in, which is the fault being guarded against.
        $impostor = $this->repo->create('impostor', (int) SITEID, new override_set([], 'impostor'));
        $builtin = $this->repo->create(
            'a_builtin',
            (int) SITEID,
            new override_set([], 'a_builtin'),
            null,
            '',
            '',
            true,
            prototype_installer::builtin_uuid('a_builtin')
        );
        $DB->set_field(prototype_repository::PROTOTYPES, 'uuid', $builtin->uuid, ['id' => $impostor->id]);
        $this->assertLessThan($builtin->id, $impostor->id, 'The fixture needs the impostor to be older.');

        $renamed = $this->repo->make_uuids_unique();

        $this->assertSame([$impostor->id => 'impostor'], $renamed);
        $this->assertSame(
            prototype_installer::builtin_uuid('a_builtin'),
            $this->repo->get_or_fail($builtin->id)->uuid,
            'A built-in must keep the identifier its name derives to.'
        );
    }
}
