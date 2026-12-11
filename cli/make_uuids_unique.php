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
 * Report, and optionally repair, prototypes that share a stable identifier.
 *
 * Decision 40: an identifier names one prototype per site. Until that is
 * enforced by a unique index, two doors could introduce a second row holding
 * one -- a restore adopting a prototype across courses, and the manager's
 * import, which deliberately gives each course its own copy. A site holding
 * such a pair cannot have the index added, so this is the preparation for it.
 *
 * **Which row keeps the identifier.** A built-in always does: its identifier is
 * derived from its canonical name, and is how the installer finds what to
 * update, so re-identifying one would lose the site's own built-in. Otherwise
 * the oldest row keeps it and the rest become clones.
 *
 * **What a re-identified prototype loses.** Nothing about how it resolves
 * today: questions and child prototypes refer to a prototype by its database
 * id, not by its identifier, so none of them notices. What changes is that it
 * is now a separate question type from the one it was a copy of, so a later
 * release of that type, imported from a file, will no longer match it by
 * identifier -- it will match by name instead, or arrive as a new type.
 *
 * Reports by default and changes nothing. Repairing happens only with --execute.
 *
 * Usage:
 *   php make_uuids_unique.php [--execute]
 *
 * @package   local_coderunner_manager
 * @copyright 2026 Richard Lobb, The University of Canterbury
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require_once(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use local_coderunner_manager\prototype_repository;

[$options, $unrecognised] = cli_get_params(
    ['execute' => false, 'help' => false],
    ['e' => 'execute', 'h' => 'help']
);

if ($options['help'] || $unrecognised) {
    cli_writeln("Report prototypes that share a stable identifier, and optionally repair them.

An identifier should name one prototype per site. Where several share one, the
oldest keeps it -- or the built-in, if one of them is a built-in -- and the rest
are given fresh identifiers. Questions are unaffected: they refer to their
prototype by database id.

Run this before the unique index on the identifier is added.

Options:
  -e, --execute  Make the changes. Without it, nothing is written.
  -h, --help     Show this help.
");
    exit(0);
}

global $DB;

$duplicated = $DB->get_records_sql("
    SELECT uuid, COUNT(*) AS copies
      FROM {" . prototype_repository::PROTOTYPES . "}
  GROUP BY uuid
    HAVING COUNT(*) > 1
  ORDER BY uuid");

if (!$duplicated) {
    cli_writeln('Every prototype has an identifier of its own. Nothing to do.');
    exit(0);
}

cli_writeln(count($duplicated) . ' identifier(s) are held by more than one prototype:');
cli_writeln('');

foreach ($duplicated as $row) {
    cli_writeln("  {$row->uuid}");
    $copies = $DB->get_records(
        prototype_repository::PROTOTYPES,
        ['uuid' => $row->uuid],
        'id ASC',
        'id, name, courseid, builtin, currentversionid'
    );
    foreach ($copies as $copy) {
        $course = $copy->courseid == SITEID
            ? 'site'
            : ($DB->get_field('course', 'shortname', ['id' => $copy->courseid]) ?: "course {$copy->courseid}");
        $version = $DB->get_field(
            prototype_repository::VERSIONS,
            'version',
            ['id' => $copy->currentversionid]
        );
        $questions = $DB->count_records('question_coderunner_options', ['prototypeid' => $copy->id]);
        cli_writeln(sprintf(
            '    id %-6d %-34s %-22s v%-4s %s, %d question row(s)',
            $copy->id,
            $copy->name,
            $course,
            $version === false ? '?' : $version,
            $copy->builtin ? 'built-in' : 'not built-in',
            $questions
        ));
    }
    cli_writeln('');
}

if (!$options['execute']) {
    cli_writeln('Nothing has been changed. Run again with --execute to repair.');
    exit(0);
}

$renamed = (new prototype_repository())->make_uuids_unique();

if (!$renamed) {
    // Reachable only if something changed the table between the report above
    // and now, which is worth saying rather than reporting a silent success.
    cli_writeln('Nothing was changed: no duplicated identifiers were found on the second look.');
    exit(0);
}

cli_writeln('Gave a fresh identifier to ' . count($renamed) . ' prototype(s):');
foreach ($renamed as $id => $name) {
    cli_writeln("  id $id  $name");
}
cli_writeln('');
cli_writeln('Each is now a separate question type from the one it was a copy of. Questions are');
cli_writeln('unaffected, since they refer to their prototype by database id.');
exit(0);
