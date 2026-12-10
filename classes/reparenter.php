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
 * Moving questions from one CodeRunner question type to another.
 *
 * @package   local_coderunner_manager
 * @copyright 2026 Richard Lobb, The University of Canterbury
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coderunner_manager;

use qtype_coderunner\v6\field_registry;
use qtype_coderunner\v6\question_cache;

/**
 * What a reparenting would move, and then moving it.
 *
 * **Open item 25, and the half of it that is not the `UPDATE`.** The operation
 * itself is one statement over `question_coderunner_options` plus a cache
 * invalidation; what the item asks for beside it is *a UI that shows what will
 * move and a check that the target resolves compatibly*, and those are what
 * this class exists to supply. It is reached from the two *what depends on
 * this* pages, which already answer "which courses" and "which questions", so
 * the selection surface is a checkbox column on each rather than a listing of
 * its own (the author's design, 10 December).
 *
 * **Planning and applying are separate calls** over the same selection, as in
 * {@see \qtype_coderunner\v6\prototype_import}: the preview and the
 * confirmation are two requests, and the plan is rebuilt from the selection
 * rather than remembered, so a question edited or deleted in between is seen.
 *
 * Two rules decide what is movable, and both are narrower than the report that
 * leads here.
 *
 * **Only a direct dependant moves.** The usage report lists questions that
 * depend on a prototype *through its children* too -- that is what its *via*
 * column says -- and those are not questions "of this type": moving one would
 * take it off the child its author chose, which is a different operation from
 * the one asked for and never the one meant. So the selection is confined to
 * rows whose `prototypeid` is the source itself, and the rest are reported as
 * withheld rather than silently skipped.
 *
 * **Every version of a question moves, not only the latest.** The report shows
 * one row per question because that is how an author counts them, but a
 * question's settings are stored per version and the older rows point at the
 * source too. Moving only the latest would leave a question half on each type,
 * and deleting the source afterwards -- which is the whole point of the
 * exercise -- would then break its own history. Attempts are not pinned to a
 * prototype version (decision 11) and reviewing an old attempt already
 * resolves against the current prototype, so moving the history changes
 * nothing that a reader of it could see.
 */
class reparenter {
    /** @var prototype_repository the manager's repository. */
    protected prototype_repository $repo;

    /** @var prototype_candidates the capability and scope rules. */
    protected prototype_candidates $candidates;

    /**
     * @param prototype_repository|null $repo the repository to work through.
     * @param prototype_candidates|null $candidates the scope rules.
     */
    public function __construct(
        ?prototype_repository $repo = null,
        ?prototype_candidates $candidates = null
    ) {
        $this->repo = $repo ?? new prototype_repository();
        $this->candidates = $candidates ?? new prototype_candidates($this->repo);
    }

    /**
     * What moving the given questions onto the target would do.
     *
     * The selection arrives as question bank entry ids, which is what the
     * questions page lists and what survives a question being edited between
     * the two requests -- a new version changes the question id and keeps the
     * entry id, so an entry is the thing an author selected.
     *
     * @param int $sourceid the prototype being moved away from.
     * @param int $targetid the prototype being moved to.
     * @param int[] $entryids the question bank entries selected.
     * @return array{movable: array, withheld: array, differences: array,
     *      source: prototype|null, target: prototype|null, problem: string|null}
     */
    public function plan(int $sourceid, int $targetid, array $entryids): array {
        $plan = [
            'movable' => [],
            'withheld' => [],
            'differences' => [],
            'source' => $this->repo->get($sourceid),
            'target' => $this->repo->get($targetid),
            'problem' => null,
        ];

        if ($plan['source'] === null || $plan['target'] === null) {
            $plan['problem'] = 'reparentproblem_gone';
            return $plan;
        }
        if ($sourceid === $targetid) {
            $plan['problem'] = 'reparentproblem_same';
            return $plan;
        }
        // A target that would make the source its own ancestor, or itself: the
        // chain resolver would not terminate and the question would resolve to
        // nothing. Cannot arise from the picker, which offers prototypes and
        // not loops, but this is the door a posted id arrives at.
        if (in_array($targetid, $this->repo->descendant_ids($sourceid), true)) {
            $plan['problem'] = 'reparentproblem_descendant';
            return $plan;
        }
        if (!$this->candidates->may_choose($targetid, $sourceid)) {
            $plan['problem'] = 'reparentproblem_target';
            return $plan;
        }

        foreach ($this->selected_rows($sourceid, $entryids) as $row) {
            if ((int) $row->prototypeid !== $sourceid) {
                // Depends through a child, so not a question of this type.
                $plan['withheld'][] = $row;
                continue;
            }
            if (!usage_report::may_see_bank((int) $row->contextid)) {
                // Counted and not named, exactly as the report that led here
                // counts and does not name it.
                $plan['withheld'][] = $row;
                continue;
            }
            if (!$this->may_move_from_bank((int) $row->contextid)) {
                $plan['withheld'][] = $row;
                continue;
            }
            $plan['movable'][] = $row;
        }

        $plan['differences'] = $this->differences($sourceid, $targetid);

        return $plan;
    }

    /**
     * Carry out a plan, and say what it did.
     *
     * Re-planned from the selection rather than taking the preview's word for
     * it. One `UPDATE` per question bank entry rather than one for the lot:
     * the set is bounded by what an author ticked, and a statement per entry is
     * what lets the count returned be the number actually changed rather than
     * an estimate.
     *
     * @param int $sourceid the prototype being moved away from.
     * @param int $targetid the prototype being moved to.
     * @param int[] $entryids the question bank entries selected.
     * @return array{moved: int, withheld: int, problem: string|null} what happened.
     */
    public function apply(int $sourceid, int $targetid, array $entryids): array {
        global $DB;

        $plan = $this->plan($sourceid, $targetid, $entryids);
        $done = ['moved' => 0, 'withheld' => count($plan['withheld']), 'problem' => $plan['problem']];
        if ($plan['problem'] !== null || !$plan['movable']) {
            return $done;
        }

        $moved = [];
        $transaction = $DB->start_delegated_transaction();
        foreach ($plan['movable'] as $row) {
            // Every version of this entry that still points at the source, not
            // just the version the report showed; see the class comment.
            $select = 'prototypeid = :source AND questionid IN (
                           SELECT qv.questionid
                             FROM {question_versions} qv
                            WHERE qv.questionbankentryid = :entryid)';
            $params = ['source' => $sourceid, 'entryid' => (int) $row->entryid];
            $ids = $DB->get_fieldset_select(question_cache::OPTIONS, 'questionid', $select, $params);
            if (!$ids) {
                continue;
            }
            $DB->set_field_select(question_cache::OPTIONS, 'prototypeid', $targetid, $select, $params);
            $moved = array_merge($moved, $ids);
            $done['moved']++;
        }
        $transaction->allow_commit();

        // After the write, and by id rather than by a select over the source:
        // the rows no longer match it. Every version is uncached, because there
        // is a cache entry per stored question.
        question_cache::uncache(array_map('intval', $moved));

        return $done;
    }

    /**
     * The questions of the selected entries, as the report lists them.
     *
     * Read through the repository's own query so that this page and the report
     * cannot disagree about what depends on a prototype, then filtered to the
     * selection. Filtering here rather than in SQL keeps one definition of
     * *dependant* in one place; the cost is reading a course's dependants to
     * move three of them, which is the same read the page the author came from
     * has just done.
     *
     * @param int $sourceid the prototype being moved away from.
     * @param int[] $entryids the question bank entries selected.
     * @return array the rows, keyed by entry id.
     */
    protected function selected_rows(int $sourceid, array $entryids): array {
        $wanted = array_flip(array_map('intval', $entryids));
        $rows = [];
        foreach ($this->courses_of($sourceid) as $courseid) {
            foreach ($this->repo->dependant_questions($sourceid, $courseid) as $row) {
                if (array_key_exists((int) $row->entryid, $wanted)) {
                    $rows[(int) $row->entryid] = $row;
                }
            }
        }

        return $rows;
    }

    /**
     * The courses whose questions depend on the given prototype.
     *
     * `dependants_by_course()` returns a *list* of rows and not a map keyed by
     * course, and a bank outside any course is reported with a null course id,
     * which `dependant_questions()` wants as zero.
     *
     * @param int $sourceid the prototype.
     * @return int[] course ids, including 0 for banks outside any course.
     */
    protected function courses_of(int $sourceid): array {
        return array_map(
            fn(array $row) => (int) ($row['courseid'] ?? 0),
            $this->repo->dependants_by_course($sourceid)
        );
    }

    /**
     * Whether this user may move a question out of the given bank.
     *
     * The question is about the *course* the bank belongs to, not about the
     * prototype: changing a course's questions is that course's business, and
     * managing the prototype they happen to use is not permission to do it.
     * The same test the questions page already makes of the course it lists.
     *
     * @param int $contextid the bank's context.
     * @return bool true if they may.
     */
    protected function may_move_from_bank(int $contextid): bool {
        $context = \context::instance_by_id($contextid, IGNORE_MISSING);
        if (!$context) {
            return false;
        }
        $course = $context->get_course_context(false);

        return has_capability(
            prototype_candidates::CAPABILITY,
            $course ?: \context_system::instance()
        );
    }

    /**
     * The resolved settings that differ between the two question types.
     *
     * **This is item 25's "check that the target resolves compatibly", and it
     * is a warning rather than a gate.** A gate would be wrong twice over:
     * every reparenting changes *something*, or there would be no reason to do
     * it, so a test for equality would refuse them all; and whether a question
     * still runs afterwards depends on the sandbox, which is outside anything
     * CodeRunner holds. That is decision 34's reasoning about version order,
     * and it applies unchanged here -- so the honest answer is to say which
     * settings change, and point at the bulk tester, which is the only thing
     * that can answer the question this raises.
     *
     * Only the fields the registry knows, and only those whose resolved values
     * differ. A question's own overrides are not consulted: an override wins
     * over both chains, so a field a question sets itself is unaffected by the
     * move and naming it would be noise.
     *
     * @param int $sourceid the prototype being moved away from.
     * @param int $targetid the prototype being moved to.
     * @return array field name => array{from: string, to: string}
     */
    protected function differences(int $sourceid, int $targetid): array {
        $from = $this->repo->chain_for($sourceid)->resolve();
        $to = $this->repo->chain_for($targetid)->resolve();

        $differences = [];
        foreach (field_registry::all() as $name => $field) {
            // A collected field has no single value -- `get()` refuses it --
            // because the template parameters, the UI parameters and the
            // support files are gathered from every layer for the consumer to
            // combine. What a question actually sees is the combination, so
            // that is what is compared: the layers' contributions in chain
            // order, which differ exactly when the combination does.
            if ($field->resolves_to_one_value()) {
                $a = $from->get($field);
                $b = $to->get($field);
            } else {
                $a = array_column($from->layers_of($field), 'value');
                $b = array_column($to->layers_of($field), 'value');
            }
            if ($a === $b) {
                continue;
            }
            $differences[$name] = [
                'from' => self::summarise($a),
                'to' => self::summarise($b),
            ];
        }

        return $differences;
    }

    /**
     * A field's value, short enough to show in a table.
     *
     * A template is hundreds of lines and a set of UI parameters is a JSON
     * document, so the preview says *that* a field differs and leaves *how* to
     * the two prototypes' own pages. Long values are reported by length rather
     * than truncated, because the first eighty characters of two templates are
     * usually identical and a truncation that looks the same on both rows says
     * the opposite of what is meant.
     *
     * @param mixed $value the resolved value.
     * @return string a description of it.
     */
    protected static function summarise($value): string {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if ($value === null) {
            return '';
        }
        if (is_array($value)) {
            $value = json_encode($value);
        }
        $text = (string) $value;
        if (\core_text::strlen($text) > 60) {
            return get_string('reparentlongvalue', 'local_coderunner_manager', \core_text::strlen($text));
        }

        return $text;
    }
}
