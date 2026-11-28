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
 * Put CodeRunner's own question types back, whatever has become of them.
 *
 * @package   local_coderunner_manager
 * @copyright 2026 Richard Lobb, The University of Canterbury
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_coderunner_manager\prototype_installer;

require_once(__DIR__ . '/../../config.php');
// The installer reads `db/builtin_PROTOTYPES.xml` through the question type's
// legacy converter, which the bootstrap does not load.
require_once($CFG->dirroot . '/question/type/coderunner/questiontype.php');

// **Why this page exists.** `install_builtins()` is idempotent and recreates
// exactly what is missing, but until now its only callers were the manager's
// install and upgrade steps, through `queue_migration_if_needed()` -- whose
// test is "the prototype tables are empty, or some question has no prototype
// id". Delete *some* of the built-ins and neither holds, so not even a plugin
// upgrade brings them back. The author met that for real: he deleted the
// built-ins no question used, and nothing on the site could restore them.
//
// Site scope and site administrators only, which is the rule for every site
// prototype: the capability is declared at course level, so it governs where
// it can be overridden rather than who may change a site-wide question type.
require_login();
$context = context_system::instance();
require_capability('qtype/coderunner:management', $context);
if (!is_siteadmin()) {
    throw new moodle_exception('siteprototypesareadminonly', 'local_coderunner_manager');
}

$url = new moodle_url('/local/coderunner_manager/reinstall.php');
$listurl = new moodle_url('/local/coderunner_manager/index.php');

$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_title(get_string('reinstallbuiltins', 'local_coderunner_manager'));
$PAGE->set_heading(get_string('reinstallbuiltins', 'local_coderunner_manager'));
$PAGE->navbar->add(get_string('prototypelist', 'local_coderunner_manager'), $listurl);
$PAGE->navbar->add(get_string('reinstallbuiltins', 'local_coderunner_manager'));

if (optional_param('confirm', 0, PARAM_BOOL)) {
    require_sesskey();

    $counts = (new prototype_installer())->install_builtins();

    // Counted rather than narrated. The interesting number is nearly always
    // `created`, which is how many had gone missing; `updated` means a
    // built-in here differed from what this release ships, which a release
    // note explains better than this page can.
    redirect(
        $listurl,
        get_string('reinstallbuiltinsdone', 'local_coderunner_manager', (object) [
            'created' => $counts['created'],
            'updated' => $counts['updated'],
            'unchanged' => $counts['unchanged'],
        ]),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

echo $OUTPUT->header();
echo $OUTPUT->confirm(
    get_string('reinstallbuiltinsconfirm', 'local_coderunner_manager'),
    new moodle_url($url, ['confirm' => 1, 'sesskey' => sesskey()]),
    $listurl
);
echo $OUTPUT->footer();
