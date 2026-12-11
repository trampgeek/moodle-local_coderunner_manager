# CLAUDE.md

Guidance for Claude Code (claude.ai/code) working in the CodeRunner prototype manager.

## What this plugin is

CodeRunner question types used to *be* questions: a "prototype question" in a bank, found by
name. In CodeRunner 6 they are rows in this plugin instead. A question names one in its
`prototypeid` column and records only its own differences from it; this plugin owns the storage,
the inheritance chain, the version history, the authoring UI, and the backup, restore, import and
export of all of it.

`qtype_coderunner` declares this plugin as a dependency, and the design it implements is specified
in that plugin's `docs/v6/` — `coderunner6-design.md` is the specification,
`coderunner6-implementation-notes.md` holds the technical notes, and
`coderunner6-code-checks-and-milestones.md` is the running record of what is built and the
numbered decisions. **Read the design doc and the decisions before planning work here.** Comments
in this plugin cite decisions by number and assume that file is to hand.

**The dependency runs both ways in practice, which is worth knowing before you move code.**
`version.php` declares a dependency on `qtype_coderunner`, and ten classes here call *into* it —
`override_set`, `field_registry`, `chain_transport`, `question_cache`, `prototype_chain` all live
there. That is deliberate: the override document, the field registry and the Moodle XML transport
are the question type's own formats, and duplicating them here would be a second source of truth.
Don't "fix" the direction by copying one of those classes across.

## Architecture

### The storage layer

- `classes/prototype_repository.php` — **the only writer.** Every invariant lives here: name
  uniqueness, no cycles in the parent links, a new version per save, identifier uniqueness, and
  chain resolution. It is large and its docblocks carry the reasoning; read the one above a method
  before changing it.
- `classes/prototype.php`, `classes/prototype_version.php` — the two models. A prototype row holds
  identity and scope; a version holds the content, including its parent, because re-parenting is a
  content change.
- **A version is a complete record, not a diff.** Nothing replays history, and the numbering is
  rebuilt as found on restore.

### Scope and capability

- `classes/prototype_candidates.php` — who may see, use, edit and create what. Four questions that
  are easy to confuse: `may_manage()` (the capability in the prototype's own scope), `may_edit()`
  (stricter: a site prototype is an administrator's whatever the capability says), `may_use_course()`
  (may build questions on that course's prototypes) and `may_choose()` (may *change* a question's
  reference — keeping one it already has is always allowed, or a borrowed prototype would make its
  question uneditable).
- `classes/scope_picker.php` — the two-menu widget: a course menu beside the prototype menu, with a
  hidden no-submit button that rebuilds the form when the course changes. Shared by the prototype
  editor, the question form and the reparenting page. **It needs a `MoodleQuickForm`**, which is why
  callers that want another course's prototypes must be forms.

### The pages

`index.php` is the library. `edit.php` the editor, `usage.php` and `questions.php` the two *what
depends on this* reports, `reparent.php` moves questions between types, `import.php` and
`export.php` the prototype file doors, `reinstall.php` restores deleted built-ins, `prunehistory.php`
trims version histories.

### Installation and migration

- `classes/prototype_installer.php` — installs the built-ins from the question type's
  `db/builtin_PROTOTYPES.xml`, and adopts legacy prototype *questions* into this table.
- `classes/question_migrator.php` — converts CodeRunner 5 questions to a `prototypeid` plus an
  overrides document.
- `classes/task/install_prototypes.php` — the adhoc task both of those run in, queued by
  `queue_migration_if_needed()` and used as the fallback when a restore cannot resolve a reference.

### Backup and restore

`backup/moodle2/` attaches prototype data at **two** points, and the distinction is not
own-versus-borrowed: the *course* point carries the course's complete own library including
prototypes no question uses, and the *question* point carries whatever else a question needs,
deduplicated across the file. Restore maps each backed-up prototype id to a local one; a question
follows that mapping, falling back to its recorded identifier only for built-ins, which are never
carried.

## Invariants that are easy to break

- **An identifier names one prototype per site**, enforced by a unique index on `uuid`.
  `restore_prototype()` is the one door that creates a prototype from something another site
  described -- the course restore and both import doors reach it -- so it asks
  `identifier_for_new_copy()` itself and records the displaced identifier in `forkedfromuuid`. A
  copy that cannot keep the identifier becomes a separate question type; each door says so at the
  time, and the library's row says so afterwards, which is the only way a fork is visible at all.
  `forkedfromuuid` is neither exported nor backed up: it names an identifier on this site, and each
  fork records itself as it happens.
- **Write order matters, not just the end state.** `split_builtin()` has to give the edited row a
  new identifier *before* inserting the stock copy that takes the old one. Doing it the other way
  leaves two rows holding one identifier for the rest of the transaction, which the index rejects —
  a fault that was latent for months because the end state was always right.
- **Names are unique across a course and the site together**, and also against names the course's
  own questions already use through a prototype in another course.
- **A restore never adopts a course-scope prototype across courses**, except on the same site,
  where an identifier match is necessarily the row the backup was made from.

## Conventions

- **Frankenstyle** `local_coderunner_manager`; classes under `classes/` are namespaced
  `local_coderunner_manager\`.
- **Strings** in `lang/en/local_coderunner_manager.php`; no user-visible English in PHP. A new
  string renders as `[[name]]` until the caches are purged.
- **Schema** in `db/install.xml`, migrations in `db/upgrade.php`. Ordinary
  `if ($oldversion < N)` savepoints are correct here — unlike `qtype_coderunner`, whose upgrade must
  be unconditional and idempotent because CodeRunner 5 still issues version numbers from the same
  pool. This plugin has one linear history.
- **A schema change that can fail on real data needs a precondition check, not a repair.** The
  unique index refuses to proceed while duplicates exist and names
  `cli/make_uuids_unique.php`; a failed upgrade stops a whole site and says nothing about the
  remedy.
- **PHPDoc on every class and public method**, with `@package`, `@copyright` and `@license`.

## Running the tests

```bash
vendor/bin/phpunit --testsuite="local_coderunner_manager_testsuite"
vendor/bin/phpunit --no-coverage <path to one test file>
```

Bumping `version.php` makes PHPUnit refuse to run until the test environment is upgraded again;
the refusal prints a few lines and exits, which reads like a pass if only the exit code is checked.

**There is no Behat here.** This plugin's browser coverage lives in `qtype_coderunner`'s
`tests/behat/`, because a prototype is only reachable through pages that question type also serves,
and its generator (`qtype_coderunner > prototypes`) builds the fixtures. Add scenarios there.

**The risk in this plugin is unbalanced**, and worth planning around: the logic classes are
straightforward to unit test, while the eleven top-level scripts that drive them are not covered at
all by PHPUnit. Faults in how a page renders — a menu built from the wrong shape, a parameter read
with the wrong function, a form that submits when it should reload — are invisible to the suite.
Before paying for a Behat cycle, drive the page's own rendering from a short `CLI_SCRIPT` harness
against a real database; it is far cheaper and catches most of them.
