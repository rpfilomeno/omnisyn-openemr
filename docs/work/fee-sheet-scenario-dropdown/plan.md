# Plan: fee sheet "demo scenario" dropdown

Branch: `rpfilomeno/feat-fee-sheet-scenario`. Read first: `docs/architecture/interface-and-forms.md` (fee sheet is a legacy form), `docs/omnisyn/walkthrough/README.md`, `docs/omnisyn/walkthrough/capture/scenarios.json`.

## 1. Goal and non-goals

**Goal.** On the fee sheet of a synthetic demo patient (`SYN-Pxx`), a clerk sees a "Demo scenario" dropdown listing the walkthrough scenarios that belong to that patient. Choosing one adds that scenario's code lines to the visit through the fee sheet's own add-code mechanism and pre-fills the OmniSyn toolbar (claim type, care setting, gross, "More OmniSyn fields", oncology line items), so a presenter only has to press **Check with OmniSyn** (or Save) to demo the scenario.

**Non-goals.** No change to core fee sheet files (`interface/forms/fee_sheet/**`, `library/FeeSheet*`, `src/**` outside the module). No new schema, no `sql_upgrade`. Not shown for real patients or on stacks without the demo seed. Does not run the check automatically, does not create the New Encounter or set its date, does not perform OmniSyn back-office steps (walkthrough steps 22, 26, 29, 31, 34 to 39), does not reproduce gap scenario S41, and does not delete or edit existing billing lines. No justify (ICD link) automation.

## 2. Design

**Where.** Everything lives in the OmniSyn module `interface/modules/custom_modules/oe-module-omnisyn/`. AGENTS.md "Module/Core boundaries": module UI belongs in the module and core must not name module classes. The module already injects the toolbar into the fee sheet (`Bootstrap` registers `omnisyn-fee-sheet.js` via `ScriptFilterEvent`; the JS calls `public/check.php` action `init`, which returns `templates/omnisyn/toolbar.html.twig`). The dropdown is a part of that toolbar, so it appears only where the toolbar already does (module on, configured, user has a role). Rejected: a core fee sheet edit (violates the boundary); a standalone page (not "on the fee sheet"); a new endpoint (init payload is enough, no new attack surface).

**Scenario data.** Source of truth is `docs/omnisyn/walkthrough/capture/scenarios.json` (steps with `kind: "fee"`: `id`, `title`, `patient`, `codes[{type,code}]`, `panel{claimType,careSetting,gross}`, `extra{key:value}`, `oncologyLines`, `encounterDate`, `expected.status`). The module cannot read `docs/` at run time in a deployment, so add a module-owned `data/demo_scenarios.json` holding the same fee-step facts (no `expected` screenshots, no back-office steps), plus a parity test (tester) that fails if it drifts from `capture/scenarios.json`. Values (codes, gross, extras) are copied from that file, never invented. Add a small `final readonly` loader/DTO in `src/Demo/` (e.g. `DemoScenarios`, `DemoScenario`) that parses the JSON once into typed objects (parse, don't validate); `extra` keys must exist in `ClerkFieldCatalog` and `claimType`/`careSetting` in the toolbar's allowed lists, else the scenario is dropped and logged via PSR-3.

**Who sees it (server side).** `CheckController::initPayload()` passes the scenario list to `ResultPresenter::toolbar()` only when all hold: (a) demo mode is on, via the existing `DemoResetMode::fromEnv(...)` (the `OMNISYN_SEED_DEMO=1` marker that already gates "Reset demo"); (b) the active patient's `pubpid` is one of `DemoPatients::pubpids()`; (c) the request already passed `RequestGuard::denyCheck` (CSRF, `mayCheck`, role). The scenarios shown are those whose `patient` equals that pubpid. Pubpid is read with `QueryUtils` through a small reader (reuse `PatientFactsReader` if it fits, else a new method behind an interface so it is unit-testable). If the list is empty, no dropdown markup is rendered.

**Rendering.** Add the `<select id="omnisyn-demo-scenario">` to `toolbar.html.twig`, label and placeholder through `xlt`/`xla`, values through `attr`, option text through `text`. Each option carries its fill data as one JSON `data-` attribute built server-side (Twig `json_encode|attr`); no PHP echo. Scenario titles are data strings (English only); this is accepted for a demo aid. Option text shows scenario id and title; a visit-date hint (`encounterDate`) is appended for S36 and S44 ("visit must be dated 2026-11-27", date taken from the data file).

**Filling (client, `public/js/omnisyn-fee-sheet.js`).** On change of the dropdown (not on page load, never automatic):
1. Ask `confirm()` (text from a `data-msg-*` attribute set by Twig with `xla`): adding lines stores billing rows at once. Cancel resets the dropdown.
2. Build the core `newcodes` string, `TYPE|code|` joined by `~`, for each scenario code not already present as a `bill[n][code]` row of the form (so repeating a scenario never duplicates lines), save the scenario id plus an "apply panel" flag in `sessionStorage` keyed by the existing `encounterKey` (same pattern as the not-checked marker; id only, no patient data), then do what core's `codeselect()` does: `top.restoreSession(); form.newcodes.value = ...; form.submit()`. Lines, descriptions and fees therefore come from the core code lists exactly as when a clerk uses "Search for Additional Codes". If no line needs adding, skip the submit and go straight to step 3.
3. After the reload (or immediately in the no-submit case), when init finishes, read the flag, set the claim type, fire its change handler so `syncGroups()` enables the right groups, then set care setting, gross, each `data-omnisyn-key` input and the oncology rows (`addLine()`), then clear the flag. If the rendering provider select is unset and an option text equals `demoProvider` from the data file, select it (best effort; the walkthrough notes Save needs one).
Fields not named by the scenario are cleared so a previous scenario's values do not leak. The placeholder option clears the toolbar inputs only, never billing lines.

**Authorisation.** No new endpoint and no new write path of our own: visibility rides on the init gate above, and the line add goes through core's fee sheet POST, which applies core's own checks. The dropdown is a convenience, not a gate: a user who removes it gets no extra capability.

**Hard cases handled by decision (defaults, see section 6).**
- Site-local `SITE-LOCAL-1` (UNPRICED): the code is created by an admin in the walkthrough and is not in the seed, so the scenario is listed only if that code exists in `codes` (checked server-side with `QueryUtils`); otherwise omitted.
- Dated visits (S44, S36): the dropdown cannot set the encounter date; it shows the hint only.
- S35 depends on the back-office answer of step 22; the option text carries "after OmniSyn Screen 6 answer".
- `kind: backoffice` and `kind: gap` steps are never listed.

**Styling.** Reuse `public/css/omnisyn.css` classes; no new framework.

## 3. Acceptance criteria

Set-up for all: stack from the walkthrough ("First start") with `OMNISYN_SEED_DEMO=1`, logged in as `demo_clerk`, a New Encounter opened for the patient, Administrative > Fee Sheet.

1. On the fee sheet of `SYN-P01`, the toolbar contains a dropdown labelled "Demo scenario" whose options include one per `kind: "fee"` step of `capture/scenarios.json` whose `patient` is `SYN-P01` (expected list is computed from that file, minus the site-local one if the code is absent), each showing its id and title.
2. On the fee sheet of `SYN-P06` the list is the `SYN-P06` fee steps only and contains no `SYN-P01` scenario. The same holds for every other `SYN-Pxx` against the file.
3. For a patient whose `pubpid` does not start with a `DemoPatients` pubpid (for example a normally created patient) the init response HTML contains no `omnisyn-demo-scenario`, and the toolbar is otherwise unchanged.
4. With `OMNISYN_SEED_DEMO` unset, the init response for `SYN-P01` contains no `omnisyn-demo-scenario`.
5. For a user without a mapped OmniSyn role, or a request with a bad CSRF token, `check.php` `action=init` answers exactly as before this change (same state and status) and no scenario data appears in the body.
6. Choosing S01 on `SYN-P01` and confirming: the page reloads with a billing line CPT4 `SA710B` on the fee sheet (description and fee as in walkthrough step 05), care setting `DAY_SURGERY` and gross `2200` pre-filled, claim type empty. Pressing **Check with OmniSyn** answers `CLEARED` against a live OmniSyn (or the badge text "OmniSyn: OK").
7. Choosing S03 adds both `SA706B` and `SA701B` lines. Choosing S31 on `SYN-P14` adds the three `OS-ONC-*` HCPCS lines, sets claim type `ONCOLOGY`, care setting `OUTPATIENT` and three oncology rows (CDL_DRUG 2000, CDL_DRUG 800, SERVICE 700); the "Oncology line items" group is visible. Values equal the file's.
8. Choosing S12 on `SYN-P05` sets claim type `SOC_OUTPATIENT`, Referral source `POLYCLINIC`, Service `SCAN`, and the `SOC_OUTPATIENT` group is visible; fields not in the scenario are empty.
9. Choosing a scenario, then a different one, leaves no extra-field value from the first (e.g. S10 then S01: Scheme is "Not given").
10. Choosing the same scenario twice leaves exactly one billing row per scenario code (no duplicates).
11. Cancelling the confirmation adds no line, changes no toolbar value, and resets the dropdown to its placeholder.
12. Selecting the placeholder clears the toolbar inputs and removes no billing line.
13. Loading the fee sheet never adds a line or fills a field without a dropdown change (reload with a scenario already applied keeps panel values only once, then not again after a second reload).
14. Scenario S44 and S36 options show the required visit date (value from the data file) and choosing them does not change the encounter date.
15. `data/demo_scenarios.json` agrees with `capture/scenarios.json` for every fee step it lists (id, patient, codes, panel, extra, oncologyLines); an isolated test fails when they differ.
16. Every `extra` key and claim type/care setting in the data file exists in the toolbar's field catalogue and lists; a data file with an unknown key loads without that scenario and logs one PSR-3 entry (no exception reaches the page).
17. `git diff --name-only master` lists no path under `interface/forms/fee_sheet/`, `library/`, or `src/` and no `sql/` or `version.php` change.
18. Gates exit 0: `openemr-cmd phpstan` (no new baseline entries), `psr12-report`, `rector-dry-run`, `php-parserror`, `codespell`, `npm run lint:js`, `phpunit-isolated`; and the existing Twig compilation tests still pass for the changed template.
19. Browser console shows no JS error on the fee sheet of a demo patient and of a non-demo patient.

## 4. File ownership

**Engineer may edit** (all under `interface/modules/custom_modules/oe-module-omnisyn/`):
- `data/demo_scenarios.json` (new), `src/Demo/**` (new), `src/Web/CheckController.php`, `src/Web/ResultPresenter.php`, `src/ServiceFactory.php`, `src/Patient/PatientFactsReader*.php` (only if reused), `templates/omnisyn/toolbar.html.twig`, `public/js/omnisyn-fee-sheet.js`, `public/css/omnisyn.css`, module `README.md` and `docs/MAPPING.md` (one short section).
- Own unit tests for new classes only under `tests/Tests/Isolated/Modules/OmniSyn/Demo/` (new files; no edits to existing tests).
- `docs/omnisyn/walkthrough/README.md`: one short added subsection "Fill a scenario from the fee sheet". `render-readme.mjs` regenerates marked blocks, so the engineer adds the text outside `BEGIN/END` markers or in `capture/readme-text.json`, whichever the renderer reads, and runs `node render-readme.mjs --check` (exit 0).

**Tester may edit:** `tests/**` (isolated tests for loader, parity, presenter output with Twig fixtures; e2e under `tests/Tests/E2e/` for criteria 6 to 13, 19), and `acceptance/**`. Twig render fixtures under `tests/Tests/Isolated/Common/Twig/fixtures/render/` only if the toolbar has a render test (tester regenerates with `update-twig-fixtures`).

**Off limits to the engineer:** all tests and fixtures except the new-file exception above, `phpunit*.xml`, `phpstan*`, `.phpstan/**`, `.github/**`, `rector*.php`, `eslint.config.mjs`, `.claude/**`, `AGENTS.md`, `sites/**`, `sql/**`, `version.php`, `interface/forms/fee_sheet/**`, `library/**`, core `src/**`. **Off limits to the tester:** all product source.

## 5. Invariants at risk

- Core must not name module classes / module UI in the module: all edits are under the module; criterion 17 guards it.
- No direct output, Twig only, `QueryUtils` for queries, nowdoc SQL: pubpid and code-exists lookups go through `QueryUtils` with `<<<'SQL'`; markup only in Twig.
- Request input via Symfony `Request`; no superglobals: the controller already uses `Request`; no new reads of `$_POST`.
- PHPStan level 10, no baseline entries, strict types, no `mixed` without narrowing: JSON is parsed into typed DTOs with explicit narrowing; criterion 18.
- Catch rules: the loader catches `\JsonException` by name only, never `\Throwable` without rethrow; no `getMessage()` shown to users.
- Clinical data writes: the add-line path is core's, but it writes billing rows at once. Guards: demo-mode and `SYN-` gates (criteria 3, 4), confirmation (criterion 11), no deletes (criterion 12).
- Compliance output: none touched.
- Schema: none touched (criterion 17).

## 6. Risks and open questions (defaults chosen; user may override)

- **Demo-mode signal.** Default: `OMNISYN_SEED_DEMO=1` via `DemoResetMode`. Confirm the web (Apache) process sees that env as the settings page's "Reset demo" implies; if not, the engineer must say so rather than invent another flag.
- **Page reload loses toolbar state.** Handled with `sessionStorage` re-apply (step 3). If a `Refresh` or Save reload later clears the toolbar, that is existing behaviour.
- **Two copies of scenario data.** Parity test mitigates; alternative (ship `capture/scenarios.json` into the module) was rejected because it carries screenshot-specific fields. Question: is a build step to generate `demo_scenarios.json` wanted later? Default: no.
- **UNPRICED / SITE-LOCAL-1.** Default: listed only when the code exists. Alternative: seed the code in `DemoSeeder` (touches provisioning, out of scope).
- **S44/S36 dates.** Default: hint only. Alternative: set the New Encounter date automatically (not on the fee sheet, out of scope).
- **Provider auto-select** is best effort by display name; if the name differs the clerk selects it as in the walkthrough.
- **Translations.** Scenario titles are English only.
- **Scope of backoffice scenarios.** Not listed; S35 shows a prerequisite hint only.
