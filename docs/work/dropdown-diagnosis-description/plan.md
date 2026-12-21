# Plan: diagnosis description for lines added by the OmniSyn demo dropdown

Branch: fix/dropdown-diagnosis-description. Module root below: `M` = `interface/modules/custom_modules/oe-module-omnisyn`.

## 1. Goal and non-goals

**Goal.** When the "demo scenario" dropdown adds an ICD10 (any diagnosis-type) line to the fee sheet, the line shows its code description on screen, as a line added by manual code search does. The existing behaviour stays: CPT4/HCPCS descriptions, the PR #27 re-select flow (previous unsaved rows removed, saved rows ticked for delete, exact `newcodes`), the one-reload fill via the pending-demo flag.

**Non-goals.** No change to core fee sheet files (`interface/forms/fee_sheet/**`, `library/FeeSheet.class.php`). No change to how the clerk saves, to billing rows, to the OmniSyn API calls or to the check payload. No new description data (use what core already stores). No change to CPT4/HCPCS handling.

## 2. Findings (why it is blank)

- The dropdown (`M/public/js/omnisyn-fee-sheet.js`, `startScenario`) sets hidden `newcodes` to `TYPE|code|` items joined by `~` and submits the core form.
- Core `interface/forms/fee_sheet/new.php` (~line 1595-1698) turns each item into `$fs->addServiceLineItem([...])`. `FeeSheet::addServiceLineItem` (`library/FeeSheet.class.php` ~430-493) takes `code_text` only from a row of the `codes` table. Diagnoses live in `icd10_dx_order_code` (the module seeds them there, `M/src/Provision/Catalogue/QueryUtilsCatalogueExtras.php`), so the lookup finds nothing and the row is rendered with an empty description cell (`echoServiceLines`, new.php ~168). The description is display only: no `bill[n][code_text]` input exists for the line.
- On Save, `FeeSheet::save` (~line 1146) calls `lookup_code_descriptions(type:code:modifier)` for a new item and stores the result in `billing`. So the saved row is probably already correct. The live check must confirm this rather than assume it.

## 3. Design

**Chosen: module-side, two small parts, display only.**

1. Server (module `src/Demo`, `src/Web`): add the description to each diagnosis entry of the scenario fill data that the toolbar already renders as `data-fill` JSON (`DemoScenario::fillData()`, consumed via `DemoScenarioSelector` / `ResultPresenter` / `ServiceFactory`). The lookup is a small read-only store behind an interface (constructor-injected, `QueryUtils`, nowdoc SQL, strict types) that reads the description of a code from the same core table core's own search uses, keyed by the code as the module sends it. It uses the same description field core's `lookup_code_descriptions` returns for that code type (engineer to read that function and match it, so the on-screen and saved text agree). Missing code or missing table gives an empty description and the line behaves as today. The description is added only for codes whose type is a diagnosis type and never contains patient data.
2. Browser (`M/public/js/omnisyn-fee-sheet.js`): after the post-reload page is ready (the path that already calls `applyFill`, and also the "no missing lines" path), for each fill code that has a non-empty description, find the billing row whose `bill[n][code_type]` and `bill[n][code]` match, and if its description cell (third `td` of the row's first table row) is empty, set its text with `textContent`. Never overwrite a non-empty cell, never touch rows of other codes, never create inputs, never change `newcodes`, ticks or the deletion logic. Skip silently when the row or cell is not found.

Why: it respects the one-way dependency rule (core untouched, no core change gated on the module), reuses the data path the module already owns, and keeps the PR #27 logic byte-for-byte (the new step runs after `markOtherLines`/reload and only writes a text node).

**Rejected alternatives.**
- Unconditional core fix (look the description up for diagnosis types in `addServiceLineItem`): the most correct place and it would fix manual paths too, but it is a core change to compliance-adjacent billing code for a demo-only gap; reconsider if the user wants it (see open questions).
- Pure JS with a bundled description table: duplicates the catalogue and goes stale for site-local codes.
- JS calling a new module AJAX endpoint per code after reload: extra request, auth surface and failure modes for the same data the page already carries.
- Passing the description in `newcodes`: core ignores the third field for diagnoses.

## 4. Acceptance criteria

Numbers come from the seeded ICD10 list and `data/demo_scenarios.json`, not from this plan.

1. For every scenario in `M/data/demo_scenarios.json` that has an ICD10 code present in `icd10_dx_order_code`, the `data-fill` JSON of its dropdown option has, for that code, a non-empty description equal to the stored description for that code. Codes of non-diagnosis types carry none or an empty one.
2. For an ICD10 code that is not in the table, the `data-fill` entry has an empty description and rendering the option does not fail.
3. Jest (host Node): given a fee-sheet DOM with an unsaved ICD10 row whose description cell is empty and a fill with a description for that code, after the scenario is applied the cell text equals the description; a cell that already holds text is unchanged; a row of another code is unchanged.
4. Jest: description text is inserted as text, not HTML (a description containing `<b>x</b>` renders literally, no element is created).
5. Jest: existing re-select scenarios still pass unchanged (exact `newcodes` strings, unsaved rows removed, saved rows ticked, billed rows untouched).
6. Live stack: choose the scenario that adds ICD10 `K80.20` (walkthrough step S33). After the reload the ICD10 row shows the seeded description for K80.20, and the CPT4/HCPCS rows still show theirs.
7. Live stack: press Save, reopen the encounter. The ICD10 line is stored with its description (query `billing.code_text` for the encounter, or read the row on screen) and no line is duplicated or lost.
8. Live stack: choose a second scenario afterwards. The first scenario's unsaved rows are gone, the second scenario's ICD10 rows show descriptions, saved rows are ticked for delete (PR #27 behaviour).
9. Live stack: a scenario with no ICD10 line behaves exactly as before.
10. Gates: eslint on changed JS exits 0; jest for `tests/js/omnisyn-*` exits 0; phpcs, phpstan (full codebase, no new baseline entries), rector dry-run and the OmniSyn isolated PHPUnit tests exit 0 (via the throwaway image in AGENTS.md); `npm run check:lane` passes for each role.
11. `git diff` shows no change under `interface/forms/`, `library/`, `src/` (core) or `sql/`.

## 5. File ownership

**Engineer (product source):**
- `M/public/js/omnisyn-fee-sheet.js`
- `M/src/Demo/DemoScenario.php`, `M/src/Demo/DemoScenarioSelector.php`, new `M/src/Demo/*` description store interface and `QueryUtils` implementation, `M/src/ServiceFactory.php` (wiring), `M/src/Web/ResultPresenter.php` / `CheckController.php` only if the fill data is built there
- `M/templates/omnisyn/toolbar.html.twig` only if the `data-fill` rendering needs it
- Module README note if it documents the limitation (`M/README.md`)

**Tester (tests only, never product source):**
- New and edited `tests/js/omnisyn-fee-sheet-*.test.js` (new file suggested: `omnisyn-fee-sheet-demo-description.test.js`)
- `tests/Tests/Isolated/Modules/OmniSyn/**` (new isolated tests for the fill data and the store using a fake; the DB-backed store only if the module already has such a test pattern)
- `tests/Tests/Isolated/Modules/OmniSyn/acceptance/walkthrough/checks.mjs` and `Acceptance/DemoScenarioSourceGuardTest.php`
- A live-check list under `docs/work/dropdown-diagnosis-description/` is allowed for the tester only as a checklist, not product docs.

**Docs (separate, orchestrator decides the owner; not product source, not tests):**
- `docs/omnisyn/walkthrough/README.md` (the limitation text at the "Diagnosis lines" paragraph and the line-descriptions summary, plus the S33 table row)
- `docs/omnisyn/walkthrough/capture/capture.mjs` (`judgeFeeLines`, `descriptionBlank` handling ~lines 931 and 1322-1330), `render-readme.mjs` (~180, 505-506, 519), `observed.json` (regenerated by the live capture, not hand-edited)

**Off limits to all:** core fee sheet, `sql/**`, `.github/**`, evaluator configs, `AGENTS.md`/`CLAUDE.md`.

## 6. Existing tests and docs that will need changes

- `tests/Tests/Isolated/Modules/OmniSyn/**` tests asserting the exact shape of `DemoScenario::fillData()` or the rendered `data-fill` (grep `fillData`, `data-fill`).
- `tests/js/omnisyn-fee-sheet-demo*.test.js` fixtures that build a `fill` object: they stay valid if the new field is optional in JS; extend, do not edit existing assertions.
- `checks.mjs` c6 (~line 882): currently accepts a blank ICD10 description when `descriptionBlank === true` and `filledBy === 'dropdown'`; and ~1713 requires `filledBy dropdown` for any blank line. After the fix the check must require a non-empty ICD10 description for dropdown-filled records. Tester-owned.
- Docs listed in section 5.

## 7. Gates and procedure

- JS (host Node): `npm ci --ignore-scripts && npx eslint <changed js> && npx jest tests/js/omnisyn`.
- PHP (throwaway image in AGENTS.md, `docker run --rm`): `vendor/bin/phpcs <files>`, `vendor/bin/phpunit -c phpunit-isolated.xml --filter OmniSyn`, full-codebase `phpstan analyse` (background), `rector process --dry-run`. Run `composer install` once first.
- Live check against throwaway stacks, following `docs/omnisyn/walkthrough/README.md` ("Fresh start with a local OmniSyn stack"): new project names for both stacks (for example `omnisyn-diagdesc` and `omnisyn-local-diagdesc`), own ports, empty volumes, env file outside the repo with mode 600, socat bridge, never print the key. Confirm the bind mount points at this worktree and grep the container copy of the changed JS. Drive with playwright-core as `demo_clerk`. Verify criteria 6 to 9, and take the `billing.code_text` value from the DB in the OpenEMR stack for criterion 7. Then run the capture, copy results to `tmp/`, `git checkout -- docs/omnisyn` unless the docs update is intended. Tear down in the order: bridge sidecar, OpenEMR stack (`down --volumes`), OmniSyn stack, env file; verify with `docker ps -a`, `docker volume ls`, `docker network ls`. State what was not exercised.

## 8. Invariants at risk

- Core must not name module classes / one-way dependency: no core file is touched (criterion 11).
- Strict types, constructor injection, `QueryUtils`, nowdoc SQL, no `$_GET`: apply to the new store; guarded by phpcs/phpstan and the critic.
- No new PHPStan baseline entries: full-codebase phpstan run.
- Never expose `$e->getMessage()`; a catch must rethrow `\Throwable`: the store should let DB exceptions propagate or catch only `Doctrine\DBAL\Exception` and fall back to an empty description with a PSR-3 log.
- Clinical data: display only, nothing written; Save path untouched. Guarded by criterion 7.
- XSS: description from the database inserted via `textContent` only (criterion 4), and JSON-encoded by the existing `data-fill` rendering (Twig attribute escaping).
- PR #27 re-select behaviour: guarded by criteria 5 and 8.

## 9. Risks and open questions

1. Core vs module: the user said to prefer the module, which this plan does. A core fix is cleaner long term but touches core; confirm that module-side is acceptable.
2. The `lookup_code_descriptions` description field for ICD10 (short vs long) must be matched by the engineer so the screen and the saved text agree; if they cannot be matched from the module, which one does the user want shown?
3. The description cell is located by table position (third cell). A core template change could move it; the JS skips silently when it is not found, but the fix would then stop working without a visible error. Tests pin the current layout.
4. If criterion 7 shows the saved row also has a blank description, the problem is larger than display and needs a core or `billing` update path. Stop and ask the user before expanding scope.
5. Who owns the docs and capture scripts under `docs/omnisyn/walkthrough/` for `check:lane` (the engineer lane forbids tests, evaluator configs and some paths; confirm docs are allowed or assign them to the orchestrator).
6. Regenerating `observed.json` and the PDF requires a full capture run on fresh stacks; some scenarios draw OmniSyn usage that cannot repeat. Decide whether this PR re-captures or only changes the text and the check.
