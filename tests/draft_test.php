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
 * Unit tests for saving a prototype edit without publishing it.
 *
 * @package   local_coderunner_manager
 * @copyright 2026 Richard Lobb, The University of Canterbury
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coderunner_manager;

use qtype_coderunner\v6\override_set;

defined('MOODLE_INTERNAL') || die();

/**
 * A draft lets an author work on a prototype that thousands of questions
 * depend on without those questions changing under them.
 *
 * The property that matters is that nothing resolves against a draft. Every
 * test here checks what a question would get, not just what the tables hold.
 */
#[\PHPUnit\Framework\Attributes\CoversClass(prototype_repository::class)]
#[\PHPUnit\Framework\Attributes\Group('local_coderunner_manager')]
final class draft_test extends \advanced_testcase {
    /** @var prototype_repository the repository. */
    private prototype_repository $repo;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->repo = new prototype_repository();
    }

    /**
     * Make a prototype with one published version.
     *
     * @return prototype the prototype.
     */
    private function published(): prototype {
        return $this->repo->create('p', SITEID, new override_set(['template' => 'PUBLISHED'], 'p'));
    }

    /**
     * A draft does not change what questions resolve to. This is the whole
     * point of the feature.
     */
    public function test_a_draft_changes_nothing_for_questions(): void {
        $prototype = $this->published();

        $withdraft = $this->repo->save_draft($prototype, new override_set(['template' => 'DRAFT'], 'p'));

        $this->assertTrue($withdraft->has_draft());
        $this->assertSame('DRAFT', $withdraft->draftversion->overrides->get('template'));
        $this->assertSame(
            'PUBLISHED',
            $this->repo->chain_for($prototype->id)->resolve()->get('template'),
            'A question resolved against the draft.'
        );
    }

    /**
     * Publishing makes the draft the version everything resolves against, and
     * leaves no draft behind.
     */
    public function test_publishing_makes_the_draft_current(): void {
        $prototype = $this->repo->save_draft($this->published(), new override_set(['template' => 'DRAFT'], 'p'));

        $published = $this->repo->publish_draft($prototype);

        $this->assertFalse($published->has_draft());
        $this->assertSame('DRAFT', $published->currentversion->overrides->get('template'));
        $this->assertSame('DRAFT', $this->repo->chain_for($prototype->id)->resolve()->get('template'));
    }

    /**
     * Discarding leaves the published version in force and removes the draft
     * from the history, since an abandoned draft is not something an author
     * needs to read later.
     */
    public function test_discarding_leaves_the_published_version_alone(): void {
        $prototype = $this->repo->save_draft($this->published(), new override_set(['template' => 'DRAFT'], 'p'));
        $this->assertCount(2, $this->repo->history($prototype->id));

        $discarded = $this->repo->discard_draft($prototype);

        $this->assertFalse($discarded->has_draft());
        $this->assertSame('PUBLISHED', $this->repo->chain_for($prototype->id)->resolve()->get('template'));
        $this->assertCount(1, $this->repo->history($prototype->id), 'The abandoned draft stayed in the history.');
    }

    /**
     * Saving a second draft replaces the first rather than stacking them up,
     * because an author has one piece of work in progress.
     */
    public function test_a_second_draft_replaces_the_first(): void {
        $prototype = $this->repo->save_draft($this->published(), new override_set(['template' => 'FIRST'], 'p'));
        $prototype = $this->repo->save_draft($prototype, new override_set(['template' => 'SECOND'], 'p'));

        $this->assertSame('SECOND', $prototype->draftversion->overrides->get('template'));
        $this->assertCount(2, $this->repo->history($prototype->id), 'Abandoned drafts accumulated.');
        $this->assertSame('PUBLISHED', $this->repo->chain_for($prototype->id)->resolve()->get('template'));
    }

    /**
     * Publishing when there is nothing to publish is a programming error, not
     * a silent no-op.
     */
    public function test_publishing_without_a_draft_is_refused(): void {
        $this->expectException(\coding_exception::class);
        $this->repo->publish_draft($this->published());
    }

    /**
     * Discarding when there is no draft does nothing and does not complain,
     * so a page can offer it without first checking.
     */
    public function test_discarding_without_a_draft_is_harmless(): void {
        $prototype = $this->published();

        $this->assertFalse($this->repo->discard_draft($prototype)->has_draft());
        $this->assertSame('PUBLISHED', $this->repo->chain_for($prototype->id)->resolve()->get('template'));
    }

    /**
     * The editor's *Save as new version* consumes the draft it was editing.
     *
     * Without this the draft pointer survived the save, and the prototype was
     * left advertising an unpublished draft older than its published version:
     * the banner offered to publish a reversion, the editor reopened on the
     * stale draft rather than on what had just been saved, and the history
     * refuses to open any earlier version while a draft exists.
     */
    public function test_saving_a_new_version_consumes_the_draft(): void {
        $prototype = $this->repo->save_draft($this->published(), new override_set(['template' => 'DRAFT'], 'p'));

        $saved = $this->repo->save_new_version(
            $prototype,
            new override_set(['template' => 'FINISHED'], 'p'),
            null,
            '',
            '',
            '',
            null,
            FORMAT_HTML,
            true
        );

        $this->assertFalse($saved->has_draft(), 'The draft outlived the version that replaced it.');
        $this->assertSame('FINISHED', $saved->currentversion->overrides->get('template'));
        $this->assertSame('FINISHED', $this->repo->chain_for($prototype->id)->resolve()->get('template'));
        $this->assertCount(
            2,
            $this->repo->history($prototype->id),
            'The consumed draft stayed in the history, which would offer a reversion to read.'
        );
    }

    /**
     * A caller that writes a version on the author's behalf leaves the draft
     * alone, which is the default.
     *
     * The installer updating a built-in that a site admin is part way through
     * editing, and redundant_files::drop_redundant(), are both in this case:
     * neither is the author choosing between the two save buttons, and a draft
     * whose overrides they did not touch is still worth publishing.
     */
    public function test_a_version_saved_for_the_author_leaves_the_draft(): void {
        $prototype = $this->repo->save_draft($this->published(), new override_set(['template' => 'DRAFT'], 'p'));

        $saved = $this->repo->save_new_version($prototype, new override_set(['template' => 'ELSEWHERE'], 'p'));

        $this->assertTrue($saved->has_draft(), 'The draft was discarded by a caller that did not ask.');
        $this->assertSame('DRAFT', $saved->draftversion->overrides->get('template'));
        $this->assertSame('ELSEWHERE', $this->repo->chain_for($prototype->id)->resolve()->get('template'));
    }

    /**
     * The site's drafts come back keyed by prototype id, shaped for
     * chain_for()'s override map, and a prototype without one is absent.
     */
    public function test_the_sites_drafts_are_listed_by_prototype(): void {
        $drafted = $this->repo->save_draft($this->published(), new override_set(['template' => 'DRAFT'], 'p'));
        $clean = $this->repo->create('q', SITEID, new override_set(['template' => 'CLEAN'], 'q'));

        $drafts = $this->repo->drafts_by_prototype();

        $this->assertArrayHasKey($drafted->id, $drafts);
        $this->assertArrayNotHasKey($clean->id, $drafts);
        $this->assertSame('DRAFT', $drafts[$drafted->id]->overrides->get('template'));
        $this->assertSame(
            'DRAFT',
            $this->repo->chain_for($drafted->id, null, $drafts)->resolve()->get('template'),
            'The map did not fit chain_for(), which is the only reason it has this shape.'
        );
    }

    /**
     * A caller may ask a chain to read a draft in place of the published
     * version, which is what testing questions against a draft rests on.
     *
     * Nothing is written and nothing else is affected: the same chain resolved
     * without the override in the same request still gives the published value.
     */
    public function test_a_chain_can_be_asked_to_read_a_draft(): void {
        $prototype = $this->repo->save_draft($this->published(), new override_set(['template' => 'DRAFT'], 'p'));

        $withdraft = $this->repo->chain_for(
            $prototype->id,
            null,
            [$prototype->id => $prototype->draftversion]
        );

        $this->assertSame('DRAFT', $withdraft->resolve()->get('template'));
        $this->assertSame(
            'PUBLISHED',
            $this->repo->chain_for($prototype->id)->resolve()->get('template'),
            'Asking for the draft once changed what everything else resolves to.'
        );
    }

    /**
     * An override names one prototype, so an ancestor's draft is read only
     * when it is the ancestor that is asked for.
     */
    public function test_a_draft_override_applies_only_to_the_prototype_named(): void {
        $parent = $this->repo->save_draft(
            $this->repo->create('parent', SITEID, new override_set(['template' => 'PARENT'], 'parent')),
            new override_set(['template' => 'PARENTDRAFT'], 'parent')
        );
        $child = $this->repo->create('child', SITEID, new override_set([], 'child'), $parent->id);

        $this->assertSame('PARENT', $this->repo->chain_for($child->id)->resolve()->get('template'));
        $this->assertSame(
            'PARENTDRAFT',
            $this->repo->chain_for($child->id, null, [$parent->id => $parent->draftversion])
                ->resolve()->get('template'),
            'A child did not inherit through its parent\'s draft when asked to.'
        );
    }

    /**
     * The history offers no way into an earlier version while a draft is
     * outstanding, because the editor holds one version at a time.
     *
     * Offered, it gave a form showing one version beside a banner offering to
     * publish another, and saving as a draft replaced the author's work without
     * saying so. edit.php refuses the parameter on the same condition, which is
     * the half of the rule a test at this level cannot reach.
     */
    public function test_the_history_hides_its_edit_links_while_a_draft_waits(): void {
        $prototype = $this->repo->save_new_version($this->published(), new override_set(['template' => 'SECOND'], 'p'));

        $before = output\history_table::render($prototype, $this->repo->history($prototype->id), true);
        $this->assertStringContainsString('fromversion', $before, 'There was no edit link to lose.');

        $withdraft = $this->repo->save_draft($prototype, new override_set(['template' => 'DRAFT'], 'p'));
        $after = output\history_table::render($withdraft, $this->repo->history($prototype->id), true);

        $this->assertStringNotContainsString('fromversion', $after);
        $this->assertStringContainsString(
            get_string('historyeditblockedbydraft', 'local_coderunner_manager'),
            $after,
            'The links went without the reason going in their place.'
        );
    }
}
