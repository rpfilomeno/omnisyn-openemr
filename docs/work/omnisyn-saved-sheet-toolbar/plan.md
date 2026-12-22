# Plan: OmniSyn toolbar on a saved fee sheet (refilled, locked, no demo dropdown), values remembered per encounter

Branch: `feat/omnisyn-saved-sheet-toolbar`. PR title: `feat(omnisyn): remember claim type and care setting and lock the toolbar of a saved fee sheet`. Not breaking (module-internal; new constructor parameters are optional and last; no public core signature changes).
M = `interface/modules/custom_modules/oe-module-omnisyn`.
User decisions (final): (1) persist claim type and care setting per encounter in a new small module table; (2) with no stored value the field stays editable and blank; (3) Gross SGD is locked (`readonly`) on every saved sheet, filled from the sum of the saved fee lines in whole cents; selects `disabled` with the option selected; the demo dropdown is not rendered on a saved sheet.

## 1. Goal and non-goals

**Goal.** Every successful Check records the claim type and care setting used for that patient encounter. When the fee sheet of an encounter that has saved billing lines is opened, the toolbar shows Gross SGD (sum of the saved fees), locked, and the stored claim type and care setting, locked, and does not offer the Demo scenario dropdown. Check, the Save-time check and Print then work from those values (today the fields are blank and Check ends SCHEMA_MISMATCH). A sheet with nothing saved behaves exactly as today.

**Non-goals.** No unlock/edit control. No change to what is sent to OmniSyn or to check results. No storage of gross, extras, oncology lines or the OmniSyn result. No refill of "More OmniSyn fields". No derivation from demo scenarios (rejected by the user). No change to the demo fill/reload flow on a new sheet. No JS arithmetic. No change to core tables, `sql/`, or the core `version.php`.

## 2. Findings (read from code)

1. **Toolbar is server-rendered on `action=init`.** `M/public/js/omnisyn-fee-sheet.js` posts `init` to `M/public/check.php`; `CheckController::initPayload()` calls `ResultPresenter::toolbar($scenarios)`, which renders `M/templates/omnisyn/toolbar.html.twig`; the JS inserts the HTML. The server therefore decides per page load, from the session pid/encounter (`AccessGateInterface`).
2. **"Saved" = the existing saved-line query is non-empty.** `Print/QueryUtilsBillingLineReader::savedLines()`: `billing` rows for pid+encounter, `activity = 1`, joined to `code_types` with `ct_diag = 0`. Diagnosis-only encounters count as new (same notion as the print confirm of PR #35). The DB decides, not the DOM: unsaved rows added by the demo reload have no `billing` row, so the demo flow is unaffected.
3. **Nothing is stored today per encounter.** Tables created by `M/table.sql`: `omnisyn_settings`, `omnisyn_outbox`, `omnisyn_circuit`, `omnisyn_patient_sync`; none holds claim type or care setting; OmniSyn is read by claim ref only. Hence the new table.
4. **There is no reliable Save signal in the module.** The Save is a core POST the module never sees; the only thing the module sees is the Check (toolbar button or the Save-click intercept) which posts the encounter's lines and the three toolbar values to `CheckController::handle()`. So the write happens on Check (user's wording: "filled when Check or Save runs").
5. **JS reads `.value` of the three controls directly** (`buildData()`, `printEstimate()`), with no `disabled` check (only pass-through `[data-omnisyn-key]` / `[data-omnisyn-line]` skip disabled ones). A disabled select still returns its value, so Check, Save-time check and Print keep posting it. No JS change is needed; with no demo select every demo path already guards for null.
6. **How the module owns its schema.** Its tables are not in `sql/database.sql` or `sql/*_upgrade.sql`. `M/table.sql` (guarded with `#IfNotTable` / `#IfMissingColumn`, run by `SQLUpgradeService::upgradeFromSqlFile`) creates them; `M/cleanup.sql` drops them; `Provision/QueryUtilsModuleRegistry::runTableSql()` runs `table.sql` on every provisioning run (`Provisioner::module()` calls it regardless of `tablesInstalled()`), and `bin/provision.php` is what the compose service `omnisyn-provision` runs on every `up` (`M/docker/docker-compose.yml`). `docs/architecture/layers.md` (schema section) says every schema change lands in `sql/<..>_upgrade.sql` and `sql/database.sql`; that rule is about core tables. **Decision: no core `v_database` bump and no `sql/` edit**, because the new table is module-owned exactly like the four existing ones and is never part of a core install or core upgrade; `$v_database` of the root `version.php` governs core schema only. A module version bump is what the Module Manager needs to offer its SQL upgrade (see section 3, upgrade path). The layers.md style rules are followed inside the module's `table.sql`: InnoDB, surrogate `id` PK, table and column comments, numeric columns for keys, no `AFTER`, no trailing `--` comments on a statement line (the parser ends a statement only at a line ending in `;`), indexes on the lookup columns.

## 3. Design

### 3.1 Table `omnisyn_encounter_panel` (in `M/table.sql`, dropped in `M/cleanup.sql`)

Name follows the existing `omnisyn_*` prefix and says what it holds (the panel values of an encounter).

| column | type | why |
|---|---|---|
| `id` | bigint(20) NOT NULL AUTO_INCREMENT, PK | surrogate key (layers.md) |
| `pid` | bigint(20) NOT NULL | patient; needed for the demo purge, same as `omnisyn_patient_sync.pid` |
| `encounter` | bigint(20) NOT NULL | encounter number as in `form_encounter.encounter` |
| `claim_type` | varchar(32) DEFAULT NULL | last checked claim type, one of `ResultPresenter::CLAIM_TYPES`, or NULL |
| `care_setting` | varchar(32) DEFAULT NULL | last checked care setting, one of `ResultPresenter::CARE_SETTINGS`, or NULL |
| `updated_by` | varchar(64) NOT NULL | acting user id string (`ActingUser::userId`), same width and meaning as `omnisyn_outbox.actor_user_id`; who last checked |
| `updated_at` | datetime NOT NULL | when |

`UNIQUE KEY pid_encounter (pid, encounter)`: one row per encounter and the target of the upsert. Table `COMMENT` and a `COMMENT` on every column. No text/blob column, no patient name, no free text, no result, no amount. No foreign key (the module's tables carry none; `pid`/`encounter` are documented in the comments; `Documentation/EHI_Export/.../openemr.meta.xml` has no `omnisyn` entries, so none is added). Wrapped in `#IfNotTable omnisyn_encounter_panel` ... `#EndIf`, keywords uppercase and column types lowercase as in the existing file.

### 3.2 Write: upsert on every successful Check

- New interface `EncounterPanelRepositoryInterface` (`M/src/Panel/` or beside the outbox) with `find(int $pid, int $encounter): ?StoredPanel` and `remember(int $pid, int $encounter, ?string $claimType, ?string $careSetting, string $userId, \DateTimeImmutable $at): void`, and a `QueryUtils` implementation (`INSERT ... ON DUPLICATE KEY UPDATE`, SQL in `<<<'SQL'` nowdocs, bound parameters). The clock is the injected `ClockInterface`; the user id is `ActingUser::userId`; pid and encounter come only from the session gate, never from the request.
- `CheckController::handle()` calls `remember()` when the outcome is `Checked` (an OmniSyn answer of any status, including BLOCKED and ADVISORY), after the outcome is known and before the panel is rendered. Not on Skipped, not on a local state (setup, residency, unavailable, denied), not on init.
- What is written: the claim type and care setting exactly as posted, parsed first against the known lists (an unknown or empty value becomes NULL). If both are NULL, an existing row for the encounter is deleted (so a row always means "the last Check used these values"); otherwise the row is upserted.
- Failure policy: the check result must not be lost because the memory could not be written (also covers a deployed stack whose `table.sql` has not run yet). The repository call is wrapped by the controller in a catch of the specific exception type `QueryUtils` throws for a failed statement (engineer confirms the type; never `\Throwable`/`\Exception`), logged with a PSR-3 context array (pid, encounter, exception), no `getMessage()` to the user, the response unchanged. `\Error` and logic errors propagate.
- **Audit.** No new audit event. The values are two label strings with no PHI; the write is not inside a transaction and does not "claim" a clinical write (AGENTS.md audit rule applies to events that report a committed write inside a transaction); the Check itself is already the recorded user action. The row holds a pid, so it is patient-linked data for the purge and uninstall rules below.
- **Stale value risk (state it in the PR).** The stored values are the LAST CHECKED values, not the saved ones. If the clerk changes the claim type after the last Check and saves without a Check that completes (check skipped, OmniSyn down, fail-open), the sheet reopens locked on the older value. A normal Save runs a Check first and so rewrites the row; a skipped Check does not. Also a stale row survives deletion of all lines until the next Check; a new sheet ignores it (it renders unchanged), and the next Check on that sheet overwrites it.

### 3.3 Read and render

- `find()` returns a `StoredPanel` value object parsed on read: `claimType` is kept only if it is in `ResultPresenter::CLAIM_TYPES`, `careSetting` only if in `ResultPresenter::CARE_SETTINGS`, otherwise NULL (a stale or tampered row cannot inject an option; the template also only renders options from the known lists).
- New small class (suggested `SavedSheetPanel`, final readonly) builds, for pid+encounter, either null (new sheet: no non-diagnosis saved line) or `{gross, claimType, careSetting}`: gross = whole-cent sum of `BillItem::fee` using the same cent parsing as `Print/FeeTotalMatcher` (plain decimal, at most two decimals; whole number shown without decimals, else two decimals; `0.10 + 0.20` gives `0.30`); gross is NULL (field left editable and empty) when any fee is missing or malformed; claim type and care setting come from `find()` and are NULL when no row or an invalid value. Depends on injected `BillingLineReader` and `EncounterPanelRepositoryInterface`; no SQL of its own.
- `CheckController::initPayload()` passes it to `ResultPresenter::toolbar()` as a new optional last parameter (existing calls and tests keep working; new-sheet HTML is byte-identical to today).
- `toolbar.html.twig`, saved mode: gross input `readonly` with the value; claim type / care setting select rendered with the stored option `selected` and `disabled` when stored, otherwise as today (enabled, blank); toolbar root `data-saved="1"`; the whole `omnisyn-demo` block (and so the dropdown and its `data-fill` JSON) not rendered, server-side, even when scenarios exist. Strings via `xlt/xla`, values via `attr/text`.
- **Read-only mechanism, justified.** `readonly` for the text input (submitted, focusable). Selects cannot be `readonly`; `disabled` is used because the JS reads `.value` directly (finding 5). Rejected: `pointer-events: none` + `aria-disabled` (keyboard can still change it), hidden twin inputs (duplicate state).
- **Correcting a wrong value.** No unlock. The clerk deletes the saved lines (tick Delete, Save) and reopens: with nothing saved the sheet is new again, editable, and on a demo patient the dropdown is back; the next Check overwrites the stored row. Say this in the PR body. A sheet saved with no stored row (before this feature, or never checked) shows gross locked and the two selects editable and blank; the first Check stores them, after which the next open locks them.
- **Dropdown removal cost:** on a saved demo sheet the clerk can no longer restart from the dropdown; restart = delete lines, Save, reopen.
- **JS:** no behaviour change expected. Touch `M/public/js/omnisyn-fee-sheet.js` only if a test or the browser run shows a real need.

### 3.4 Reset demo, uninstall, upgrade path

- **Reset demo.** `QueryUtilsDemoPatientPurger` deletes module rows through `DemoModuleRowStore` (outbox by encounter ref, patient sync by pid), called from `DemoResetService::work()`. Add a method to `DemoModuleRowStore` / `QueryUtilsDemoModuleRowStore` that deletes `omnisyn_encounter_panel` by the demo pids (same shape as `removePatientSync`), call it in the same transaction, and add the table name to `DemoPatientPurger::COVERED_TABLES` and to the README list that `DemoResetStaticTest` compares with it. Do not change the `DemoResetResult` constructor (a count may be left unreported). Rows of non-demo patients are untouched.
- **Uninstall.** `M/cleanup.sql` gets `DROP TABLE IF EXISTS \`omnisyn_encounter_panel\`;`.
- **Upgrade path of an installed module (the live Dokploy stack uses the module compose provisioning).** `omnisyn-provision` runs `bin/provision.php` on every `up`; it runs `table.sql` every time through `SQLUpgradeService`, and the `#IfNotTable` guard creates the table on the first run after the new code is deployed. So a redeploy creates it with no manual step; until then the write and read fail softly (3.2) and the toolbar behaves as a sheet with no stored value. For an install without compose provisioning, the Module Manager's SQL upgrade runs `table.sql`: bump the module's own version in `M/version.php` so the manager offers it (the engineer greps `ModuleManager` for which of `$v_patch` / `$v_database` it compares and changes that one; `QueryUtilsModuleRegistry::sqlVersion()` stores major.minor.patch). The root `version.php` and `sql/` are not touched.

**Rejected alternatives (one line each).** Derive from the matching demo scenario (the user chose persistence); store in sessionStorage/browser (lost across users and sessions); store in OmniSyn or call it on open (no lookup by encounter, no claim ref kept); add columns to core `form_encounter` or `billing` (core schema change, upgrade/`database.sql`, outside the module boundary); persist in `omnisyn_settings` as key/value (no per-encounter key discipline, no purge by pid, mixes config with data); also store gross (derivable from the lines, a second source of truth that drifts).

## 4. Acceptance criteria

All logic tests use an in-memory fake `EncounterPanelRepositoryInterface` and a fake `BillingLineReader` (same style as `InMemoryOutboxRepository` and `ControllerRig`); fee text comes from the fake lines, valid values from `ResultPresenter::CLAIM_TYPES` / `CARE_SETTINGS`.

Toolbar render (PHPUnit isolated):
1. New sheet (no non-diagnosis saved line): HTML of `toolbar($scenarios)` unchanged: `#omnisyn-claim-type`, `#omnisyn-care-setting`, `#omnisyn-gross` have no `disabled`/`readonly`, gross value empty, no `data-saved`, `#omnisyn-demo-scenario` present when scenarios are supplied. With a stored row present for that encounter the result is the same (the row is ignored on a new sheet).
2. Saved sheet, fees "100.10" and "200.20", stored row (claim X, care Y): `#omnisyn-gross` value `300.30` and `readonly`; claim type option X `selected` and the select `disabled`; care setting Y selected and `disabled`; `data-saved="1"` on `#omnisyn-toolbar`; no element `#omnisyn-demo-scenario`, no class `omnisyn-demo`, and the scenario `data-fill` JSON absent, although the scenario list is non-empty.
3. Gross formatting: "1000.00" + "1200.00" gives `2200`; "0.10" + "0.20" gives `0.30`; a single "0.00" fee gives `0`.
4. A null, empty or malformed fee (e.g. "12.345", "abc") among the saved lines: gross input empty and not `readonly`; dropdown still absent.
5. Saved sheet with no stored row: gross filled and `readonly`; both selects enabled with no option selected; dropdown absent.
6. Stored row with only claim type (care setting NULL): claim type locked, care setting editable and blank.
7. Invalid stored values (`claim_type = 'NOPE'`, `care_setting = '"><script>'`): the select is enabled, nothing selected, no unknown option and no raw markup in the HTML.
8. Saved diagnosis lines only: treated as new (criterion 1).

Write on Check (PHPUnit isolated, `CheckController` with fakes):
9. A Check whose outcome is `Checked` (statuses CLEARED, ADVISORY and BLOCKED each) with posted `omnisyn_claim_type=X`, `omnisyn_care_setting=Y` leaves exactly one stored row for the session's pid+encounter with X, Y, the acting user id and the injected clock's time; a second Check with other valid values updates that same row (still one row).
10. No write on: a Skipped outcome, any local state (setup, residency, unavailable), a denied request, and `action=init`.
11. Posted unknown or empty values are stored as NULL; both empty deletes an existing row; one empty and one valid stores NULL and the valid one.
12. pid and encounter are the session's, never taken from posted fields (a posted `pid`/`encounter` is ignored).
13. When the repository throws the DB exception type, the Check response is identical to the no-failure response and one log record with context is written; a `\TypeError` from the repository is not swallowed.
14. `init` for a saved sheet returns `state` `init`, unchanged `encounter_key`, and the HTML of criterion 2; for a denied user the denial is returned and neither reader is called.

SQL and housekeeping:
15. `table.sql` has `#IfNotTable omnisyn_encounter_panel`, `CREATE TABLE \`omnisyn_encounter_panel\``, a unique key on `(pid, encounter)`, `ENGINE = InnoDB`, a table comment and a comment on every column, no free-text/blob column, no `AFTER`; running it twice (the existing idempotency tests: `Tests/Services/Modules/OmniSyn/TableSqlTest.php`, DB-backed, and the static checks in `ModuleStaticChecksTest`) leaves one table and no error; `cleanup.sql` drops it. The module SQL lint style tests stay green.
16. Reset demo: after a reset the rows of the demo pids are gone and a planted row of a non-demo pid remains (DB-backed `DemoResetPatientsDbTest` style); `DemoPatientPurger::COVERED_TABLES` contains `omnisyn_encounter_panel` and the README list matches (`DemoResetStaticTest`).
17. Static: new PHP files have `declare(strict_types=1)`; no core file names a module class; SQL only inside `<<<'SQL'` nowdocs through `QueryUtils`; no `$_GET/$_POST`; no `catch (\Throwable|\Exception)` without rethrow.

Jest (jsdom, tests/js/omnisyn-*.test.js):
18. With a locked toolbar (selects `disabled` with a value, gross `readonly`, no demo select) the Save click and the toolbar Check button post `omnisyn_claim_type`, `omnisyn_care_setting`, `omnisyn_gross_sgd` equal to the locked values; the print request posts `claim_type` equal to the locked select value.
19. With no demo select in the DOM, a pending demo flag at load does not throw, fills nothing, leaves the locked values unchanged and is consumed.
20. All existing Jest and PHP OmniSyn tests stay green unmodified (tests that pin lists, e.g. the four-table lists, remain valid).

## 5. Manual browser scenarios (orchestrator; fresh throwaway OmniSyn and OpenEMR stacks, new project names and volumes, bridge sidecar, `demo_clerk`; tear down and delete the env file afterwards, state what was not run)

M1. New sheet of a demo patient: toolbar editable, dropdown present (unchanged). Pick a scenario, Check: result shown. Query `omnisyn_encounter_panel` in the stack's DB: one row with the scenario's claim type and care setting.
M2. Save, reopen the encounter: gross shows the sum of the saved fees, claim type and care setting show the stored values, all three cannot be edited (click and keyboard), no Demo scenario dropdown. Check again: a result, not SCHEMA_MISMATCH. Save: check runs, then saves. Print estimate works and shows the claim type.
M3. A sheet saved with no stored row (create lines, Save without Check, or delete the row in the DB): reopen gives gross locked and the two selects editable and blank. Fill them, Check: row stored; reopen: locked.
M4. Tick Delete on all saved lines, Save, reopen: toolbar editable and blank, dropdown back (demo patient).
M5. Stop the OmniSyn API (or point it wrong), press Save: check skipped, row unchanged, Save still goes through.
M6. Reset demo (admin Reset demo page): rows of the demo patients are gone (`SELECT COUNT(*)` is 0), demo patients exist again, a hand-inserted row for a non-demo pid remains.
M7. Upgrade path: start the OpenEMR stack with the previous image/module, then redeploy the branch code and re-run `omnisyn-provision`: the table appears, a Check writes a row. Also run the provision twice: no error.
Keep captures under `tmp/`; revert `docs/omnisyn` after a capture run.

## 6. File ownership

- **Engineer** may edit: `M/src/**` (new `Panel`/repository/value-object/`SavedSheetPanel` classes, `CheckController`, `ResultPresenter`, `ServiceFactory`, `Provision/DemoModuleRowStore` + `QueryUtilsDemoModuleRowStore`, `Provision/DemoResetService`, `Provision/DemoPatientPurger`), `M/templates/omnisyn/toolbar.html.twig`, `M/table.sql`, `M/cleanup.sql`, `M/version.php`, `M/public/css/omnisyn.css`, `M/public/js/omnisyn-fee-sheet.js` (only if needed), `M/README.md` and `M/docs/*.md` (behaviour note, the covered-tables list), plus its own unit tests as new files under `tests/Tests/Isolated/Modules/OmniSyn/`.
- **Tester** may edit: `tests/**` only (new files; acceptance under `tests/Tests/Isolated/Modules/OmniSyn/acceptance/` and `Acceptance/`, `tests/js/`, `tests/Tests/Services/Modules/OmniSyn/`, in-memory fakes under `tests/.../Support/`); never product source. The tester also updates tests that pin lists the engineer must extend (e.g. the covered-tables assertions) because the engineer may not edit existing tests. The engineer must not read the tester's acceptance files.
- **Off limits to both:** `sql/**`, root `version.php`, `phpunit*.xml`, `phpstan.neon.dist`, `.phpstan/**` (no baseline entries), `rector*.php`, `eslint.config.mjs`, `jest.config.js`, `.pre-commit-config.yaml`, `.github/**`, `.sqruff`, `.license-headers.yaml`, `AGENTS.md`, `CLAUDE.md`, `.claude/**`, `sites/**`, `public/assets/**`, `swagger/**`. The planner writes only this file.

## 7. Invariants at risk

- **Schema rule (`sql_upgrade.php`, no Doctrine migrations, no `AFTER`, `v_database`).** Core schema untouched; the module-owned table follows the module's existing `table.sql` mechanism (explained in finding 6); guarded by criterion 15 and the no-`AFTER` static test. The user may overrule the "no core bump" reading; the plan states it openly.
- **Audit events in transactions.** The write is outside any transaction and no audit event is emitted; reasoning in 3.2. The reset-demo delete runs inside the existing reset transaction and writes no audit row of its own.
- **Catch rule / no `getMessage()` to the user.** Only the specific DB exception type is caught, with a log and an unchanged response (criterion 13, 17).
- **Strict types, PHPStan level 10, no baseline entries, constructor injection, `QueryUtils` + `<<<'SQL'`:** new classes fully typed, parse-don't-validate on read, clock injected; full-codebase PHPStan gate.
- **Core must not name module classes:** all inside M; criterion 17.
- **Privacy:** the table has a pid but only two enum labels and an acting user id, no PHI beyond the patient link; purged by Reset demo; dropped on uninstall. Fees reach the browser only in the authorised init response, never OmniSyn, logs, outbox or audit text.
- **Compliance output (C-CDA/FHIR/QRDA/Direct):** not touched.

## 8. Gates (throwaway Docker per AGENTS.md; no `openemr-cmd`, no host PHP; `vendor/` and `node_modules/` installed)

Pinned-image `docker run --rm` with the worktree mounted: `vendor/bin/phpcs <changed files>`; `vendor/bin/phpunit -c phpunit-isolated.xml --filter OmniSyn`; full-codebase `php -d memory_limit=-1 vendor/bin/phpstan analyse --no-progress --error-format=raw`; `vendor/bin/rector process --dry-run --no-progress-bar`; `php -l` on changed files; codespell; license-header check on new PHP files; SQL lint for `table.sql` / `cleanup.sql` as the repo's SQL lint hooks cover them. JS (new Jest tests exist, and the JS file may change): `npm ci --ignore-scripts && npx eslint M/public/js/omnisyn-fee-sheet.js tests/js/omnisyn-*.test.js && npx jest tests/js`. Twig: the compilation tests in the isolated suite; regenerate render fixtures only if a fixture covers `toolbar.html.twig` (engineer greps `tests/Tests/Isolated/Common/Twig/fixtures/render/`). DB-backed OmniSyn tests (`TableSqlTest`, `DemoResetPatientsDbTest`, the new repository test) run against a throwaway OpenEMR stack with a fresh database, or are reported as not run. Lane check per role: `npm run check:lane -- --role <role> --base <sha>`. Tests that call `git` fail in the container: compare with clean `master`.

## 9. Risks and open questions

- **Stored = last checked, not saved** (3.2): can differ from a later hand edit or after a skipped Check; stale row after all lines are deleted until the next Check. Accepted by the user's design choice; state it in the PR.
- **Gross stale on an edited saved sheet:** gross is the saved sum; if the clerk edits a fee and presses Save, the Save-time check posts the old gross until reload. Live recalculation needs JS arithmetic (rejected).
- **Extras and oncology lines are not stored:** reopening a sheet leaves them blank, so a later Check can differ from the first (e.g. a "screening" flag). Not asked for.
- **Dropped scope vs. the coordinator's phrase:** "saved sheet" for the dropdown and gross lock = saved lines exist (user answer 3); a stored row only decides whether the two selects are locked (user answer 2).
- **Deployed stack:** the table appears on the next `omnisyn-provision` run; until then the feature degrades to "no stored value" with a log line (3.2, 3.4). A site that never reruns provisioning or the Module Manager SQL upgrade gets no memory but no breakage.
- **Concurrency:** two clerks checking the same encounter: last write wins (upsert on the unique key); acceptable.
- **Core fee sheet quirks:** `billing.fee` is price x units; billed lines count as saved.

### Questions for the user
None new. (Recommendation recorded for the engineer: if the user later wants the "last checked" caveat removed, a reliable Save signal would need a core event hook, which is outside this change.)
