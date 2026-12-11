<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Restores the prototypes a course backup carries.
 *
 * @package    local_coderunner_manager
 * @copyright  2026, The University of Canterbury
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

use local_coderunner_manager\prototype;
use local_coderunner_manager\prototype_repository;

/**
 * Prototype data read back from a course backup.
 *
 * **An existing prototype is reused, never duplicated.** A prototype arriving
 * in a backup is matched by uuid against what the site already holds, anywhere
 * on it, and only created when there is no match. Either way it is **mapped**
 * -- `set_mapping(prototype_repository::BACKUP_ITEM, $old, $new)` -- and that
 * mapping is the whole of what the question side needs: it is what
 * `restore_qtype_coderunner_plugin::after_restore_question()` reads to point
 * each restored question at its prototype. So reuse and linking are the same
 * fact recorded once, and creating copies here would leave the questions
 * pointing at the copies while the originals kept their own.
 *
 * **Two connection points, because one cannot do the job.** The course point
 * reads the course's own library. The question point is needed as well: the
 * plan writes `course.xml` before the activities annotate the question bank
 * entries they use, so the course hook cannot know which questions are in the
 * backup, and a prototype that only a borrowed question needs has to come
 * through the question element. The question point is *declared* whatever the
 * backup contains, and must stay that way: `restore_structure_step` builds its
 * list of processing objects from the declared path elements, so with no path
 * here this plugin would not be among them and `after_execute_question()` --
 * which brings a question-point prototype's support files across -- would
 * silently never run.
 *
 * **The questions are linked by the question type, not here.** A restored
 * question is written with a null `prototypeid` and its reference recorded, and
 * `restore_qtype_coderunner_plugin::after_restore_question()` resolves every
 * one of them through the mappings this class writes. That stage is scheduled
 * by the final task, so by then both attachment points have been restored; the
 * root task restores questions before the course task restores the course's
 * prototypes, which is why nothing can be resolved earlier. See section 1.3 of
 * the milestones document, and design section 9 for the orderings.
 *
 * @copyright  2026, The University of Canterbury
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class restore_local_coderunner_manager_plugin extends restore_local_plugin {
    /**
     * @var string The item name a *version* is mapped under.
     *
     * Separate from the prototype's, because the support-file area's itemid is
     * the version id: files are restored by mapping the thing they hang off.
     */
    const VERSION_ITEM = 'local_coderunner_manager_version';

    /** @var prototype_repository|null The repository, made once per instance. */
    protected ?prototype_repository $repo = null;

    /**
     * The course's own prototype library.
     *
     * Grouped, so that a prototype arrives with its whole version history in
     * one call: the current version and the draft are named by id, and nothing
     * can decide which local row they became until every version is written.
     *
     * @return restore_path_element[] the paths handled here.
     */
    protected function define_course_plugin_structure() {
        return [
            new restore_path_element(
                'lcm_course_prototype',
                $this->get_pathfor('/prototypes/prototype'),
                true
            ),
            // Declared although nothing processes it, and that is not
            // redundant: the parser only produces a chunk for a path it has
            // been told about, and a grouped parent accumulates its children
            // from those chunks. Without this the prototype arrives with its
            // own fields and no `versions` at all. Core's one grouped example,
            // block_rss_client, declares its children the same way.
            // restore_plugin::define_plugin_structure() leaves this one's
            // processing object null, because by the time it is reached the
            // grouped parent above is already in the list.
            new restore_path_element(
                'lcm_course_version',
                $this->get_pathfor('/prototypes/prototype/versions/version')
            ),
        ];
    }

    /**
     * Prototypes carried by a question rather than by the course.
     *
     * Declared whether or not a backup holds any, because this is also what
     * puts the plugin among the step's processing objects and so what makes
     * `after_execute_question()` run. See the class comment.
     *
     * @return restore_path_element[] the paths handled here.
     */
    protected function define_question_plugin_structure() {
        return [
            new restore_path_element(
                'lcm_question_prototype',
                $this->get_pathfor('/prototypes/prototype'),
                true
            ),
            // As at the course point: the child path has to be declared for
            // the grouped parent to receive it.
            new restore_path_element(
                'lcm_question_version',
                $this->get_pathfor('/prototypes/prototype/versions/version')
            ),
        ];
    }

    /**
     * Handle a prototype met at the course connection point.
     *
     * @param array $data the prototype, with its versions nested.
     */
    public function process_lcm_course_prototype($data) {
        $this->restore_one_prototype($data);
    }

    /**
     * Handle a prototype met at the question connection point.
     *
     * @param array $data the prototype, with its versions nested.
     */
    public function process_lcm_question_prototype($data) {
        $this->restore_one_prototype($data);
    }

    /**
     * Bring the support files of the course's prototypes across.
     *
     * @return void
     */
    public function after_execute_course() {
        $this->add_related_files(
            prototype_repository::COMPONENT,
            prototype_repository::FILEAREA,
            self::VERSION_ITEM
        );
    }

    /**
     * Bring the support files of a question's prototypes across.
     *
     * A backup with data at both connection points reaches this and
     * {@see after_execute_course()}, over the one shared set of version
     * mappings. That is safe rather than a double restore:
     * `restore_dbops::send_files_to_pool()` creates each file only
     * `if (!$fs->file_exists(...))`, so the second pass finds them already
     * there and does nothing.
     *
     * @return void
     */
    public function after_execute_question() {
        $this->add_related_files(
            prototype_repository::COMPONENT,
            prototype_repository::FILEAREA,
            self::VERSION_ITEM
        );
    }

    /**
     * The prototype on this site a backed-up one may be adopted into, if any.
     *
     * **Decision 40's rule, and the whole of what changed.** Three limbs, and
     * a course-scope prototype in some *other* course is deliberately not among
     * them:
     *
     * 1. **site scope**, which covers the built-ins -- never carried in a
     *    backup, and identified by a uuid derived from the canonical name, so
     *    the same on every site -- and any user-written site prototype this
     *    site already has;
     * 2. **this course**, which is the course's own prototype arriving back,
     *    restored at the course attachment point moments earlier;
     * 3. **anywhere on this site, when the backup was made on this site.** Safe
     *    only because of rule 1: with one prototype per identifier per site, a
     *    match here is necessarily the very row the backup was made from, and
     *    not a stranger that happens to share the identifier. This is what
     *    makes a course restored onto its own site -- a course copy, an
     *    import, a rollback -- re-attach to the prototypes it was using,
     *    including ones it borrowed from another course.
     *
     * **Why not `may_use_course()`**, which is how core gates the same decision
     * for shared question banks (`restore_move_module_questions_categories`).
     * The author's objection on 11 December is decisive: full course restores
     * are normally done by administrators, who hold every capability in every
     * course, so the test is unconditionally true in exactly the case that
     * matters -- a whole-server migration -- and the rule would collapse to
     * *always adopt*. The question is not *may this user create this relation?*
     * but *did this relation exist before?*, and `is_samesite()` answers that
     * where course identity is meaningful at all.
     *
     * **And why nothing is adopted across courses from another site.** Course
     * identity does not survive a site boundary, so a match in a third course
     * cannot be distinguished from a course that merely imported the same
     * upstream library; adopting would couple two courses whose staff have no
     * reason to know of each other, which no author could have created through
     * the picker, and which decision 35 would then break when either course was
     * deleted. The copy is made in the restored course instead, and the sharing
     * is rebuilt by hand if it is wanted -- decision 39's tool exists for it.
     *
     * @param prototype_repository $repo the repository to look in.
     * @param string $uuid the identifier the backup carried.
     * @param int $courseid the course being restored into.
     * @return prototype|null the prototype to adopt, or null to create one.
     */
    protected function adoptable(prototype_repository $repo, string $uuid, int $courseid): ?prototype {
        if ($uuid === '') {
            return null;
        }

        // Limbs 1 and 2: this course's own, then the site's.
        $here = $repo->find_in_scope_by_uuid($uuid, $courseid);
        if ($here !== null) {
            return $here;
        }

        // Limb 3.
        if ($this->task->is_samesite()) {
            $matches = $repo->find_by_uuid($uuid);
            return $matches ? reset($matches) : null;
        }

        return null;
    }

    /**
     * Reuse or create the prototype a backup element describes.
     *
     * @param array $data the prototype, with its versions nested.
     */
    protected function restore_one_prototype(array $data): void {
        $record = (object) $data;
        $oldid = (int) $record->id;

        // A prototype can reach us twice: written at both connection points, or
        // needed by two questions. The mapping is the record of having dealt
        // with it.
        if ($this->get_mappingid(prototype_repository::BACKUP_ITEM, $oldid, false) !== false) {
            return;
        }

        $courseid = (int) $this->task->get_courseid();
        $repo = $this->repo();

        $existing = $this->adoptable($repo, (string) ($record->uuid ?? ''), $courseid);
        if ($existing !== null) {
            // Reused, so nothing is written and no files are wanted: the
            // prototype already here keeps the ones it has.
            $this->set_mapping(prototype_repository::BACKUP_ITEM, $oldid, $existing->id);
            return;
        }

        $versions = $data['versions']['version'] ?? [];
        if (!$versions) {
            // A prototype with no version resolves to nothing and cannot be
            // written. Skipping it leaves the questions below it broken and
            // visibly so, which is better than inventing an empty version for
            // them to inherit from.
            return;
        }

        foreach ($versions as &$version) {
            $version['parentid'] = $this->resolve_parent($version, $courseid);
        }
        unset($version);

        // An identifier names one prototype per site (decision 40), so a copy
        // created where the site already holds that identifier takes a fresh
        // one and is a question type of its own from here on. Done inside
        // `restore_prototype()`, which also records the identifier the copy
        // gave up: a fork nobody watched happen is only visible afterwards
        // because of that record.
        //
        // The name is this side's, because the marker it may need is about
        // where the prototype came from and only a restore knows that. A name
        // taken here becomes `python3 (restored)` rather than `python3 (2)`,
        // which is the whole of what the library says about a conflict rename.
        $record->name = $repo->name_for_restored_copy((string) ($record->name ?? ''), $courseid);

        $new = $repo->restore_prototype(
            $record,
            $versions,
            $courseid,
            $this->version_number_of($versions, $record->currentversionid ?? null),
            $this->version_number_of($versions, $record->draftversionid ?? null)
        );
        $this->set_mapping(prototype_repository::BACKUP_ITEM, $oldid, $new->id);

        // The support files hang off the version, so it is the versions that
        // are mapped with restorefiles set. Matched by version number, the one
        // identifier both sides agree on: the backup's version ids are the
        // source site's and mean nothing here.
        $history = $repo->history($new->id);
        foreach ($versions as $version) {
            $number = (int) $version['version'];
            if (isset($history[$number])) {
                $this->set_mapping(self::VERSION_ITEM, (int) $version['id'], $history[$number]->id, true);
                $this->write_inline_files($version, $new, $history[$number]->id, $repo);
                $this->claim_out_of_course_files($version, $new, $repo);
            }
        }
    }

    /**
     * Ask for a version's files when they were written from another context.
     *
     * `add_related_files()` looks for a file under the context the backup was
     * taken from, which is the backed-up course's, and maps it to the new
     * context through the restore's own context mappings. Neither step suits a
     * prototype from *another* course: its files are in `files.xml` under a
     * context nothing asks about, and that context has no mapping here, so
     * asking for it raises `unknown_context_mapping`. A prototype without its
     * `__pystylechecker.py` fails every question under it, so leaving them is
     * not an option.
     *
     * `restore_dbops::send_files_to_pool()` takes both halves explicitly: the
     * old context to look under, and a forced new context to put them in --
     * the escape hatch core added for questions, which "can end belonging to
     * non-standard context mappings". The new context is where the restored
     * prototype's files belong, which the repository decides.
     *
     * Only for a context that differs from the one the task will ask about;
     * the blanket calls in `after_execute_course()` and
     * `after_execute_question()` cover the rest, and are also what a backup
     * taken before the context was recorded still travels by.
     * `send_files_to_pool()` creates a file only when it is not already there,
     * so the overlap costs nothing.
     *
     * @param array $version the backed-up version row, already mapped.
     * @param prototype $new the prototype just created.
     * @param prototype_repository $repo the repository, for the file context.
     */
    protected function claim_out_of_course_files(
        array $version,
        prototype $new,
        prototype_repository $repo
    ): void {
        $filecontextid = (int) ($version['filecontextid'] ?? 0);
        if ($filecontextid === 0 || $filecontextid === (int) $this->task->get_old_contextid()) {
            return;
        }

        \restore_dbops::send_files_to_pool(
            $this->task->get_basepath(),
            $this->task->get_restoreid(),
            prototype_repository::COMPONENT,
            prototype_repository::FILEAREA,
            $filecontextid,
            $this->task->get_userid(),
            self::VERSION_ITEM,
            (int) $version['id'],
            $repo->file_contextid($new)
        );
    }

    /**
     * Write back the support files a version carried in its own XML.
     *
     * The backup carries them base64 in an `inlinefiles` element rather than
     * through Moodle's file annotation, because a prototype written at the
     * question attachment point is written by the final task, which has no
     * inforef, and `restore_load_included_files` loads a file only for a ref
     * it has read or for a component of core's own short list. Before that, a
     * quiz-only backup restored its prototypes without the support files their
     * questions need. {@see backup_prototype_version_element} has the whole
     * reasoning.
     *
     * The files land in the restored prototype's own context and under its own
     * new version id, which is what the repository would have written. Nothing
     * is overwritten: a prototype reused by uuid never reaches this method, and
     * one just created has no files yet.
     *
     * A backup made before this element existed carries nothing here and takes
     * the old route, which is what the `add_related_files()` calls in
     * `after_execute_course()` and `after_execute_question()` remain for.
     *
     * @param array $version the backed-up version row.
     * @param prototype $new the prototype just created.
     * @param int $versionid the new version's id, which owns the files.
     * @param prototype_repository $repo the repository, for the file context.
     */
    protected function write_inline_files(
        array $version,
        prototype $new,
        int $versionid,
        prototype_repository $repo
    ): void {
        $encoded = (string) ($version['inlinefiles'] ?? '');
        if ($encoded === '') {
            return;
        }

        $files = json_decode($encoded, true);
        if (!is_array($files)) {
            $this->log('A prototype version carried unreadable support files', backup::LOG_WARNING);
            return;
        }

        $fs = get_file_storage();
        $contextid = $repo->file_contextid($new);
        foreach ($files as $file) {
            $filename = (string) ($file['filename'] ?? '');
            if ($filename === '') {
                continue;
            }
            $filepath = (string) ($file['filepath'] ?? '/');
            if ($fs->file_exists(
                $contextid,
                prototype_repository::COMPONENT,
                prototype_repository::FILEAREA,
                $versionid,
                $filepath,
                $filename
            )) {
                continue;
            }
            $fs->create_file_from_string([
                'contextid' => $contextid,
                'component' => prototype_repository::COMPONENT,
                'filearea' => prototype_repository::FILEAREA,
                'itemid' => $versionid,
                'filepath' => $filepath,
                'filename' => $filename,
            ], base64_decode((string) ($file['content'] ?? '')));
        }
    }

    /**
     * The local id of the prototype a backed-up version derives from.
     *
     * Four routes, narrowest first, and each exists for a case the one before
     * it cannot reach.
     *
     * **A prototype restored earlier in this restore**, which the backup's
     * parents-before-children ordering guarantees has been seen by now. This is
     * the route for a chain that travelled whole.
     *
     * **Site defaults, by its flag.** It is never backed up -- every site has
     * its own -- and it cannot be found by uuid either, because the installer
     * creates it with a random one, so the target's copy carries a different
     * uuid from the source's. The flag is the only thing about it that crosses
     * a site boundary.
     *
     * **By uuid**, which is how a built-in parent is found: a built-in's uuid is
     * derived from its canonical name (decision 23), so it is the same on every
     * site, and built-ins are excluded from the backup for that reason.
     *
     * **Nothing**, leaving the version a root. Reachable only if a parent is
     * neither in the backup nor on this site, which means a built-in the
     * installer has not created. The chain is then shorter than it was, and the
     * questions below resolve from what remains of it rather than failing --
     * which is the same degradation a missing prototype has always produced.
     *
     * @param array $version the backed-up version row.
     * @param int $courseid the course being restored into.
     * @return int|null the parent's local id, or null for a root.
     */
    protected function resolve_parent(array $version, int $courseid): ?int {
        if (empty($version['parentid'])) {
            return null;
        }

        $mapped = $this->get_mappingid(prototype_repository::BACKUP_ITEM, (int) $version['parentid'], false);
        if ($mapped !== false) {
            return (int) $mapped;
        }

        if (!empty($version['parentissitedefaults'])) {
            return $this->repo()->site_defaults()?->id;
        }

        $byuuid = $this->repo()->find_one_by_uuid((string) ($version['parentuuid'] ?? ''), $courseid);
        return $byuuid?->id;
    }

    /**
     * The version number carrying a given backed-up version id.
     *
     * The current version and the draft are recorded on the prototype as ids,
     * which are the source site's. The number is what survives the crossing.
     *
     * @param array $versions the backed-up version rows.
     * @param mixed $oldversionid the id to find, or null.
     * @return int|null the version number, or null if there is no such version.
     */
    protected function version_number_of(array $versions, $oldversionid): ?int {
        if (empty($oldversionid)) {
            return null;
        }
        foreach ($versions as $version) {
            if ((int) $version['id'] === (int) $oldversionid) {
                return (int) $version['version'];
            }
        }
        return null;
    }

    /**
     * The repository, made once for this instance.
     *
     * @return prototype_repository the repository.
     */
    protected function repo(): prototype_repository {
        return $this->repo ??= new prototype_repository();
    }
}
