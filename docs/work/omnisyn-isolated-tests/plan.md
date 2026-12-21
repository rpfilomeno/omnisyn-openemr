# Plan: omnisyn-isolated-tests

Branch `fix/omnisyn-isolated-tests`. No live stack needed. Planner did not run anything (read-only tools); every "verified" below means read in the files, and the tester must re-run it.

## 1. Goal and non-goals

**Goal.** Make `vendor/bin/phpunit -c phpunit-isolated.xml --filter OmniSyn` green apart from the environmental failures, by reconciling the isolated OmniSyn tests, the module data and the docs after PR #28 (419bfc2e7d..954df3913d) turned 27 formerly dropdown-only scenarios (S04, S05, S06, S07, S09, S11, S13-S17, S19-S21, S23, S24, S27-S30, S32, S42, S43, S45-S48) into capture steps 41-67 of `docs/omnisyn/walkthrough/capture/scenarios.json`. Each stale side is fixed on its own merits; module behaviour (what the dropdown offers, fills and sends) does not change.

**Non-goals.** No change to `AssetCacheBusterTest` (2 errors + 1 warning on clean master): the throwaway container has no git checkout, so it fails for an environmental reason only. No change to scenario codes, panels, extras, dates, gross values, catalogue data or any PHP under `interface/modules/**/src`. No weakening of an assertion, no skip/todo markers. No recapture, no live stack, no new screenshots.

## 2. Diagnosis (cause confirmed by reading; evidence per failure)

Cause confirmed: `capture/scenarios.json` now has `kind: fee` steps for all 27 ids (e.g. S04 at line 195, S29 at 249, S46 at 267), the walkthrough README coverage table reads `Captured, step 41` ... `step 67`, and the held-out walkthrough acceptance (`tests/Tests/Isolated/Modules/OmniSyn/acceptance/walkthrough/checks.mjs` lines 78-80, `NOW_CAPTURED`) already encodes the new world. So the PHP isolated tests are the stale side except for the two title strings.

| # | Failure | Stale side | Evidence | Fix |
|---|---|---|---|---|
| 1 | `AllScenariosDataTest::theReadmeCoverageTableHasTheNewPhraseForEachNewIdAndKeepsS41AsAGap` (line 573) expects `In the dropdown, checked live, not screenshotted` | Test | README rows for the 27 ids say `Captured, step NN`, generated from `readme-text.json`/`observed.json` by `render-readme.mjs`; `checks.mjs` line 78 says those rows "must now read Captured, step NN". | Tester: expect `Captured, step NN` where NN is the step number of that id's `### Step NN: <id>:` heading in the same README (not a bare regex). S41 stays `Gap by design, step 20`; row count assertion stays. |
| 2 | `DemoScenarioDataParityTest::everyFeeStepIsListedAndAgreesWithTheCaptureFile` S29, S46 titles | Product/docs (genuine drift, never reconciled: the 27 were exempt from this test until now) | Data titles: S29 `..., dated 2026-11-27`; S46 `..., dated 2026-11-27 (undated it answers ADVISORY)`. Capture titles: `..., visit dated 2026-11-27` for both. The toolbar template (`templates/omnisyn/toolbar.html.twig` line 90) already appends `(visit must be dated <date>)` to every dated option, so the live label (recorded in `observed.json` `dropdownOption` on 2026-12-21) is `... dated 2026-11-27 (visit must be dated 2026-11-27)`. `AllScenariosDataTest` line 427 requires the data title to contain `dated <encounterDate>`; `checks.mjs` only requires the date in the README body. The module README says the two files are copies "keep the two in step". | Make the capture title equal the data title (see section 3, decision D1). The parity test is unchanged. |
| 3 | `dataFileListsNothingThatIsNotAFeeStep`: S04 on allowlist but a capture step | Test | S04 is `kind: fee`. Intent of the test (data file lists only fee steps) still holds and now covers every entry. | Tester: remove the `DROPDOWN_ONLY` allowlist and its count-27 assertion; assert every data id is a fee step of the capture file (no exceptions). |
| 4 | `perPatientListsEqualTheCaptureFileGroupedByPatient` | Test | The skip of `DROPDOWN_ONLY` ids in `$actual` was the only difference in the diff. | Tester: drop the skip; keep `assertSame` (order included, so data-file order must equal capture order). If ordering turns out to differ for some patient, that is a product-data defect: report to the orchestrator, engineer reorders `demo_scenarios.json` entries; the test is not relaxed. |
| 5 | `DemoScenarioServerGateTest::syntheticPatientOneGetsExactlyItsFeeStepsFromTheCaptureFile` | Test | `captureIds('SYN-P01')` now contains S04-S07, S19, S20, S45, so the "tail of dropdown-only ids" is empty. | Tester: assert `$expected === $actual` for both the selector list and the rendered options (same as the SYN-P06 test), drop the `$dropdownOnly` tail. |
| 6 | `FeeOverlayDataTest::everyScenarioGrossAndExpectedBlockIsAsOnMaster` size 52 vs 25 | Test (pin) | The 27 new steps each carry an `expected` block, 25 + 27 = 52. The 51-scenario gross hash passes unchanged, so no data changed. | Tester: prove the original pin first (hash of the first 25 `[id, expected]` pairs in file order, and of the pairs of the 25 pre-existing ids, still equals `e4044e85...`; read the old file with `git show 419bfc2e7d^:docs/omnisyn/walkthrough/capture/scenarios.json` on a host with git). Then pin the new count and new hash of all pairs (computed from the file by the tester, not copied from anyone) and update the comment to name PR #28 as the reason. Both assertions remain. |

Not failing, but stale comments naming "dropdown-only" scenarios: `DemoScenariosTest.php` line 43, `DemoScenarioPanelValuesTest.php` line 287, `DemoScenarioServerGateTest.php` line 126, `DemoScenarioDataParityTest.php` line 36. Tester rewords them; assertions stay. `DemoScenariosTest` line 44 asserts the P01 tail as a set and still passes; tester may fold it into an exact-order assertion matching the capture order if that is true (stronger, not weaker).

## 3. Design

- **Tests (tester)**: only the edits in the table (rows 1, 3, 4, 5, 6 plus comments). Files: `Acceptance/AllScenariosDataTest.php`, `Acceptance/DemoScenarioDataParityTest.php`, `Acceptance/DemoScenarioServerGateTest.php`, `Provision/Catalogue/FeeOverlayDataTest.php`, plus comment-only changes in `Demo/DemoScenariosTest.php` and `Demo/DemoScenarioPanelValuesTest.php`. Net assertions must not drop; the removed allowlist is replaced by a stricter one (no exceptions).
- **Module README (engineer)**: `interface/modules/custom_modules/oe-module-omnisyn/README.md` line 269 says "The 24 entries that have a fee step ... are a copy of it (keep the two in step); the other 27 are dropdown-only and have no screenshots." Now every entry (51) has a fee step. Reword: all entries are a copy of the capture steps (keep in step; `DemoScenarioDataParityTest` enforces it), none is dropdown-only. The count is stated by reading the file; engineer should phrase it without a hard-coded number or compute it from `demo_scenarios.json`. Also check `docs/CLERK_PARITY.md` line 121 in the module for the same "not screenshotted" claim and correct it if it contradicts the walkthrough README coverage table.
- **Title reconciliation, D1 (recommended: capture title := data title)**: set `title` of S29 and S46 in `docs/omnisyn/walkthrough/capture/scenarios.json` to the data-file strings, then regenerate `docs/omnisyn/walkthrough/README.md` with `node docs/omnisyn/walkthrough/capture/render-readme.mjs` (offline, deterministic). Why: `observed.json` records the live dropdown label built from the data title on 2026-12-21 and stays true; the data title is what the demo user reads and carries the S46 ADVISORY hint; no recapture is needed. Rejected: change the data titles to the capture strings (stale `observed.json` `dropdownOption` and the README quote of it, and a redundant label `visit dated ... (visit must be dated ...)`, and loses the S46 hint); relax the parity test to skip titles (weakens the test); recapture live (out of scope, needs stacks).
- **Walkthrough README coverage rows** need no change (already correct).
- **Order / scope of changes is small**: no PHP product file changes are expected. If the tester finds the order mismatch in row 4, only the order of entries in `data/demo_scenarios.json` may change.

## 4. Acceptance criteria

Run in the throwaway image per AGENTS.md; `vendor/` installed; compare with a clean `origin/master` run in the same image.

1. `vendor/bin/phpunit -c phpunit-isolated.xml --filter OmniSyn` has no failure or error other than `AssetCacheBusterTest` (errors/warning from the missing git checkout; identical to clean master). The seven failures listed in section 2 are gone, and the test count does not fall below master's 3119 (data provider cases may change by the S29/S46 ids only if the provider changes; no test method is deleted).
2. `vendor/bin/phpunit -c phpunit-isolated.xml --filter DemoScenarioDataParityTest` exits 0 and its `everyFeeStepIsListedAndAgreesWithTheCaptureFile` runs one case per `kind: fee` step of `capture/scenarios.json` including S29 and S46, with title equality asserted (`assertSame` on title unchanged).
3. For every id with `kind: fee` in `capture/scenarios.json` that is also in `data/demo_scenarios.json`, `title` is byte-identical in both files; every data id is a fee step (a one-line script or the test shows it).
4. `grep -c "not screenshotted" docs/omnisyn/walkthrough/README.md` equals the number of coverage rows whose phrase says so in `readme-text.json`/`coverage` source (expected 0 after PR #28), and the 27 ids' rows read `Captured, step NN` with NN equal to the step number of that id's `### Step NN:` heading.
5. The module README no longer says that any entry of `demo_scenarios.json` is dropdown-only or has no screenshot, and states that the entries and the capture steps are kept in step.
6. `node docs/omnisyn/walkthrough/capture/render-readme.mjs --check` exits 0 and `node docs/omnisyn/walkthrough/capture/capture.mjs --check` exits 0.
7. The walkthrough acceptance runner `node tests/Tests/Isolated/Modules/OmniSyn/acceptance/walkthrough/run-all.mjs` reports 19 of 19 passing (exit 0).
8. `npx jest tests/js/omnisyn-` exits 0 (all seven `omnisyn-*` suites).
9. `vendor/bin/phpcs`, `vendor/bin/rector process --dry-run` and the full-codebase `phpstan analyse` report nothing new for the changed PHP files; PHPStan baseline files are untouched.
10. `FeeOverlayDataTest` still asserts the 51-scenario gross hash and the expected-block hash; the tester's report shows that the original 25 pairs reproduce the old pinned hash `e4044e85...`, so no earlier expectation was altered.
11. `git diff --name-only` for the engineer round is limited to the paths in section 5; `npm run check:lane -- --role engineer --base <sha>` and `--role tester` exit 0.
12. Behaviour unchanged: `DemoScenarioLoaderTest`, `DemoScenarioGuardGateTest`, `DemoScenarioSourceGuardTest`, `DemoScenarioDiagnosisDescriptionTest` and the toolbar render tests still pass unmodified.

## 5. File ownership

**Engineer (product, data, docs):**
- `interface/modules/custom_modules/oe-module-omnisyn/README.md`
- `interface/modules/custom_modules/oe-module-omnisyn/docs/CLERK_PARITY.md` (only if it contradicts the coverage table)
- `interface/modules/custom_modules/oe-module-omnisyn/data/demo_scenarios.json` (only for an ordering fix if row 4 requires it; no value changes)
- `docs/omnisyn/walkthrough/capture/scenarios.json` (the S29 and S46 `title` strings only)
- `docs/omnisyn/walkthrough/README.md` (regenerated with `render-readme.mjs`, never hand-edited)

The engineer must not edit `capture/observed.json`, `capture/readme-text.json`, screenshots, `capture.mjs`, `render-readme.mjs`, anything under `tests/**`, or read `acceptance/` held-out tests beyond what the plan names. The orchestrator should confirm `docs/omnisyn/**` is acceptable for the engineer lane (it is not in the listed product globs); if not, the orchestrator performs the two title edits and the regeneration itself.

**Tester (tests only):**
- `tests/Tests/Isolated/Modules/OmniSyn/Acceptance/AllScenariosDataTest.php`
- `tests/Tests/Isolated/Modules/OmniSyn/Acceptance/DemoScenarioDataParityTest.php`
- `tests/Tests/Isolated/Modules/OmniSyn/Acceptance/DemoScenarioServerGateTest.php`
- `tests/Tests/Isolated/Modules/OmniSyn/Provision/Catalogue/FeeOverlayDataTest.php`
- `tests/Tests/Isolated/Modules/OmniSyn/Demo/DemoScenariosTest.php`, `.../Demo/DemoScenarioPanelValuesTest.php` (comments only)

Off limits for everyone: `tests/Tests/Isolated/Modules/OmniSyn/acceptance/**` (lowercase, walkthrough held-out acceptance; read-only, it already encodes the target state), `phpunit*.xml`, PHPStan config and baseline, `.github/**`, `.claude/**`, `AGENTS.md`, `CLAUDE.md`, `sites/**`, `public/assets/**`, `swagger/**`.

Note the tester and the engineer edit disjoint paths and can run in parallel; the tester's row 2 expectations (title parity) will only pass after the engineer's title edit.

## 6. Invariants at risk

- No test weakened or skipped: guarded by criterion 10, the lane check (net assertions, no skip/todo markers) and the rule that every test edit in section 2 is tied to a cited intentional product change.
- Core must not name module classes: no `src/`, `library/`, `interface/` core change at all; nothing to break.
- Compliance-governed output (C-CDA, FHIR): untouched.
- Generated artefacts honest: README is regenerated, not hand-edited, and `render-readme.mjs --check` (criterion 6) proves it matches `scenarios.json` and `observed.json`; `observed.json` is not altered so it still records what the live run showed.
- Gross and catalogue data: unchanged; `FeeOverlayDataTest` gross hash and catalogue hashes guard that.
- Codespell / license headers: touched PHP test files keep their headers; Markdown and JSON need no header.

## 7. Risks and open questions (user decisions)

- **D1, which title wins for S29 and S46.** Recommended: the data-file titles (reasons above). The alternative (capture titles win) means editing `demo_scenarios.json` and leaving the quoted dropdown label in `observed.json` and the README stale until the next live recapture. The user should confirm or choose.
- **D2, the S46 hint "(undated it answers ADVISORY)"** then appears in the README step heading for step 65 as well. Confirm that is acceptable in a screenshot walkthrough heading, or drop it from both files (then `observed.json` is stale until recapture).
- **Row 4 ordering** could reveal that the data-file order differs from capture order for some patient. Not checked by the planner (no way to run). If it does, the engineer reorders data entries (dropdown order for the demo user changes); user may prefer to relax the order requirement instead. Default: keep order equality, as `DemoScenarioServerGateTest` already asserts it for SYN-P06.
- **Hash pin in `FeeOverlayDataTest`** is recomputed from the committed file, so it protects against future edits only; it does not prove the 27 new expected blocks are right (that is the live capture's job, `matchesExpectation` in `observed.json`).
- Planner could not run the suite or git (read-only tools); the diagnosis is from the failure log and file reads. Tester must re-run on clean master and on the branch and report the raw output; any additional failure not in the master log is a new finding for the orchestrator.
