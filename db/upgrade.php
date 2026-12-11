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
 * Upgrade steps for the CodeRunner prototype manager.
 *
 * @package   local_coderunner_manager
 * @copyright 2026 Richard Lobb, The University of Canterbury
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Apply the upgrade steps.
 *
 * @param int $oldversion the version being upgraded from.
 * @return bool true on success.
 */
function xmldb_local_coderunner_manager_upgrade($oldversion): bool {
    global $DB;

    $dbman = $DB->get_manager();

    if ($oldversion < 2026110501) {
        $table = new xmldb_table('local_coderunner_manager_prototypes');
        $field = new xmldb_field('issitedefaults', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'builtin');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_plugin_savepoint(true, 2026110501, 'local', 'coderunner_manager');
    }

    if ($oldversion < 2026110700) {
        upgrade_plugin_savepoint(true, 2026110700, 'local', 'coderunner_manager');
    }

    if ($oldversion < 2026110701) {
        // Documentation is edited through Moodle's editor, so it carries a
        // format like any other text field. Existing rows default to HTML,
        // which is what every migrated prototype's question text was.
        $table = new xmldb_table('local_coderunner_manager_versions');
        $field = new xmldb_field(
            'documentationformat',
            XMLDB_TYPE_INTEGER,
            '2',
            null,
            XMLDB_NOTNULL,
            null,
            '1',
            'documentation'
        );
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_plugin_savepoint(true, 2026110701, 'local', 'coderunner_manager');
    }

    if ($oldversion < 2026110702) {
        // A prototype may hold one saved but unpublished version. Questions go
        // on resolving against the published one until it is published.
        $table = new xmldb_table('local_coderunner_manager_prototypes');
        $field = new xmldb_field(
            'draftversionid',
            XMLDB_TYPE_INTEGER,
            '10',
            null,
            null,
            null,
            null,
            'currentversionid'
        );
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_plugin_savepoint(true, 2026110702, 'local', 'coderunner_manager');
    }

    if ($oldversion < 2026113002) {
        // One sweep for every site that upgraded to 6.0 before the front page
        // fix. `qtype_coderunner::prototype_contexts()` returned the site's
        // question bank twice for a question in the front page course -- once
        // as the site bank and again as a bank of the question's own course --
        // so the migration counted one prototype as two, read that as "more
        // than one of that name", and left every such question with a null
        // prototype id. They report "Missing or broken prototype" and cannot
        // be edited. Reported from coderunner.org.nz on 30 November.
        //
        // Queued here against a version rather than left to
        // queue_migration_if_needed(), whose standing test is "no overrides
        // document": these rows have one, because the migration converted them
        // and only failed to resolve the reference. That test is deliberately
        // narrow -- it cannot tell a question waiting for its prototype from
        // one that is simply broken, of which a real site has hundreds, and
        // would otherwise queue a sweep on every upgrade for ever.
        \local_coderunner_manager\prototype_installer::queue_migration();
        upgrade_plugin_savepoint(true, 2026113002, 'local', 'coderunner_manager');
    }

    if ($oldversion < 2026121101) {
        // An identifier now names one prototype per site, enforced by the
        // schema rather than by convention (decision 40). Every door that used
        // to introduce a second holder now gives the copy a fresh identifier
        // instead: both import doors, through
        // `prototype_repository::identifier_for_new_copy()`, and the restore.
        //
        // **A site that already holds a pair is stopped here rather than
        // repaired here.** The repair is a deliberate act -- it makes one of
        // the two a separate question type, which a later release of the other
        // will no longer update -- so it belongs to an administrator who can
        // see what they are agreeing to, and `cli/make_uuids_unique.php`
        // reports before it changes anything. What this must not do is let the
        // `ADD UNIQUE INDEX` fail on its own, because a failed upgrade stops
        // the whole site and says nothing about the remedy.
        $duplicated = $DB->count_records_sql("
            SELECT COUNT(*)
              FROM (SELECT uuid
                      FROM {local_coderunner_manager_prototypes}
                  GROUP BY uuid
                    HAVING COUNT(*) > 1) duplicated");
        if ($duplicated > 0) {
            throw new \moodle_exception(
                'upgradeduplicateuuids',
                'local_coderunner_manager',
                '',
                $duplicated
            );
        }

        $table = new xmldb_table('local_coderunner_manager_prototypes');
        // The old index is dropped first because `index_exists()` matches on
        // the indexed fields and not on uniqueness, so it cannot tell the two
        // apart. After the drop there is no index on `uuid` at all and the test
        // below is honest; on a rerun the drop is skipped and the test finds
        // the unique one already there.
        $notunique = new xmldb_index('uuid', XMLDB_INDEX_NOTUNIQUE, ['uuid']);
        if ($dbman->index_exists($table, $notunique)) {
            $dbman->drop_index($table, $notunique);
        }
        $unique = new xmldb_index('uuid', XMLDB_INDEX_UNIQUE, ['uuid']);
        if (!$dbman->index_exists($table, $unique)) {
            $dbman->add_index($table, $unique);
        }
        upgrade_plugin_savepoint(true, 2026121101, 'local', 'coderunner_manager');
    }

    if ($oldversion < 2026121200) {
        // Where a copy had to take a fresh identifier because the site already
        // held the one it arrived with, the identifier it lost (decision 40).
        // It is what the library's row says about such a copy, and the only
        // record that a fork happened at all: the fresh identifier is random
        // and nothing else links the two rows.
        $table = new xmldb_table('local_coderunner_manager_prototypes');
        $field = new xmldb_field('forkedfromuuid', XMLDB_TYPE_CHAR, '36', null, null, null, null, 'uuid');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_plugin_savepoint(true, 2026121200, 'local', 'coderunner_manager');
    }

    // Checked on every upgrade rather than inside a version guard, because the
    // case it recovers from is a task that was lost, which carries no version
    // of its own. It queues nothing when the prototypes are present and every
    // question already has its prototype id.
    \local_coderunner_manager\prototype_installer::queue_migration_if_needed();

    return true;
}
