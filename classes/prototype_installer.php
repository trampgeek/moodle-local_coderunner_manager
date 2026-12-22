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
 * Populating the prototype tables from CodeRunner 5 data.
 *
 * @package   local_coderunner_manager
 * @copyright 2026 Richard Lobb, The University of Canterbury
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coderunner_manager;

use core_question\local\bank\question_version_status;
use qtype_coderunner\v6\chain_transport;
use qtype_coderunner\v6\field_kind;
use qtype_coderunner\v6\field_registry;
use qtype_coderunner\v6\legacy_converter;
use qtype_coderunner\v6\override_set;

/**
 * Installs the built-in prototypes that ship with CodeRunner, and snapshots the
 * user-defined prototype questions already in the question bank.
 *
 * Both are idempotent: re-running adds a version only where the content has
 * actually changed, so the installer can run on every upgrade and be re-run by
 * hand without piling up versions.
 *
 * Neither touches a question. The question side of the migration is separate.
 */
class prototype_installer {
    /** @var prototype_repository where prototypes are stored. */
    protected prototype_repository $repo;

    /** @var array a tally of what the last run did. */
    protected array $counts = [];

    /**
     * The most questions a sweep will resolve inside an author's own save.
     *
     * Past it the adhoc task takes over. The work per question is small -- the
     * batch writer sends five hundred rows in one UPDATE -- so this is not
     * where the time goes on a reasonable site; what it guards against is the
     * site in the middle of its first migration, where *every* question has a
     * null prototype id and one of them could be a hundred thousand rows of
     * the same name. Saving a prototype must not hang on that.
     */
    const MAX_INLINE_SWEEP = 1000;

    /**
     * @var bool True while prototypes are being created in bulk.
     *
     * An install or a snapshot creates prototypes by the hundred, and every
     * question on the site is waiting for a prototype id at that point, so
     * sweeping per name would do the same work hundreds of times over -- and
     * the task sweeps once at the end anyway.
     */
    private static bool $bulkcreate = false;

    /**
     * The namespace that built-in prototype uuids are generated under.
     *
     * Any fixed UUID serves; this one was generated once and must never change,
     * because changing it would make every built-in look new to every site.
     */
    const BUILTIN_UUID_NAMESPACE = '6f9b1f1e-5c3a-5a4e-9d3b-2c8e7a1d4b60';

    /**
     * The uuid a built-in prototype has, derived from its canonical name.
     *
     * Built-ins are found by uuid rather than by name, because an
     * administrator who customises one keeps the name: the edit splits the
     * prototype, the administrator's copy keeps the name and the id, and the
     * stock copy is renamed (decision 23). An installer matching on name would
     * find the customised one and overwrite it.
     *
     * The uuid is computed rather than stored, so `db/builtin_PROTOTYPES.xml`
     * never had to carry one. Since that file became a prototype export it
     * does carry `<uuid>` elements, inside each `<prototypechain>`, and they
     * are **informational**: the derivation still decides, so a hand-edit of
     * one changes nothing. Keeping one source for the fact is the point --
     * two would let an edited file fork a site's built-ins silently.
     *
     * Being a pure function of the name, it is also the same on every
     * CodeRunner site, which lets a cross-site restore recognise a built-in
     * with no mapping at all.
     *
     * This is a version 5 UUID: SHA-1 over the namespace and the name, with the
     * version and variant bits set as RFC 4122 requires. Moodle's core\uuid
     * generates version 4 only, which is random and therefore no use here.
     *
     * @param string $name the built-in's canonical name, such as 'python3'.
     * @return string the uuid.
     */
    public static function builtin_uuid(string $name): string {
        $namespace = str_replace('-', '', self::BUILTIN_UUID_NAMESPACE);
        $hash = sha1(hex2bin($namespace) . $name);

        return sprintf(
            '%08s-%04s-%04x-%04x-%12s',
            substr($hash, 0, 8),
            substr($hash, 8, 4),
            // Version 5.
            (hexdec(substr($hash, 12, 4)) & 0x0fff) | 0x5000,
            // Variant bits 10xx.
            (hexdec(substr($hash, 16, 4)) & 0x3fff) | 0x8000,
            substr($hash, 20, 12)
        );
    }

    /**
     * Whether this prototype is the stock copy left behind by a split.
     *
     * **The rule is a row-local consequence of decision 23.** A built-in's
     * uuid is derived from its canonical name, and `install_builtins()` writes
     * that derived uuid for every built-in it creates. So a built-in whose
     * **name does not derive to its own uuid** has been renamed away from its
     * canonical name, and the only thing that renames a built-in is
     * {@see prototype_repository::split_builtin()}, which gives the stock copy
     * a ` (stock) ` name while it keeps the uuid.
     *
     * Nothing else can produce such a row: `restore_prototype()` -- the one
     * path a restore or an import creates a prototype by -- writes
     * `builtin => 0` unconditionally, so neither can mint a built-in at all.
     * Checked against the development site, where all nine pristine built-ins
     * derive to their own uuid and the one split product does not.
     *
     * **It is asked of the row itself rather than of its children**, which is
     * what makes it hold after a second split: in that state the derived-uuid
     * row's child is another stock copy, whose name derives to nothing
     * relevant, so a rule that looked downwards would say *not split* exactly
     * where the answer matters most.
     *
     * A stock copy is CodeRunner's to maintain: the next release rewrites it,
     * which is the whole point of the split, and an edit or an import onto it
     * is refused -- see `edit.php` and
     * {@see \qtype_coderunner\v6\prototype_import::classify()}.
     *
     * @param prototype $prototype the prototype to test.
     * @return bool true if it is a stock copy.
     */
    public static function is_stock_copy(prototype $prototype): bool {
        return (bool) $prototype->builtin && self::builtin_uuid($prototype->name) !== $prototype->uuid;
    }

    /**
     * Queue the migration task if the site still needs it.
     *
     * Called from the install step, where the tables have just been created and
     * are therefore empty, and again from every upgrade, where it is the only
     * route back for a site whose task was lost — dropped from the queue, or
     * never queued because the manager was installed before the task existed.
     * Without it such a site has no prototypes and no way to get any.
     *
     * Queueing is cheap and context-free, which is why it is safe in an install
     * or upgrade step when doing the work itself is not: the question banks the
     * migration must search do not exist yet.
     *
     * @return bool true if a task was queued.
     */
    public static function queue_migration_if_needed(): bool {
        global $DB;

        $needed = !$DB->record_exists(prototype_repository::PROTOTYPES, []);

        if (!$needed) {
            // The prototypes are there, but a question may still be waiting for
            // its prototype id — a conversion that stopped part way, or a
            // question restored from a pre-6.0 backup.
            $dbman = $DB->get_manager();
            $table = new \xmldb_table('question_coderunner_options');
            $column = new \xmldb_field('overrides');
            if ($dbman->table_exists($table) && $dbman->field_exists($table, $column)) {
                $needed = $DB->record_exists_select(
                    'question_coderunner_options',
                    'prototypetype = 0 AND overrides IS NULL'
                );
            }
        }

        if (!$needed) {
            return false;
        }

        self::queue_migration();
        return true;
    }

    /**
     * Queue the install and migration task, whatever the state of the data.
     *
     * For the caller that knows the task is wanted and cannot prove it from a
     * query. A course restored from a pre-6.0 backup is the case: its
     * questions are converted as they arrive, so they have overrides
     * documents, but the ones built on the course's own prototypes have no
     * prototype id yet because the prototype questions they name have not been
     * snapshotted into the manager. The restore knows that happened;
     * {@see queue_migration_if_needed()} cannot tell such a question from one
     * that is simply broken, of which a real site has hundreds, and would
     * queue the task on every upgrade for ever if it tried.
     */
    public static function queue_migration(): void {
        // Checking for an existing task, so a second caller does not stack
        // another copy of a task that is still waiting to run.
        \core\task\manager::queue_adhoc_task(new task\install_prototypes(), true);
    }

    /**
     * Repair the questions that were waiting for a prototype of this name.
     *
     * Called when a prototype takes a name it did not have before, by being
     * created or renamed -- the two things an author does. A course restore
     * creates prototypes too and is deliberately not a caller: it is a bulk
     * operation, and it already asks for a sweep of its own through
     * {@see queue_migration()}, which is the case that method exists for.
     *
     * A question whose `coderunnertype` names a prototype that does not exist
     * is broken and stays broken until something of that name appears, and
     * until now nothing noticed when one did: the author created the type the
     * question asked for and the question went on reporting *Missing or broken
     * prototype*, because resolution happens once, at migration time. This is
     * that notice.
     *
     * **Nothing happens unless some question is actually asking for the
     * name**, which is the common case by a wide margin -- a new question type
     * nobody has used yet -- and costs one indexed-ish existence check. A
     * prototype save is a rare operation, so the check is cheap where it
     * matters.
     *
     * The sweep runs here rather than being queued, so that the author who has
     * just created the type sees their questions working on the next page
     * rather than after cron. {@see MAX_INLINE_SWEEP} says when that is handed
     * to the task instead.
     *
     * @param string $name the name the prototype now has.
     */
    public static function sweep_for_new_name(string $name): void {
        global $DB;

        if (self::$bulkcreate) {
            return;
        }

        $waiting = 'prototypetype = 0 AND prototypeid IS NULL AND coderunnertype = :name';
        $params = ['name' => $name];
        if (!$DB->record_exists_select('question_coderunner_options', $waiting, $params)) {
            return;
        }

        if ($DB->count_records_select('question_coderunner_options', $waiting, $params) > self::MAX_INLINE_SWEEP) {
            self::queue_migration();
            return;
        }

        (new question_migrator())->resolve_waiting_for($name);
    }

    /**
     * Run something that creates prototypes in bulk, without sweeping per name.
     *
     * @param callable $create what creates them.
     * @return mixed whatever it returns.
     */
    public static function without_name_sweeps(callable $create): mixed {
        $was = self::$bulkcreate;
        self::$bulkcreate = true;
        try {
            return $create();
        } finally {
            self::$bulkcreate = $was;
        }
    }

    /**
     * @param prototype_repository|null $repo the repository to write through.
     */
    public function __construct(?prototype_repository $repo = null) {
        $this->repo = $repo ?? new prototype_repository();
        $this->reset_counts();
    }

    /**
     * What the last run did: how many prototypes were created, updated with a
     * new version, left alone, or skipped with a reason.
     *
     * @return array counts keyed by outcome.
     */
    public function counts(): array {
        return $this->counts;
    }

    /**
     * Create the Site defaults prototype if it does not exist yet.
     *
     * It sits at the root of every chain and holds the values CodeRunner 5 kept
     * in code and in admin settings, so that a field no prototype and no
     * question sets still has one editable place it comes from. Its initial
     * values are the registry defaults, except the penalty regime, which comes
     * from the admin setting that supplies it today.
     *
     * Unlike a built-in it is **never rewritten**. Site administrators edit it,
     * and an upgrade that overwrote it would silently discard their settings.
     *
     * @return prototype the Site defaults prototype.
     */
    public function ensure_site_defaults(): prototype {
        $existing = $this->repo->site_defaults();
        if ($existing !== null) {
            return $existing;
        }

        $values = [];
        foreach (field_registry::all() as $name => $field) {
            if ($field->kind !== field_kind::INHERITED) {
                // Instance fields belong to a question, and collected fields
                // are gathered per layer rather than defaulted.
                continue;
            }
            if ($field->default === null) {
                // A null default means "not set", such as no CPU time limit,
                // which must stay distinct from a limit of zero.
                continue;
            }
            $values[$name] = $field->default;
        }

        $penaltyregime = get_config('qtype_coderunner', 'default_penalty_regime');
        if ($penaltyregime !== false && $penaltyregime !== '') {
            $values['penaltyregime'] = $penaltyregime;
        }

        return $this->repo->create(
            get_string('sitedefaultsname', 'local_coderunner_manager'),
            SITEID,
            new override_set($values),
            null,
            get_string('sitedefaultssummary', 'local_coderunner_manager'),
            '',
            false,
            '',
            true
        );
    }

    /**
     * Install or update the prototypes that ship with CodeRunner.
     *
     * These become site prototypes marked built-in, and each CodeRunner release
     * updates them, which is how CodeRunner 5 behaves too: its upgrade deletes
     * the built-in prototype questions and reloads them from the same file, so
     * local edits to a built-in are already not preserved.
     *
     * @return array the counts for this run.
     */
    public function install_builtins(): array {
        return self::without_name_sweeps(fn() => $this->install_builtins_internal());
    }

    /**
     * Install the built-ins, without the per-name sweep each creation would
     * otherwise set off. {@see install_builtins()}.
     *
     * @return array the counts.
     */
    private function install_builtins_internal(): array {
        $this->reset_counts();
        $root = $this->repo->site_defaults() ?? $this->ensure_site_defaults();

        foreach ($this->read_builtin_definitions() as $name => $definition) {
            $columns = $definition['columns'];
            $this->upsert(
                $name,
                SITEID,
                legacy_converter::prototype_overrides($columns, $name),
                self::builtin_documentation($name, $columns),
                true,
                $root->id,
                [],
                self::builtin_uuid($name),
                legacy_converter::documentation_format($columns),
                self::builtin_summary($name),
                false,
                // The file is the authority on a built-in's support files, so
                // an array is passed even when it is empty: that is how a
                // release that *removes* a file removes it here.
                $definition['files']
            );
        }
        return $this->counts;
    }

    /**
     * A built-in's documentation, which lives in the question type's language
     * strings rather than in `db/builtin_PROTOTYPES.xml`.
     *
     * The question text of a built-in's prototype question says only "Built-in
     * prototypes are documented in the language strings", which was true of
     * CodeRunner 5, where the authoring form looked the string up to fill its
     * Details panel. Converted literally it makes a prototype whose
     * documentation tells an author to go and read something else, so the
     * string is read here and stored as the documentation it describes.
     *
     * @param string $name the built-in's canonical name.
     * @param array $columns its columns, for the fallback.
     * @return string the documentation.
     */
    protected static function builtin_documentation(string $name, array $columns): string {
        $id = 'qtype_' . $name;
        return get_string_manager()->string_exists($id, 'qtype_coderunner')
            ? get_string($id, 'qtype_coderunner')
            : legacy_converter::documentation($columns);
    }

    /**
     * A built-in's one-line summary, which is what the picker and the library
     * show beside its name.
     *
     * @param string $name the built-in's canonical name.
     * @return string the summary, or an empty string if none is written yet.
     */
    protected static function builtin_summary(string $name): string {
        $id = 'qtype_' . $name . '_summary';
        return get_string_manager()->string_exists($id, 'qtype_coderunner')
            ? get_string($id, 'qtype_coderunner')
            : '';
    }

    /**
     * Snapshot the user-defined prototype questions in the question bank.
     *
     * A prototype question becomes a prototype holding the fields it supplied,
     * inheriting from Site defaults as every prototype does, at the scope of
     * the course whose bank contains it, or at site scope when it lives in the
     * front page's bank. Its question text becomes
     * its documentation. Its answer, test cases and global extra are dropped:
     * the first two have no meaning for a prototype and the third never had any
     * effect.
     *
     * @return array the counts for this run.
     */
    public function snapshot_user_prototypes(): array {
        return self::without_name_sweeps(fn() => $this->snapshot_user_prototypes_internal());
    }

    /**
     * Snapshot the prototype questions, without the per-name sweep each
     * creation would otherwise set off. {@see snapshot_user_prototypes()}.
     *
     * @return array the counts.
     */
    private function snapshot_user_prototypes_internal(): array {
        // Create-only, which is the difference between this and
        // install_builtins(). A built-in is maintained by CodeRunner, so a new
        // release updates it; a user prototype question is converted once and
        // the prototype is the authority afterwards.
        //
        // Updating was the original behaviour and it was wrong in a way that
        // only showed on a site where both existed. This method has to stay
        // re-runnable, for a conversion that stopped part way and for a course
        // restored from a pre-6.0 backup, so it runs on every upgrade — and on
        // each run it re-read every prototype question and wrote a new version
        // of any prototype that differed. An author who edited a prototype in
        // the manager therefore had their edit reverted to whatever the dead
        // prototype question still said, with the commit message "Updated by
        // the CodeRunner prototype installer" against it. Measured on the
        // development site, 14 prototypes were one task run away from exactly
        // that. It is also what lets the legacy prototype-question banner say
        // truthfully that edits there affect nothing else.
        $this->reset_counts();

        $byscope = [];
        foreach ($this->read_user_prototype_questions() as $record) {
            $courseid = $this->scope_of($record);
            if ($courseid === null) {
                $this->counts['skipped']++;
                $this->counts['reasons'][$record->coderunnertype] = 'no course context';
                continue;
            }
            $byscope[$courseid . '/' . $record->coderunnertype][] = $record;
        }

        $root = $this->repo->site_defaults() ?? $this->ensure_site_defaults();

        foreach ($byscope as $key => $records) {
            [$courseid, $name] = explode('/', $key, 2);

            if (count($records) > 1) {
                // More than one prototype question of this name is visible from
                // the same scope. That is the duplicate-prototype condition that
                // already breaks every question using the name, since
                // get_prototype() cannot choose between them. Collapsing them
                // here would silently pick one and make a broken situation look
                // fixed, so they are left alone for the health report and their
                // author to resolve.
                $this->counts['skipped'] += count($records);
                $this->counts['reasons'][$name] = sprintf(
                    '%d prototype questions of this name in the same scope; resolve the duplicates first',
                    count($records)
                );
                continue;
            }

            $record = reset($records);
            $columns = (array) $record;
            $this->upsert(
                $name,
                (int) $courseid,
                legacy_converter::prototype_overrides($columns, $name),
                legacy_converter::documentation($columns),
                false,
                $root->id,
                $this->question_support_files($record),
                '',
                legacy_converter::documentation_format($columns),
                '',
                true
            );
        }
        return $this->counts;
    }

    /**
     * Drop any override whose value is already what the parent chain resolves
     * to, so that a prototype states only what it actually changes.
     *
     * CodeRunner 5 stored a value for every inheritable field of a prototype
     * question, whether the author chose it or not: the editing form defaulted
     * the grader to EqualityGrader and "use Ace" to true, and almost nobody
     * touched either. Carrying those through as explicit overrides would make
     * the prototype state a preference nobody expressed, and would stop it
     * following a later edit to Site defaults — which is the whole point of
     * having Site defaults at the root.
     *
     * Values are compared in their canonical form, so a stored '1' and a
     * resolved 1 count as the same, and null and the empty string count as the
     * same for a string field but not for an integer one.
     *
     * Collected fields are never pruned: every layer contributes to them, so a
     * layer's contribution is not redundant merely because it matches.
     *
     * @param override_set $overrides the candidate overrides.
     * @param int|null $parentid the prototype they will derive from.
     * @return override_set the overrides with the redundant ones removed.
     */
    protected function prune_redundant(override_set $overrides, ?int $parentid): override_set {
        if ($parentid === null) {
            return $overrides;
        }
        $inherited = $this->repo->chain_for($parentid)->resolve();

        foreach ($overrides->names() as $name) {
            $field = field_registry::get($name);
            if (!$field->resolves_to_one_value()) {
                continue;
            }
            $mine = $field->normalise_for_comparison($overrides->get($name));
            $theirs = $field->normalise_for_comparison($inherited->get($name));
            if ($mine === $theirs) {
                $overrides = $overrides->without($name);
            }
        }
        return $overrides;
    }

    /**
     * Create a prototype, or add a version to it when its content has changed.
     *
     * @param string $name the prototype name.
     * @param int $courseid the scope.
     * @param override_set $overrides the fields it supplies.
     * @param string $documentation documentation for question authors.
     * @param bool $builtin whether it ships with CodeRunner.
     * @param int|null $parentid the prototype it derives from, normally Site defaults.
     * @param \stored_file[] $files support files to attach.
     * @param int $documentationformat the format the documentation is written in.
     * @param string $summary the one-line summary the picker shows beside the
     *      name. Written only when the prototype has none: an author's own
     *      summary is theirs, and a later run of the installer must not
     *      overwrite it.
     * @param bool $createonly leave an existing prototype entirely alone.
     * @param array|null $carriedfiles support files carried as `<file>`
     *      elements instead of as stored files, which is the shape
     *      `db/builtin_PROTOTYPES.xml` holds them in. **Null and the empty
     *      array mean different things**: null is a caller with no opinion,
     *      which leaves `$files` and the previous version's files to settle
     *      it, while an array -- empty or not -- is the complete set, so a
     *      release that drops a built-in's file drops it here too.
     */
    protected function upsert(
        string $name,
        int $courseid,
        override_set $overrides,
        string $documentation,
        bool $builtin,
        ?int $parentid = null,
        array $files = [],
        string $uuid = '',
        int $documentationformat = FORMAT_HTML,
        string $summary = '',
        bool $createonly = false,
        ?array $carriedfiles = null
    ): void {
        $overrides = $this->prune_redundant($overrides, $parentid);
        // A built-in is looked up by its uuid, which survives the rename that
        // a split performs; everything else by name within its scope. A
        // built-in whose uuid predates the derived scheme is found by name
        // instead and has the derived uuid written to it, so that this run and
        // every later one can find it the intended way.
        if ($uuid === '') {
            $existing = $this->find($name, $courseid);
        } else {
            $existing = $this->find_by_uuid($uuid);
            if ($existing === null) {
                $existing = $this->repo->find_builtin_by_name($name, $courseid);
                if ($existing !== null) {
                    $this->repo->adopt_uuid($existing, $uuid);
                }
            }
        }

        // A shipped type the site holds but has never flagged, which is the
        // state an import leaves behind: the importer has no notion of
        // creating a built-in, so a file supplying a type the site does not
        // yet have creates an ordinary prototype carrying the shipped uuid.
        // Nothing found it again afterwards -- find_by_uuid() above returns
        // only a flagged row, by design -- so the name clash below skipped it
        // on every later run and the flag could never come back.
        //
        // Reached only when no flagged row carries the uuid, which is what
        // makes it safe for a split: split_builtin() leaves the shipped uuid
        // on the stock copy and that copy is flagged, so an administrator's
        // own copy of a built-in is never dragged back into being one.
        if ($existing === null && $builtin && $uuid !== '') {
            foreach ($this->repo->find_by_uuid($uuid) as $candidate) {
                if ((int) $candidate->courseid === $courseid) {
                    $this->repo->mark_builtin($candidate);
                    $existing = $this->repo->get($candidate->id);
                    break;
                }
            }
        }

        if ($existing === null) {
            if ($this->repo->name_clash($name, $courseid) !== null) {
                // A name taken elsewhere in the scope that this run cannot
                // resolve. Renaming is a deliberate act with a notification
                // attached, which belongs with restore and import, not here.
                $this->counts['skipped']++;
                $this->counts['reasons'][$name] = 'name already in use';
                return;
            }
            $created = $this->repo->create(
                $name,
                $courseid,
                $overrides,
                $parentid,
                $summary,
                $documentation,
                $builtin,
                $uuid,
                false,
                $files,
                $documentationformat
            );
            if ($carriedfiles) {
                chain_transport::write_files($created, $carriedfiles, $this->repo);
            }
            $this->counts['created']++;
            return;
        }

        if ($createonly) {
            // The prototype exists, so this prototype question has already
            // been converted and the prototype is the authority from here on.
            // Counted as unchanged, which is what an operator reading the
            // task's output needs to know: it was left alone.
            $this->counts['unchanged']++;
            return;
        }

        // An author's own summary wins; one supplied here fills a blank.
        $keptsummary = $existing->currentversion->summary !== ''
            ? $existing->currentversion->summary
            : $summary;

        if ($this->unchanged($existing, $overrides, $documentation, $files, $carriedfiles)
                && $keptsummary === $existing->currentversion->summary) {
            $this->counts['unchanged']++;
            return;
        }

        $saved = $this->repo->save_new_version(
            $existing,
            $overrides,
            $existing->parentid(),
            $keptsummary,
            $documentation,
            get_string('installerupdated', 'local_coderunner_manager'),
            // A caller that carries its own files is the authority on them, so
            // the new version starts with none and they are written into it
            // below. Passing null instead would carry the previous version's
            // files forward, leaving one that this release deleted in place
            // for ever.
            $carriedfiles !== null ? [] : ($files ?: null),
            $documentationformat
        );
        if ($carriedfiles) {
            chain_transport::write_files($saved, $carriedfiles, $this->repo);
        }
        $this->counts['updated']++;
    }

    /**
     * Whether a prototype's current version already holds these values, so that
     * re-running the installer adds nothing.
     *
     * @param prototype $prototype the existing prototype.
     * @param override_set $overrides the values this run would store.
     * @param string $documentation the documentation this run would store.
     * @param \stored_file[] $files the support files this run would store.
     * @param array|null $carriedfiles the same, as `<file>` elements, where
     *      that is how the caller has them; it then settles the comparison.
     * @return bool true if nothing would change.
     */
    protected function unchanged(
        prototype $prototype,
        override_set $overrides,
        string $documentation,
        array $files = [],
        ?array $carriedfiles = null
    ): bool {
        $current = $prototype->currentversion;
        if ($current === null) {
            return false;
        }
        $before = $current->overrides->to_array();
        $after = $overrides->to_array();
        ksort($before);
        ksort($after);
        if ($before !== $after || $current->documentation !== $documentation) {
            return false;
        }
        if ($carriedfiles !== null) {
            // Carried as `<file>` elements rather than as stored files, which
            // is the shipped file's shape and an imported prototype's. The
            // question type owns that comparison, and all three callers of it
            // have to answer the same question the same way.
            return chain_transport::files_match($carriedfiles, $prototype, $current->id, $this->repo);
        }
        return $this->same_files($this->repo->version_files($prototype, $current->id), $files);
    }

    /**
     * Whether two sets of support files hold the same names and the same
     * content, compared by the file API's content hashes rather than by reading
     * the files.
     *
     * @param \stored_file[] $stored the files a version already holds.
     * @param \stored_file[] $candidate the files a run would store.
     * @return bool true if they are the same set.
     */
    protected function same_files(array $stored, array $candidate): bool {
        $hash = static function (array $files): array {
            $map = [];
            foreach ($files as $file) {
                if (!$file->is_directory()) {
                    $map[$file->get_filepath() . $file->get_filename()] = $file->get_contenthash();
                }
            }
            ksort($map);
            return $map;
        };
        return $hash($stored) === $hash($candidate);
    }

    /**
     * The support files attached to a prototype question.
     *
     * @param \stdClass $record the prototype question row, with its context id.
     * @return \stored_file[] the files.
     */
    protected function question_support_files(\stdClass $record): array {
        if (empty($record->contextid) || empty($record->questionid)) {
            return [];
        }
        return get_file_storage()->get_area_files(
            (int) $record->contextid,
            'qtype_coderunner',
            'datafile',
            (int) $record->questionid,
            'filename',
            false
        );
    }

    /**
     * Find a prototype by name within one scope.
     *
     * @param string $name the prototype name.
     * @param int $courseid the scope.
     * @return prototype|null the prototype, or null if there is none.
     */
    /**
     * The built-in prototype carrying this uuid, if there is one.
     *
     * A uuid is not unique on a site — a restore may legitimately bring in a
     * copy — so the built-in flag picks out the stock prototype from any
     * copies. After a split the administrator's prototype is no longer a
     * built-in, so it cannot be mistaken for one.
     *
     * @param string $uuid the uuid.
     * @return prototype|null the stock prototype, or null.
     */
    protected function find_by_uuid(string $uuid): ?prototype {
        foreach ($this->repo->find_by_uuid($uuid) as $prototype) {
            if ($prototype->builtin) {
                return $prototype;
            }
        }
        return null;
    }

    /**
     * An existing prototype of this name in this scope, if there is one.
     *
     * @param string $name the name.
     * @param int $courseid the scope.
     * @return prototype|null the prototype, or null.
     */
    protected function find(string $name, int $courseid): ?prototype {
        global $DB;

        $id = $DB->get_field(
            prototype_repository::PROTOTYPES,
            'id',
            ['name' => $name, 'courseid' => $courseid]
        );
        return $id ? $this->repo->get((int) $id) : null;
    }

    /**
     * The scope a prototype question becomes, being the course whose bank holds
     * it, or the site when that course is the front page.
     *
     * @param \stdClass $record a prototype question row, with its context id.
     * @return int|null the course id, or null if the context has no course.
     */
    protected function scope_of(\stdClass $record): ?int {
        $context = \context::instance_by_id($record->contextid, IGNORE_MISSING);
        if (!$context) {
            return null;
        }
        $coursecontext = $context->get_course_context(false);
        return $coursecontext ? (int) $coursecontext->instanceid : null;
    }

    /**
     * The built-in prototype definitions shipped with the question type.
     *
     * The file is a Moodle XML question export, so each prototype is a question
     * element whose option fields are plain child elements. It is parsed here
     * rather than imported, because these become prototypes and not questions.
     *
     * **Unknown elements are ignored rather than refused**, which is what lets
     * the file's format move on without this method: the author rewrote it as
     * a *prototype export* on 29 November, adding `<prototypeuuid>`,
     * `<prototypechain>` and empty `<prototypeid>`/`<overrides>` elements, and
     * the installed result was identical field for field. They arrive in
     * `columns` and `legacy_converter::prototype_overrides()` pulls only the
     * fields the registry knows, so they fall away there. The uuid in
     * particular is informational: a built-in's is derived from its name
     * (decision 23), so an edit of the file's `<uuid>` changes nothing.
     *
     * **The support files come back too**, from inside `<testcases>`, which is
     * where both a prototype export and a CodeRunner 5 question export put
     * them. They were skipped along with the rest of that element until the
     * author asked what would happen when a built-in first needed one: the
     * answer was that it would be dropped in silence, with everything else
     * looking right, so they are read here instead of being left as a trap for
     * whoever added the first one.
     *
     * @return array prototype name => ['columns' => column => value,
     *      'files' => the `<file>` elements, in the shape
     *      {@see \qtype_coderunner\v6\chain_transport::write_files()} reads].
     * @throws \moodle_exception if the file is missing or will not parse.
     */
    protected function read_builtin_definitions(): array {
        global $CFG;

        $path = $CFG->dirroot . '/question/type/coderunner/db/builtin_PROTOTYPES.xml';
        if (!is_readable($path)) {
            throw new \moodle_exception('builtinsmissing', 'local_coderunner_manager', '', $path);
        }

        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_file($path);
        libxml_use_internal_errors($previous);
        if ($xml === false) {
            throw new \moodle_exception('builtinsunreadable', 'local_coderunner_manager', '', $path);
        }

        $definitions = [];
        foreach ($xml->question as $question) {
            if ((string) $question['type'] !== 'coderunner') {
                continue;  // The category element that heads the file.
            }
            $columns = ['questiontext' => (string) $question->questiontext->text];
            foreach ($question->children() as $child) {
                $tag = $child->getName();
                if (in_array($tag, ['name', 'questiontext', 'generalfeedback', 'testcases'], true)) {
                    continue;
                }
                $columns[$tag] = (string) $child;
            }
            $name = $columns['coderunnertype'] ?? '';
            if ($name !== '') {
                $definitions[$name] = ['columns' => $columns, 'files' => self::support_files($question)];
            }
        }
        return $definitions;
    }

    /**
     * One prototype's support files, as the file carries them.
     *
     * They live inside `<testcases>`, which is where CodeRunner 5 read a
     * question's files from and where {@see
     * \qtype_coderunner\v6\prototype_export} therefore writes a prototype's.
     * Returned in the shape the question type's own carried-file pair reads --
     * `chain_transport::write_files()` and `files_match()` -- so that a
     * built-in's files travel through exactly the code an imported
     * prototype's do, rather than through a second implementation of base64
     * and file areas. `simplexml` is converted to that shape here, since this
     * is the one parser in the plugins that is not Moodle's `xmlize`.
     *
     * @param \SimpleXMLElement $question the question element.
     * @return array the `<file>` elements.
     */
    protected static function support_files(\SimpleXMLElement $question): array {
        $files = [];
        foreach ($question->testcases->file ?? [] as $file) {
            $name = (string) $file['name'];
            if ($name === '') {
                continue;
            }
            $files[] = [
                '@' => ['name' => $name, 'path' => (string) $file['path'] ?: '/'],
                '#' => (string) $file,
            ];
        }

        return $files;
    }

    /**
     * The user-defined prototype questions in the question bank.
     *
     * The version conditions match `qtype_coderunner::get_prototype()`: hidden
     * versions are excluded both when finding the most recent version of each
     * prototype and when matching it, so a prototype deleted from the bank is
     * not snapshotted.
     *
     * @return array rows, keyed by question id.
     */
    protected function read_user_prototype_questions(): array {
        global $DB;

        $params = [
            'hidden' => question_version_status::QUESTION_STATUS_HIDDEN,
            'hidden2' => question_version_status::QUESTION_STATUS_HIDDEN,
        ];
        return $DB->get_records_sql("
            SELECT q.id, qco.*, q.questiontext, qc.contextid
              FROM {question_coderunner_options} qco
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
               AND qco.prototypetype = 2
          ORDER BY qco.coderunnertype", $params);
    }

    /**
     * Start a fresh tally.
     */
    protected function reset_counts(): void {
        $this->counts = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0, 'reasons' => []];
    }
}
