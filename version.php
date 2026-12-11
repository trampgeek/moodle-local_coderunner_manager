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
 * Version details for the CodeRunner prototype manager.
 *
 * @package   local_coderunner_manager
 * @copyright 2026 Richard Lobb, The University of Canterbury
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$plugin->version = 2026121100;
$plugin->requires = 2025041400; // Moodle 5.0.0 or later.
// This plugin is part of CodeRunner 6 and is written against the question
// type's `qtype_coderunner\v6` classes -- twelve of them, across eight files --
// which do not exist in CodeRunner 5. Without this, Moodle installs it happily
// beside a 5.x question type and the mismatch surfaces only when
// `install_prototypes` runs, as "Class qtype_coderunner\v6\field_registry not
// found" during a cron run or, worse, during a Behat site install, where the
// unreleased adhoc-task lock's destructor throws over the top of it and the
// real error is never printed. That cost an afternoon on 5 December.
//
// This catches the accident that matters -- a site administrator adding the
// manager to a CodeRunner 5 site through the web interface -- and nothing else,
// so it is a courtesy rather than a guarantee. Core enforces
// `$plugin->dependencies` from `admin/index.php` only, by way of
// `core_plugin_manager::all_plugins_ok()`, so a CLI install never consults it:
// a Behat site install and every CI runner go straight past this. And a version
// number is the only thing it can compare, while both CodeRunner lines number
// by date, so it discriminates only while Version6 stays ahead of master.
// `install_prototypes` checks for the class itself, which is what holds in
// those cases.
$plugin->dependencies = [
    'qtype_coderunner' => 2026120700,
];
$plugin->component = 'local_coderunner_manager';
$plugin->maturity = MATURITY_ALPHA;
$plugin->release = '6.0.0-dev';
