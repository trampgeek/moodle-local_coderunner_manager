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
 * Create or edit a CodeRunner prototype.
 *
 * @package   local_coderunner_manager
 * @copyright 2026 Richard Lobb, The University of Canterbury
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_coderunner_manager\form\prototype_form;
use local_coderunner_manager\output\history_table;
use local_coderunner_manager\output\version_diff;
use local_coderunner_manager\prototype_candidates;
use local_coderunner_manager\prototype_installer;
use local_coderunner_manager\prototype_repository;
use qtype_coderunner\v6\override_set;
use qtype_coderunner\v6\prototype_chain;
use qtype_coderunner\v6\settings_form;

require_once(__DIR__ . '/../../config.php');
// The file manager's draft-area helpers are not loaded by the bootstrap.
require_once($CFG->libdir . '/filelib.php');

$id = optional_param('id', 0, PARAM_INT);
$courseid = optional_param('courseid', 0, PARAM_INT);
// Where the viewer is standing, kept because $courseid below becomes the
// prototype's own scope. The two differ for a site prototype opened from a
// course's library, which is the ordinary way a teacher reaches a built-in.
$standingcourseid = $courseid;
// The parent, either as a link's request to create a child of it or as the
// menu's current choice on a reload. The menu posts an empty value while it is
// showing *Choose...*, which cleans to 0, so -1 is what says the page was
// given no parent at all; the two differ to a prototype being created, which
// starts from Site defaults until an author submits it without a parent.
$parentid = optional_param('parentid', -1, PARAM_INT);
// A past version to open in the editor. It writes nothing -- see
// prototype_repository::version_for_editing() -- so it needs no sesskey, and
// the parameter is named for what it does rather than for what the old
// `restore` did, so that a bookmarked link from before cannot silently mean
// something else.
$fromversion = optional_param('fromversion', 0, PARAM_INT);
// A prototype to duplicate, sent here by the library's *Duplicate* icon. The
// page then opens as a *creation* filled from that prototype's current
// version, so the author names and scopes the copy -- and can think better of
// it -- before anything is written. Like `fromversion` it writes nothing of
// itself and so needs no sesskey.
$copyfrom = optional_param('copyfrom', 0, PARAM_INT);
$publish = optional_param('publish', 0, PARAM_BOOL);
$discard = optional_param('discard', 0, PARAM_BOOL);
$diff = optional_param('diff', 0, PARAM_INT);
$allversions = optional_param('allversions', 0, PARAM_BOOL);

$repo = new prototype_repository();

// Not get_or_fail(): a link that has outlived its prototype is an ordinary
// thing to find at the end of an old bookmark, or after deleting one and going
// back. Thrown, it raised a moodle_exception with no link, and
// get_exception_info() fills an empty one in with get_local_referer() -- which
// on a page reached from itself is that same page, so the error page's Continue
// button returned to the error for ever. The library is somewhere that always
// exists. It has to happen here rather than after the capability checks below,
// because those are made against the course the prototype itself belongs to.
$prototype = $id ? $repo->get($id) : null;
// The prototype being copied. Ignored when an id was given too, which would be
// two requests in one: editing wins, because that is the page the author is
// looking at.
$source = (!$id && $copyfrom) ? $repo->get($copyfrom) : null;
if ($copyfrom && !$id && $source === null) {
    // The same courtesy as a stale edit link below: the row has gone, and the
    // library is the page that always exists.
    redirect(
        new moodle_url(
            '/local/coderunner_manager/index.php',
            $courseid ? ['courseid' => $courseid] : []
        ),
        get_string('prototypenotfound', 'local_coderunner_manager', $copyfrom),
        null,
        \core\output\notification::NOTIFY_ERROR
    );
}
if ($id && $prototype === null) {
    redirect(
        new moodle_url(
            '/local/coderunner_manager/index.php',
            $courseid ? ['courseid' => $courseid] : []
        ),
        get_string('prototypenotfound', 'local_coderunner_manager', $id),
        null,
        \core\output\notification::NOTIFY_ERROR
    );
}
if ($prototype) {
    $courseid = $prototype->courseid;
}
$courseid = $courseid ?: SITEID;

require_login($courseid == SITEID ? null : $courseid);
$context = $courseid == SITEID ? context_system::instance() : context_course::instance($courseid);
// A site prototype is every course's business and every author's to *read*:
// design section 9 relies on it, where the export rule is justified by "the
// content is already readable: the editor shows a non-admin every field of a
// site prototype". Editing one is still reserved to administrators, by
// $readonly below -- which is the same read-only path a stock copy already
// takes, and which gates every write on this page.
//
// So the capability is tested where the viewer is standing rather than at
// system level, which is what a teacher holds. A *course* prototype still
// needs the capability in its own course, or standing in one course would be
// permission to read another's library.
//
// Section 8 says "Site-level prototypes stay with site administrators", which
// is what the throw here used to implement. It contradicts section 9 and made
// the builtinreadonly notice unreachable; the author's ruling on 9 December is
// that section 9 is right and section 8's sentence is the error.
if ($prototype && $prototype->is_site_prototype()) {
    $standingcontext = $standingcourseid
        ? context_course::instance($standingcourseid)
        : context_system::instance();
    require_capability('qtype/coderunner:management', $standingcontext);
} else {
    require_capability('qtype/coderunner:management', $context);
}

// A built-in can be edited, which splits it on save so that the change
// survives the next release (decision 23). That is an administrator's job, and
// only from the site prototypes page, where the surrounding text says what the
// consequences are. Everyone else sees it read-only, which they need: choosing
// a prototype means seeing what it sets.
$isbuiltin = $prototype && $prototype->builtin && !$prototype->issitedefaults;

// A **stock copy** -- the half a split leaves behind -- is read-only for
// everyone, administrators included. Editing it would split it again, giving
// a "python3 (stock) (stock)" and a third layer in the chain, and the edit
// would reach nothing: the layer above already overrides the fields an
// administrator customises, so its value goes on winning. Both halves of that
// were measured. The sensible edit is the prototype that inherits from this
// one, which is the row still holding the plain name.
$isstock = $prototype && prototype_installer::is_stock_copy($prototype);
// Asked of prototype_candidates::may_edit(), which is exactly this question
// -- manageable in its own scope, and a site administrator if it is site scoped -- so it is
// asked rather than restated. Broader than the old test, which named built-ins
// only and so left a non-builtin site prototype editable by anyone who reached
// it; the throw above was what actually stopped that.
$readonly = ($prototype && !prototype_candidates::may_edit($prototype)) || $isstock;

$pageparams = $id ? ['id' => $id] : ['courseid' => $courseid];
if ($source) {
    // Carried on the form's own action, so that it survives the no-submit
    // reloads the scope menus make and is still here when the form is saved:
    // without it the copy would be written with no record of what it copied.
    $pageparams['copyfrom'] = $source->id;
}
$url = new moodle_url('/local/coderunner_manager/edit.php', $pageparams);
$listurl = new moodle_url('/local/coderunner_manager/index.php', $courseid == SITEID ? [] : ['courseid' => $courseid]);

$PAGE->set_url($url);
$PAGE->set_context($context);
if ($source) {
    $title = get_string('copyprototype', 'local_coderunner_manager', $source->name);
} else if (!$prototype) {
    $title = get_string('newprototype', 'local_coderunner_manager');
} else if ($readonly) {
    $title = get_string('viewprototype', 'local_coderunner_manager', $prototype->name);
} else {
    $title = get_string('editprototype', 'local_coderunner_manager', $prototype->name);
}
$PAGE->set_title($title);
$PAGE->set_heading($title);
$PAGE->navbar->add(get_string('prototypelist', 'local_coderunner_manager'), $listurl);
$PAGE->navbar->add($title);

// The draft, when there is one: an author editing again continues from what
// they last saved rather than from what is published. A version asked for by
// number wins over both, which is how an author brings an old one back: the
// form opens on it, nothing is written, and saving appends it as a new
// version. Moodle's question history works exactly this way, which is the
// reason this does.
// A copy is filled from the source's *published* version, not its draft: the
// row the author pressed Duplicate on shows the published one, and an
// unpublished draft is somebody's unfinished work rather than the type as it
// stands.
$editing = $prototype?->draftversion ?? $prototype?->currentversion ?? $source?->currentversion;
// Not while a draft is outstanding. The history offers no link in that case --
// see history_table::render() for why -- but the parameter is a plain GET with
// no sesskey, so a bookmark, the back button or a reload after saving a draft
// would otherwise still land on a form showing one version beside a banner
// offering to publish another. Refusing it here is what makes the rule hold,
// and it is why the two notices below can never appear together.
if ($fromversion && !$readonly && $prototype && !$prototype->has_draft()) {
    $editing = $repo->version_for_editing($prototype, $fromversion);
} else {
    $fromversion = 0;
}
$own = $editing ? $editing->overrides : new override_set([], $prototype->name ?? '');

// What the prototype inherits: its parent chain, without the prototype itself.
// An unanswered menu leaves the parent of the version being edited standing,
// which is what an author who has merely glanced at another course's library
// submits; see prototype_form::effective_parentid().
$effectiveparent = prototype_form::effective_parentid(
    $prototype,
    $parentid < 0 ? null : $parentid,
    $repo->site_defaults()?->id,
    $editing
);
$inherited = $effectiveparent
    ? $repo->chain_for($effectiveparent)->resolve()
    : (new prototype_chain([]))->resolve();

// What this prototype may not inherit from: itself and anything descended
// from it, which would make a cycle. The library it may inherit from is the
// form's to ask for -- *Parent* is the same pair of menus as the
// question form's question type, so a parent in another course is reachable
// and the two menus cannot disagree about the same library again.
$exclude = $prototype
    ? array_merge([$prototype->id], $repo->descendant_ids($prototype->id))
    : [];

if (($publish || $discard) && !$readonly && $prototype) {
    require_sesskey();
    if ($publish && $prototype->draftversion && !$repo->differences_between(
        $prototype,
        $prototype->currentversion,
        $prototype->draftversion
    )) {
        // Publishing it would record a version that changed nothing, which is
        // the entry the history should never hold. The draft is left alone
        // rather than quietly removed: discarding is the author's to ask for.
        redirect(
            $url,
            get_string('nothingtopublish', 'local_coderunner_manager'),
            null,
            \core\output\notification::NOTIFY_INFO
        );
    }
    $prototype = $publish ? $repo->publish_draft($prototype) : $repo->discard_draft($prototype);
    redirect($url, get_string($publish ? 'draftpublished' : 'draftdiscarded', 'local_coderunner_manager'));
}


// The language the template is highlighted in: resolved from the whole chain,
// this prototype's own overrides included, or one that sets its own language
// would get no colouring.
$resolved = $effectiveparent
    ? $repo->chain_for($effectiveparent, $own)->resolve()
    : prototype_chain::from_arrays([$own->to_array()])->resolve();
$language = (string) $resolved->get('language');
// And whether the template is edited in Ace at all. Resolved from the same
// chain, because a prototype inherits the setting like any other.
$useace = (bool) $resolved->get('useace');

// The file manager works through a draft area, seeded from the current
// version's files. A prototype being created has none, and a draft area with
// no source is simply empty.
$draftid = file_get_submitted_draft_itemid('supportfiles');
$filesource = $prototype ?? $source;
file_prepare_draft_area(
    $draftid,
    $filesource ? $repo->file_contextid($filesource) : $context->id,
    prototype_repository::COMPONENT,
    prototype_repository::FILEAREA,
    // Seeded from the version being edited, draft included: a version carries
    // a complete set of files, and seeding from the published one instead
    // showed an author continuing a draft the files the draft replaced.
    $editing?->id ?: null,
    ['subdirs' => 0]
);

$form = new prototype_form($url, [
    'prototype' => $prototype,
    'editing' => $editing,
    'inherited' => $inherited,
    'own' => $own,
    'parentid' => $effectiveparent ?? 0,
    'exclude' => $exclude,
    'courseid' => $courseid,
    'readonly' => $readonly,
    'language' => $language,
    // The support files section classifies what is in the draft area, not what
    // the stored version holds, so it needs the id of the area prepared above.
    // The form cannot recover it: file_get_submitted_draft_itemid() returns a
    // fresh id when nothing was submitted, which would be a different, empty
    // area.
    'draftitemid' => $draftid,
    'fromversion' => $fromversion,
]);

$defaults = ['supportfiles' => $draftid];
if ($source && $editing) {
    // Everything the source's current version holds, under a name that is
    // free in the scope the copy will land in. The author renames it in the
    // form more often than not, which is the point of filling the form rather
    // than writing the row: the marker is a starting point, not a decision.
    $defaults['name'] = $repo->free_name(
        get_string('copyname', 'local_coderunner_manager', $source->name),
        $courseid
    );
    $defaults['summary'] = $editing->summary;
    $defaults['documentation'] = [
        'text' => $editing->documentation,
        'format' => $editing->documentationformat,
    ];
    // Offered, not imposed, as the restored-version message below is: it is
    // the author's note to write, and this is what the version is.
    $defaults['commitmessage'] = get_string('copiedfrom', 'local_coderunner_manager', $source->name);
}
if ($fromversion && $editing) {
    // Offered rather than imposed: the author came here to bring a version
    // back, and this is what that is, but it is their message to write.
    $defaults['commitmessage'] = get_string(
        'restoredfromversion',
        'local_coderunner_manager',
        $fromversion
    );
}
$form->set_data($defaults);

if ($form->is_cancelled()) {
    redirect($listurl);
}

if (!$readonly && ($data = $form->get_data())) {
    $overrides = settings_form::overrides_from(
        $data,
        prototype_form::sections(),
        $own,
        $data->name
    );
    $newparent = empty($data->parentid) ? null : (int) $data->parentid;

    // An editor element submits an array of text and format.
    $documentation = $data->documentation['text'] ?? '';
    $documentationformat = (int) ($data->documentation['format'] ?? FORMAT_HTML);

    // Whatever is in the draft area is what the new version holds. An empty
    // array is meaningful — the author removed every file — so it is passed
    // as an array and not folded into null, which would carry the old set
    // forward instead.
    $submittedfiles = array_values(get_file_storage()->get_area_files(
        context_user::instance($USER->id)->id,
        'user',
        'draft',
        $data->supportfiles,
        'filename',
        false
    ));

    $splitinto = null;
    $asdraft = !empty($data->savedraft);

    if ($prototype) {
        if ($prototype->builtin && !$prototype->issitedefaults) {
            // The first edit to a built-in splits it: the stock content moves
            // to a copy that releases keep updating, and this prototype keeps
            // its id, its children and its questions.
            $prototype = $repo->split_builtin($prototype);
            $splitinto = $prototype->parentid();
        }
        $renamed = $data->name !== $prototype->name;
        if ($renamed) {
            $prototype = $repo->rename($prototype, $data->name);
        }

        // **A version is only recorded when it records something.** Asked
        // after the rename, because a name lives on the prototype and not on
        // its versions: a save that only renames has already done its work
        // here, and is reported as the save it was rather than as nothing.
        $differences = $repo->differences_from_current(
            $prototype,
            $overrides,
            $splitinto ?? $newparent,
            $data->summary,
            $documentation,
            $submittedfiles
        );
        if (!$differences && !$renamed) {
            redirect(
                $url,
                get_string('nothingtosave', 'local_coderunner_manager'),
                null,
                \core\output\notification::NOTIFY_INFO
            );
        }

        if ($differences) {
            // Spelt out rather than dispatched through a variable method name,
            // because the two are no longer the same call: a new version
            // consumes the draft the author has been editing, and a draft save
            // replaces it. Only the editor passes $replacedraft; see
            // prototype_repository::save_new_version().
            if ($asdraft) {
                $repo->save_draft(
                    $prototype,
                    // A split leaves the stock copy as the parent, which the
                    // form did not know about when it was built.
                    $overrides,
                    $splitinto ?? $newparent,
                    $data->summary,
                    $documentation,
                    $data->commitmessage,
                    $submittedfiles,
                    $documentationformat
                );
            } else {
                $repo->save_new_version(
                    $prototype,
                    $overrides,
                    $splitinto ?? $newparent,
                    $data->summary,
                    $documentation,
                    $data->commitmessage,
                    $submittedfiles,
                    $documentationformat,
                    true
                );
            }
        }
    } else {
        $repo->create(
            $data->name,
            $courseid,
            $overrides,
            $newparent,
            $data->summary,
            $documentation,
            false,
            '',
            false,
            $submittedfiles,
            $documentationformat,
            // What this is a copy of, where it is one. The copy carries an
            // identifier of its own -- it is a separate question type from the
            // moment it is made, and a later release of the original will not
            // reach it -- so the library's row says where it came from.
            forkedfromuuid: $source?->uuid,
            // A prototype written from scratch has no previous state to
            // describe, so this is empty for one; a copy says what it is a
            // copy of, which is the only record of that once it is renamed.
            commitmessage: $source ? $data->commitmessage : ''
        );
    }

    if ($splitinto !== null) {
        redirect($listurl, get_string(
            'builtinsplit',
            'local_coderunner_manager',
            $repo->get_or_fail($splitinto)->name
        ));
    }
    if ($asdraft) {
        redirect($url, get_string('draftsaved', 'local_coderunner_manager'));
    }
    redirect($listurl, get_string('prototypesaved', 'local_coderunner_manager', $data->name));
}

// Code and JSON fields are edited in Ace, which the question type ships
// along with the wrapper that attaches it (decision 22). The template is
// highlighted in whatever language the prototype resolves to, and is a plain
// textarea where the prototype clears *Template uses ace* -- passed through so
// that this editor and the question form behave identically, which is the
// point of sharing settings_form at all.
settings_form::require_ace(prototype_form::sections(), $language, false, $readonly, $useace);

// And the script that rebuilds the form when the author changes the parent, so
// that what each field inherits is the new parent's before anything is saved.
if (!$readonly) {
    prototype_form::require_reload_on_change();
}

echo $OUTPUT->header();

if ($diff && $prototype) {
    $history = $repo->history($prototype->id);
    if (!isset($history[$diff])) {
        throw new moodle_exception('nosuchversion', 'local_coderunner_manager', '', $diff);
    }
    echo version_diff::render($prototype, $history[$diff], $history[$diff - 1] ?? null);
    echo $OUTPUT->footer();
    exit;
}

if ($source) {
    // What a duplicate is, said once and where the author is deciding, rather
    // than as a help icon beside every row of the library: the consequence --
    // that the copy stops following the original from this moment -- is the
    // part worth reading, and it is only worth reading here.
    echo $OUTPUT->notification(
        get_string('copyintro', 'local_coderunner_manager', $source->name),
        'notifymessage'
    );
}
if ($fromversion && !$readonly && $editing) {
    echo $OUTPUT->notification(
        get_string('editingversion', 'local_coderunner_manager', $fromversion),
        'notifymessage'
    );
}
if ($readonly) {
    echo $OUTPUT->notification(
        get_string(
            // A site prototype that is not a built-in is read-only to a
            // non-administrator too, and "this is a built-in" would be wrong
            // about it.
            $isstock ? 'stockreadonly' : ($isbuiltin ? 'builtinreadonly' : 'siteprototypesareadminonly'),
            'local_coderunner_manager',
            $prototype->name
        ),
        'notifymessage'
    );
}
if ($prototype && $prototype->has_draft()) {
    // What publishing would affect, shown with the button rather than after
    // it: on a widely used prototype the number is the decision.
    $affected = array_sum(array_column($repo->dependants_by_course($prototype->id), 'questions'));

    echo $OUTPUT->notification(
        get_string('draftwaiting', 'local_coderunner_manager', $affected),
        'notifywarning'
    );

    // The two actions sit below the notification rather than inside it. Boost
    // colours a link within an `.alert` to the alert's own dark text, which
    // beat btn-primary's white and left black lettering on a dark blue button.
    // Outside the alert nothing competes, and single_button() is what the rest
    // of Moodle uses for an action of this kind: it renders a real button
    // through core's own template, so the styling follows the theme instead of
    // being spelt out here, and it posts with a sesskey -- which suits an
    // action that changes stored data better than the GET link it replaces.
    // require_sesskey() above already demanded one.
    echo html_writer::div(
        $OUTPUT->render(new \core\output\single_button(
            new moodle_url($url, ['publish' => 1]),
            get_string('publishdraft', 'local_coderunner_manager'),
            'post',
            \core\output\single_button::BUTTON_PRIMARY
        )) .
        $OUTPUT->render(new \core\output\single_button(
            new moodle_url($url, ['discard' => 1]),
            get_string('discarddraft', 'local_coderunner_manager'),
            'post'
        )),
        'd-flex flex-wrap gap-2 mb-3'
    );
}

if ($prototype) {
    echo html_writer::tag('p', html_writer::link(
        new moodle_url('/local/coderunner_manager/usage.php', ['id' => $prototype->id]),
        get_string('usagereport', 'local_coderunner_manager'),
        ['class' => 'btn btn-secondary btn-sm']
    ));
}

$form->display();

if ($prototype) {
    echo history_table::render($prototype, $repo->history($prototype->id), !$readonly, (bool) $allversions);
}

echo $OUTPUT->footer();
