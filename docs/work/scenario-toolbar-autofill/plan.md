# Plan: scenario-toolbar-autofill (revised)

Branch: `fix/scenario-toolbar-autofill`. Module root (M): `interface/modules/custom_modules/oe-module-omnisyn/`.

## 1. Goal and non-goals

**Goal.** Choosing any demo scenario on the OmniSyn fee-sheet toolbar fills claim type, care setting and Gross SGD, plus the scenario's other fields, so the presenter only presses Check. Cause (live reproduction by the orchestrator, raw output `tmp/orch/runlive8-before.txt`): the fill code works on the reload path; the toolbar equals the scenario's `panel` block, and the blanks are exactly the fields `panel` omits in `data/demo_scenarios.json`. Fix: complete the data so every scenario sets all three.

**Non-goals.** No change to the fill/lock/flag JS, the server, the check request or the scenario codes, extra fields, oncology lines, encounter dates. No new status line, typed-value protection or bfcache messaging (dropped from the first plan; H2 to H4 were not reproduced). Gross values already present are not changed.

## 2. Design

Data only, in two lock-step files that a parity test compares:
- `M/data/demo_scenarios.json` (`panel` of each of the 24 scenarios).
- `docs/omnisyn/walkthrough/capture/scenarios.json` (same `panel` blocks; the capture script and the parity test read them). Its `expected` blocks are NOT edited.
- `docs/omnisyn/walkthrough/README.md`: each scenario's "Panel:" sentence is updated to name the three values, and the "Fill a scenario from the fee sheet" section (around lines 229-232) states that a scenario fills claim type, care setting and gross.

How values are chosen (no number is invented):
- Claim type from `ResultPresenter::CLAIM_TYPES`, care setting from `ResultPresenter::CARE_SETTINGS` (`M/src/Web/ResultPresenter.php:32-33`), the same lists `FeeSheetMapper` accepts (`M/src/Mapping/FeeSheetMapper.php:27-28`).
- Claim type follows the scenario's meaning: a `claim_type=...` hint in `M/data/catalogue/services.json` where it exists (S12, S33, S34-S40), the walkthrough step text, and the scenario id (S10 CDMP, S31 oncology, S44 accident, ERR-25 COB). TOSP surgical bands (CPT4 `SA7xx`, `OSD-*`, site-local) use `DAY_SURGERY`, the same value the existing care settings of those scenarios use.
- Care setting: `DAY_SURGERY` where the data already has it and for the other surgical TOSP scenarios; `OUTPATIENT` for consultation and service-line scenarios. `INPATIENT` is not used (no scenario is an admission).
- Gross: unchanged where set. S31 is the only one missing: the sum of its three line fees from `services.json` (OS-ONC-PEMB + OS-ONC-PALB + OS-ONC-SVC), which equals the sum of its oncology line amounts in the data file.

Per-scenario values (new values marked +; "fallback" is what the scenario keeps if the live answer changes):

| Scenario | Claim type | Care setting | Gross SGD | Fallback if its answer changes |
|---|---|---|---|---|
| S01 | DAY_SURGERY+ | DAY_SURGERY | 2200 | claim type blank |
| S02 | DAY_SURGERY+ | DAY_SURGERY | 1600 | claim type blank |
| S03 | DAY_SURGERY+ | DAY_SURGERY | 4800 | claim type blank |
| S18 | DAY_SURGERY+ | DAY_SURGERY | 3800 | claim type blank (statutory override) |
| S08 | DAY_SURGERY+ | DAY_SURGERY | 6200 | claim type blank |
| ERR-15 | DAY_SURGERY+ | DAY_SURGERY+ | 210 | blank the changed field |
| ERR-18 | DAY_SURGERY+ | DAY_SURGERY+ | 6200 | blank the changed field |
| S10 | CDMP+ | OUTPATIENT+ | 110 | blank the changed field |
| S12 | SOC_OUTPATIENT | OUTPATIENT+ | 580 | care setting blank |
| S25 | DAY_SURGERY+ | DAY_SURGERY | 5200 | claim type blank |
| S31 | ONCOLOGY | OUTPATIENT | 3500+ (sum of the three line fees) | gross blank |
| S44 | PERSONAL_ACCIDENT | OUTPATIENT+ | 1350 | care setting blank |
| S33 | PRE_POST | OUTPATIENT+ | 640 | care setting blank |
| ERR-25 | COB | OUTPATIENT+ | 5200 | care setting blank |
| UNPRICED | DAY_SURGERY+ | DAY_SURGERY+ | 4800 | blank the changed field |
| S34 | WORK_INJURY | OUTPATIENT+ | 450 | care setting blank |
| S35 | WORK_INJURY | OUTPATIENT+ | 450 | care setting blank |
| S36 | WORK_INJURY | OUTPATIENT+ | 5000 | care setting blank (cap split) |
| S37 | WORK_INJURY | OUTPATIENT+ | 3200 | care setting blank |
| S38 | WORK_INJURY | OUTPATIENT+ | 800 | care setting blank |
| S39 | WORK_INJURY | OUTPATIENT+ | 250 | care setting blank |
| S40 | WORK_INJURY | OUTPATIENT+ | 180 | care setting blank |
| S22 | DAY_SURGERY+ | DAY_SURGERY | 6200 | claim type blank |
| S26 | DAY_SURGERY+ | DAY_SURGERY | 8750 | claim type blank |

The values marked + are proposals from the contract meaning, not verified against the OmniSyn engine; the live run of all 24 scenarios is the gate. Adding a claim type can change engine routing (most at risk: S18, S36, S37, S02, UNPRICED). A scenario whose status or error codes differ from `expected` in `docs/omnisyn/walkthrough/capture/scenarios.json` keeps the blank per the fallback column, and the final report lists it (the final table is what the orchestrator confirms live, not this one).

Rejected alternatives: filling blanks in JS with defaults (hides data, invents values for all scenarios); deriving claim type on the server at check time (changes OmniSyn requests outside the fill); keeping blanks and only documenting them (the user asked for all three).

## 3. Acceptance criteria

1. PHPUnit isolated (`vendor/bin/phpunit -c phpunit-isolated.xml --filter DemoScenario` exits 0): for every scenario in `M/data/demo_scenarios.json`, `panel.claimType` is a value of `ResultPresenter::CLAIM_TYPES`, `panel.careSetting` is a value of `ResultPresenter::CARE_SETTINGS`, and `panel.gross` is a numeric string greater than zero with at most two decimals. All three keys exist in all 24 scenarios (the count is read from the file, not hard-coded).
2. Loading the file with `DemoScenarios::fromFile` returns the same number of scenarios as the file has entries (none dropped), and `fillData()` of each returns non-empty `claimType`, `careSetting` and `gross`.
3. Parity: the `panel` of each scenario in `demo_scenarios.json` equals the `panel` of the same id in `docs/omnisyn/walkthrough/capture/scenarios.json`; the `expected` blocks of that file are byte-identical to master's (git diff shows no change inside any `expected`). The existing parity test's S01/S31 "claim type empty / gross empty" assertions are updated by the tester to the new values; no other expectation weakens.
4. S31 gross equals the sum of the fees of its three codes in `M/data/catalogue/services.json` and the sum of its `oncologyLines` amounts (computed in the test from the files).
5. Jest (`npx jest tests/js`): with an option built from the data of a scenario that has all three (read from the data file, e.g. S01) and its codes already on the sheet, confirming fills `#omnisyn-claim-type`, `#omnisyn-care-setting`, `#omnisyn-gross` with exactly the data values. Same through the reload path (`applyPendingDemo` with a fresh flag). For S31 the three oncology rows also exist and `#omnisyn-gross` equals the S31 data value. All existing Jest tests still pass; the ones asserting "claim type empty" for S01 or "gross empty" for S31 are rewritten by the tester.
6. Walkthrough README: for every scenario step, the "Panel:" sentence names the claim type, care setting and Gross SGD equal to the data file (a test or grep over the README checks each id's three values); the "Fill a scenario from the fee sheet" section no longer says that fields stay empty and says claim type, care setting and gross are filled.
7. Live (orchestrator, fresh throwaway stacks, SYN patients, new visit per scenario): after choosing each of the 24 scenarios, `#omnisyn-claim-type`, `#omnisyn-care-setting`, `#omnisyn-gross` equal the data file's values; Check (or Save for scenarios with `action: save`) returns exactly the `status`, `errors` (and `amounts`, `saveBlocked` where present) of the scenario's `expected` in `capture/scenarios.json`. Any scenario that differs is reverted per the fallback column, re-run, and listed in the report.
8. Gates: phpcs, PHPStan, rector, codespell on changed files; `npm run check:lane -- --role engineer` passes.

## 4. File ownership

Engineer: `M/data/demo_scenarios.json`, `docs/omnisyn/walkthrough/capture/scenarios.json` (`panel` blocks only), `docs/omnisyn/walkthrough/README.md`, `M/docs/` if it describes the blanks. No product PHP or JS.

Tester: `tests/**` only: update `tests/Tests/Isolated/Modules/OmniSyn/Acceptance/DemoScenarioDataParityTest.php` (lines near 196-240 assert blanks), `tests/Tests/Isolated/Modules/OmniSyn/Demo/DemoScenariosTest.php` and `tests/js/omnisyn-fee-sheet-demo.test.js` where they assume blanks (S01 claim type empty, S31 gross empty); add the new data test (criteria 1, 2, 4) and the Jest checks (criterion 5). The engineer must not read `tests/**/acceptance/`.

Off limits for both: `expected` blocks of `capture/scenarios.json`, `src/**`, `public/**`, `templates/**`, `AGENTS.md`, `CLAUDE.md`, `.claude/**`, `.github/**`, `phpunit*.xml`, `jest.config.js`.

## 5. Invariants at risk

- Compliance-governed output: not touched (no C-CDA/FHIR). The values are sent to the OmniSyn validate call only when the clerk presses Check; they pass the existing allow-list (`FeeSheetMapper`). Guard: criterion 1 uses the same enum lists; criterion 7.
- Tests are the evaluator: the engineer edits no test; the tester edits the three blank-assuming tests (they encode the old data, not behaviour).
- Demo data is synthetic and carries no patient data; no secrets in the repo (integration key stays in an env file outside it).
- No schema, ACL, PHP code, or `$e->getMessage()` exposure changes.

## 6. Risks and open questions

1. The proposed + values are judged from the contract text; the OmniSyn engine may route differently with a claim type set (see fallback column). Only the live run of all 24 settles it.
2. Gross for S44 (1350) is far from its line fee (480), and other grosses are not equal to fees; they predate this change and are kept because their `expected` results depend on them. Confirm the user accepts that "plausible" means "the value the walkthrough already uses".
3. `SOC` is still in `CLAIM_TYPES` against the contract enum (see `M/docs/CLERK_PARITY.md`); not used by any scenario, left alone.
4. S41 (the "gap" step) has no fee-sheet scenario and no dropdown entry; unchanged.
