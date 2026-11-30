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
 * Converting CodeRunner 5 question options to CodeRunner 6 form.
 *
 * @package   local_coderunner_manager
 * @copyright 2026 Richard Lobb, The University of Canterbury
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coderunner_manager;

use core_question\local\bank\question_version_status;
use qtype_coderunner\v6\legacy_converter;
use qtype_coderunner\v6\question_cache;

/**
 * Gives every CodeRunner question a prototype id and an overrides document.
 *
 * Each question's prototype is found once, by CodeRunner 5's name rules, and
 * mapped to the prototype the snapshot created from it. The old option columns
 * are left exactly as they are, so the result can be verified against them and
 * the migration re-run if a fault is found later.
 *
 * Resolution is done from indexes built once rather than by calling
 * get_prototype() per question, which costs several queries each. One site has
 * reported 410,000 questions, and every version of every question has an
 * options row, so per-question queries are not an option.
 */
class question_migrator {
    /** @var string The question type's options table. */
    const OPTIONS = 'question_coderunner_options';

    /** @var int How many rows to convert before writing a batch. */
    const BATCH_SIZE = 500;

    /**
     * The most a single batch's overrides documents may add up to, in bytes.
     *
     * A row count cannot bound the statement, because what each row carries
     * varies by three orders of magnitude: most overrides documents are a few
     * hundred bytes and the development site has one of 152 KB. Five hundred
     * of the large ones is a statement no database will accept -- MariaDB
     * refuses it with *Got a packet bigger than 'max_allowed_packet' bytes*,
     * which is how this was found, on a site whose restored course pushed an
     * ordinary batch over the limit.
     *
     * Half a megabyte is well under the 1 MB that is the smallest
     * max_allowed_packet anyone is likely to be running, leaving room for the
     * CASE skeleton and the parameter names around the values.
     */
    const BATCH_BYTES = 524288;

    /** @var array Prototype questions, keyed by name then context id. */
    private array $prototypesbyname = [];

    /** @var array Manager prototype ids, keyed by name then course id. */
    private array $managerbyname = [];

    /** @var array The prototype context ids to search, keyed by course id. */
    private array $contextsbycourse = [];

    /** @var array The course id of each question context, keyed by context id. */
    private array $coursebycontext = [];

    /** @var array A tally of what the last run did. */
    private array $counts = [];

    /**
     * @var bool Whether this run uncaches the whole question cache at the end
     * rather than each converted question as its batch is written.
     */
    private bool $bulkuncache = false;

    /**
     * @var string|null The one question type a targeted run considers.
     *
     * Set by {@see resolve_waiting_for()}, and null for an ordinary sweep.
     */
    private ?string $onlyname = null;

    /**
     * What the last run did.
     *
     * @return array counts keyed by outcome.
     */
    public function counts(): array {
        return $this->counts;
    }

    /**
     * Convert every question that has not been converted yet.
     *
     * Re-running is safe: a question whose overrides document is already
     * present is skipped unless $force is set, so a partial run can be resumed
     * and a corrected converter can be re-applied deliberately.
     *
     * @param bool $force true to reconvert questions that already have an
     *      overrides document, which is how a corrected migration is re-run.
     * @param callable|null $progress called with (done, total) between batches.
     * @return array the counts for this run.
     */
    public function migrate(bool $force = false, ?callable $progress = null): array {
        global $DB;

        $this->counts = ['converted' => 0, 'broken' => 0, 'skipped' => 0, 'reasons' => []];
        $this->bulkuncache = false;
        $this->build_indexes();

        // Two kinds of row are wanted. One has no overrides document and has
        // never been converted. The other has a document but no prototype id,
        // which is a question whose name could not be resolved when it was
        // written -- and the case that matters is a course restored from a
        // pre-6.0 backup, where the questions are converted as they arrive but
        // the course's own prototype questions have not yet been snapshotted
        // into the manager, so there is nothing of that name to resolve
        // against. Once the snapshot has run, the reference can be made.
        //
        // A question that is simply broken -- no prototype of its name
        // anywhere -- is in the second set too, and is re-examined on every
        // run. That is cheap and it is the honest reading: nothing else
        // distinguishes a question waiting for its prototype from one that
        // will never have it.
        [$where, $params] = $this->rows_to_consider($force, '');
        $total = $DB->count_records_select(self::OPTIONS, $where, $params);
        if ($total === 0) {
            return $this->counts;
        }

        // Converting a question changes what it resolves to, so its cached
        // question data is now wrong -- and the case this matters in is
        // exactly the one the sweep exists for: a course restored from a
        // pre-6.0 backup, whose questions are first written unresolvable and
        // only become resolvable when the course's prototypes have been
        // snapshotted. A question loaded in between is cached broken, and
        // stays broken until something clears it.
        //
        // The decision is made here rather than per batch, because a batch of
        // 500 can tell nothing about whether the run as a whole is past the
        // threshold, and a 410,000-question site would make 410,000 separate
        // calls before the last batch could say so.
        $this->bulkuncache = question_cache::too_many($total);

        [$select, $params] = $this->rows_to_consider($force, 'qco');
        $rs = $DB->get_recordset_sql("
            SELECT qco.*, qc.contextid
              FROM {" . self::OPTIONS . "} qco
              JOIN {question} q ON qco.questionid = q.id
              JOIN {question_versions} qv ON qv.questionid = q.id
              JOIN {question_bank_entries} qbe ON qv.questionbankentryid = qbe.id
              JOIN {question_categories} qc ON qc.id = qbe.questioncategoryid
             WHERE $select
          ORDER BY qco.id", $params);

        $batch = [];
        $bytes = 0;
        $done = 0;
        foreach ($rs as $row) {
            $update = $this->convert_row($row, $force);
            $batch[] = $update;
            $bytes += strlen((string) $update->overrides);
            $done++;

            // Either limit ends the batch: the row count keeps the statement
            // from growing unwieldy when the documents are small, and the byte
            // count keeps it inside max_allowed_packet when they are not.
            if (count($batch) >= self::BATCH_SIZE || $bytes >= self::BATCH_BYTES) {
                $this->write_batch($batch);
                $batch = [];
                $bytes = 0;
                if ($progress) {
                    $progress($done, $total);
                }
            }
        }
        $rs->close();

        if ($batch) {
            $this->write_batch($batch);
        }
        if ($progress) {
            $progress($done, $total);
        }
        if ($this->bulkuncache) {
            question_cache::purge();
        }

        return $this->counts;
    }

    /**
     * Resolve the questions waiting for a prototype of the given name.
     *
     * The repair run. A question whose `coderunnertype` names a prototype that
     * does not exist keeps that name and a null `prototypeid`, and nothing
     * about it changes until something of that name appears; this is what runs
     * when one does ({@see \local_coderunner_manager\prototype_installer::sweep_for_new_name()}).
     *
     * It is {@see migrate()} restricted to the rows that could possibly be
     * repaired -- that one name, and only versions with no prototype -- rather
     * than a second implementation of resolution, which would be a second
     * thing to keep true. The restriction is what makes it safe to run inside
     * an author's save: the work is bounded by how many questions ask for the
     * name just created, not by the size of the bank.
     *
     * @param string $coderunnertype the name a prototype has just taken.
     * @return array the counts for this run.
     */
    public function resolve_waiting_for(string $coderunnertype): array {
        $this->onlyname = $coderunnertype;
        try {
            return $this->migrate();
        } finally {
            $this->onlyname = null;
        }
    }

    /**
     * The rows a run considers, as a WHERE fragment and its parameters.
     *
     * Written once because the count and the recordset have to agree: the
     * count decides whether the whole question cache is purged at the end
     * instead of each question as it is written, and a count taken over a
     * different set than the run would answer for the wrong run.
     *
     * @param bool $force true to reconsider every converted question too.
     * @param string $alias the table's alias in the caller's SQL, or '' when
     *      it has none, as `count_records_select()` does not.
     * @return array [the fragment, its parameters].
     */
    private function rows_to_consider(bool $force, string $alias): array {
        $col = $alias === '' ? '' : $alias . '.';

        if ($this->onlyname !== null) {
            // A targeted run. Versions that already have a prototype are left
            // alone whatever $force says: this run exists because a name
            // appeared, and a question that resolved before did not resolve to
            // the thing that has just been created.
            return [
                "{$col}prototypetype = 0 AND {$col}prototypeid IS NULL AND {$col}coderunnertype = :sweepname",
                ['sweepname' => $this->onlyname],
            ];
        }

        $where = "{$col}prototypetype = 0";
        if (!$force) {
            $where .= " AND ({$col}overrides IS NULL OR {$col}prototypeid IS NULL)";
        }

        return [$where, []];
    }

    /**
     * Convert one options row, without writing it.
     *
     * A row that already has an overrides document keeps it, and only its
     * prototype reference is resolved. That is what the restore case needs,
     * and it is also the one place the two converters are not inverses: an
     * author who clears a pinned field's override leaves columns that describe
     * the same question without recording that the value is inherited, so
     * re-converting such a row would pin the field again. Forcing re-converts
     * regardless, which is what forcing is for.
     *
     * @param \stdClass $row the options row, with its question's context id.
     * @param bool $force re-convert the overrides document as well.
     * @return \stdClass an update with id, prototypeid and overrides.
     */
    protected function convert_row(\stdClass $row, bool $force = false): \stdClass {
        $prototypeid = $this->resolve_prototype($row);
        if ($prototypeid === null) {
            $this->counts['broken']++;
            $this->counts['reasons'][$row->coderunnertype] =
                ($this->counts['reasons'][$row->coderunnertype] ?? 0) + 1;
        } else {
            $this->counts['converted']++;
        }

        $hasdocument = ($row->overrides ?? '') !== '';
        $overrides = $hasdocument && !$force
            ? $row->overrides
            : json_encode(legacy_converter::question_overrides((array) $row)->to_array());

        return (object) [
            'id' => $row->id,
            // Not written; carried so that write_batch() can uncache the
            // question whose resolution it has just changed.
            'questionid' => (int) $row->questionid,
            'prototypeid' => $prototypeid,
            'overrides' => $overrides,
        ];
    }

    /**
     * The manager prototype a question should point at, or null if the question
     * has no resolvable prototype and so stays broken.
     *
     * CodeRunner 5's rules are applied first: the prototype question of that
     * name visible from the question's course, and exactly one of them. The
     * prototype the snapshot created from it is then found by name and scope.
     *
     * @param \stdClass $row the options row, with its question's context id.
     * @return int|null the prototype id, or null if it cannot be resolved.
     */
    protected function resolve_prototype(\stdClass $row): ?int {
        $courseid = $this->course_of_context((int) $row->contextid);
        if ($courseid === null) {
            return null;
        }

        $candidates = $this->prototypesbyname[$row->coderunnertype] ?? [];
        $visible = [];
        foreach ($this->prototype_contexts($courseid) as $contextid) {
            foreach ($candidates[$contextid] ?? [] as $candidate) {
                $visible[] = $candidate;
            }
        }
        if (count($visible) > 1) {
            // More than one of that name is visible, which is what breaks the
            // question under CodeRunner 5 too. Nothing here can choose between
            // them, and guessing would silently give the question a different
            // question type from the one it ran on.
            return null;
        }

        if ($visible) {
            $prototypescope = $this->course_of_context((int) $visible[0]->contextid);
            $resolved = $prototypescope === null
                ? null
                : ($this->managerbyname[$row->coderunnertype][$prototypescope] ?? null);
            if ($resolved !== null) {
                return $resolved;
            }
        }

        // **No prototype question of that name, or one the snapshot did not
        // take.** CodeRunner 6 has no way to create a prototype question --
        // they went on 28 November -- so on a site already upgraded, the only
        // thing an author can do about a question asking for a type that does
        // not exist is to create a prototype of that name in the manager.
        // Without this, the sweep could not see it: the lookup above is for
        // CodeRunner 5 prototype *questions*, and there is none. Every one of
        // the development site's broken questions was in that state, and so
        // was coderunner.org.nz's.
        //
        // The second case is a prototype question the snapshot skipped,
        // which means `prototypetype = 1`: a built-in of some ancient release
        // that this one no longer ships, left in the bank forever because
        // nothing deletes it. `snapshot_user_prototypes()` takes only
        // `prototypetype = 2`, so the name resolved to a question and then to
        // nothing. coderunner.org.nz's `python3_pylint_prog` questions were
        // candidates for this: the pylint types were built-ins in CodeRunner 2
        // and were moved out to the sample file later.
        //
        // The rule is the manager's own, and the one
        // `prototype_repository::find_by_name_for_course()` is documented for
        // -- "the lookup the question type uses when it has only a name to go
        // on". A name is unique among a course's prototypes and all site
        // prototypes together, so own course or site scope is at most one
        // prototype and needs no tie-break. Another course's prototype of that
        // name is **not** taken: a question may be built on one, but only by
        // an author who chose it, never by a name match.
        return $this->managerbyname[$row->coderunnertype][$courseid]
            ?? $this->managerbyname[$row->coderunnertype][(int) SITEID]
            ?? null;
    }

    /**
     * The prototype contexts to search for a course, computed once per course.
     *
     * @param int $courseid the course.
     * @return int[] the context ids.
     */
    protected function prototype_contexts(int $courseid): array {
        global $CFG;

        if (!isset($this->contextsbycourse[$courseid])) {
            // qtype_coderunner lives in the question type's questiontype.php,
            // not in its classes/ directory, so Moodle's class loader cannot
            // find it: it is loaded only by whatever required that file. A web
            // request has, by the time it reaches a question; the restore does
            // it explicitly; the test files each do it themselves. Cron does
            // not, and so the sweep died on its first question with "Class
            // qtype_coderunner not found" every time the task ran.
            require_once($CFG->dirroot . '/question/type/coderunner/questiontype.php');

            $this->contextsbycourse[$courseid] = \qtype_coderunner::prototype_contexts(
                \context_course::instance($courseid)
            );
        }
        return $this->contextsbycourse[$courseid];
    }

    /**
     * The course a context belongs to, computed once per context.
     *
     * @param int $contextid the context.
     * @return int|null the course id, or null if the context has no course.
     */
    protected function course_of_context(int $contextid): ?int {
        if (!array_key_exists($contextid, $this->coursebycontext)) {
            $context = \context::instance_by_id($contextid, IGNORE_MISSING);
            $coursecontext = $context ? $context->get_course_context(false) : false;
            $this->coursebycontext[$contextid] = $coursecontext ? (int) $coursecontext->instanceid : null;
        }
        return $this->coursebycontext[$contextid];
    }

    /**
     * Load every prototype question and every manager prototype once, so that
     * resolving a question is a lookup rather than a query.
     */
    protected function build_indexes(): void {
        global $DB;

        $params = [
            'hidden' => question_version_status::QUESTION_STATUS_HIDDEN,
            'hidden2' => question_version_status::QUESTION_STATUS_HIDDEN,
        ];
        $rows = $DB->get_records_sql("
            SELECT q.id, qco.coderunnertype, qc.contextid
              FROM {" . self::OPTIONS . "} qco
              JOIN {question} q ON qco.questionid = q.id
              JOIN {question_versions} qv ON qv.questionid = q.id
              JOIN {question_bank_entries} qbe ON qv.questionbankentryid = qbe.id
              JOIN {question_categories} qc ON qc.id = qbe.questioncategoryid
             WHERE (qv.version = (SELECT MAX(v.version)
                                    FROM {question_versions} v
                                    JOIN {question_bank_entries} be ON be.id = v.questionbankentryid
                                   WHERE be.id = qbe.id
                                     AND v.status <> :hidden)
                                 )
               AND qv.status <> :hidden2
               AND qco.prototypetype <> 0", $params);

        $this->prototypesbyname = [];
        foreach ($rows as $row) {
            $this->prototypesbyname[$row->coderunnertype][(int) $row->contextid][] = $row;
        }

        $this->managerbyname = [];
        foreach ($DB->get_records(prototype_repository::PROTOTYPES) as $prototype) {
            $this->managerbyname[$prototype->name][(int) $prototype->courseid] = (int) $prototype->id;
        }
    }

    /**
     * Apply a batch of conversions in one statement.
     *
     * A row at a time costs a millisecond or more, which is minutes at several
     * hundred thousand rows. A single UPDATE with CASE expressions does the
     * whole batch at once and, unlike `UPDATE ... JOIN` or a temporary table,
     * needs no per-database-family SQL.
     *
     * @param \stdClass[] $batch the updates to apply.
     */
    protected function write_batch(array $batch): void {
        global $DB;

        if (!$batch) {
            return;
        }

        $ids = array_column($batch, 'id');
        [$insql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'id');

        $protocases = '';
        $overridecases = '';
        foreach ($batch as $i => $update) {
            $params["k$i"] = $update->id;
            $params["p$i"] = $update->prototypeid;
            $params["o$i"] = $update->overrides;
            $protocases .= " WHEN :k$i THEN :p$i";
            // Reuse of a named parameter is not portable, so the key appears
            // once per CASE with its own name.
            $params["j$i"] = $update->id;
            $overridecases .= " WHEN :j$i THEN :o$i";
        }

        $DB->execute(
            'UPDATE {' . self::OPTIONS . '}'
                . " SET prototypeid = CASE id$protocases ELSE prototypeid END,"
                . " overrides = CASE id$overridecases ELSE overrides END"
                . " WHERE id $insql",
            $params
        );

        // Written straight to the table, so nothing else has told core that
        // these questions have changed. A long run uncaches as it goes rather
        // than keeping every id to the end; a run too large for that purges
        // once instead, after the last batch.
        if (!$this->bulkuncache) {
            question_cache::uncache(array_column($batch, 'questionid'));
        }
    }
}
