# Plan: demo scenario Gross SGD versus fee-sheet fees

Module root below: `interface/modules/custom_modules/oe-module-omnisyn/` (written `M/`).

## 1. Goal and non-goals

**Goal.** After a clerk picks a demo scenario and saves the fee sheet, the sum of the saved non-diagnosis line fees equals the scenario's Gross SGD, for every scenario except a pinned list of deliberate exceptions. The desync that exists today is documented in the module README.

**Non-goals.** No change to the codes table, the catalogue JSON (`tosp.json`, `services.json`, `fee_overlay.json`, `manifest.json`) or the fee-overlay seeding. No change to any `panel.gross`, to the engine-facing request body or to the OmniSyn API. No core (`src/`, `library/`, `interface/forms/`) edit. No recapture of the walkthrough screenshots, `observed.json` or `capture/scenarios.json`. No change to the print matcher or its rule (fee-sheet items listed only when they sum to `settlement.total`). Whether OmniSyn's `settlement.total` equals gross for every scenario is not examined here.

## 2. Findings

All 51 scenarios in `M/data/demo_scenarios.json` were summed by hand against `tosp.json`, `services.json` and `fee_overlay.json` (the overlay wins, and the nine overlay codes have a null fee in `tosp.json`). The orchestrator's result is confirmed: **33 match, 18 do not**. Diagnosis (ICD10) lines have no fee and are ignored. S21 (4000 + 2500 = 6500) and S31 (2000 + 800 + 700 = 3500) match.

**Which side is the source of truth: gross.**
- Workbook (read by the coordinator, Scenarios sheet, treated as data): all 18 grosses in column H equal the panel gross in `demo_scenarios.json`.
- `tests/Tests/Isolated/Modules/OmniSyn/acceptance/parity/reference.json` (engine reference payloads) agrees: `gross_sgd` equals the panel gross, and `expect.total` equals the gross wherever one is recorded (S05, S35, S37, S40, S43, S45, S46, S48).
- `FeeOverlayDataTest::everyScenarioGrossAndExpectedBlockIsAsOnMaster` hashes all 51 gross values, so they are pinned.
- The codes-table fee is a demo list price that `fee_overlay.json` copied from one other scenario's gross (its `source` strings say "S03 part", "S04/S27/S42", and so on). That is why SA701B is 3600 (S03) but S05 claims 6800.

**S28 is the only scenario with several priced lines among the 18.** The workbook row reads "Combined Gastroscopy (TOSP 1B: $420) + Colonoscopy w/ Polypectomy (TOSP 2B: $1,120)" with gross 4200. Those two figures are surgical limits, not billed per-line amounts, so the workbook gives no per-line split. Only the total 4200 is workbook-backed.

| Scenario | Code(s) | Gross | Fee sum today | Decision |
|---|---|---|---|---|
| S08 | SA711B | 6200 | 4000 | line fee = gross |
| S25 | SA705B | 5200 | 5500 | line fee = gross |
| S44 | OS-ACC-CONS | 1350 | 480 | line fee = gross |
| S34, S35 | OS-WI-CONS | 450 | 250 | line fee = gross |
| S37 | OS-WI-PROC | 3200 | 5000 | line fee = gross |
| S38 | OS-WI-XR | 800 | 200 | line fee = gross |
| S40 | OS-WI-CONS | 180 | 250 | line fee = gross |
| S43 | OS-WI-CONS | 380 | 250 | line fee = gross |
| S05 | SA701B | 6800 | 3600 | line fee = gross |
| S06 | SA705B | 8900 | 5500 | line fee = gross |
| S20 | OS-ACC-CONS | 350 | 480 | line fee = gross |
| S23 | SA711B | 22000 | 4000 | line fee = gross |
| S45 | OS-ACC-PROC | 11000 | 9000 | line fee = gross |
| S46 | OS-ACC-PHYS | 1200 | 240 | line fee = gross |
| S48 | OS-ACC-PHYS | 2400 | 240 | line fee = gross |
| S28 | OSD-2B-POLYP (6200) + SA710B (2200) | 4200 | 8400 | split, documented assumption (section 3) |
| UNPRICED | SITE-LOCAL-1 | 4800 | no fee exists | **deliberate exception, kept** |

17 scenarios get a per-line fee. UNPRICED is the only exception: its code is site-local with no published price, and a priced line would contradict what the scenario tests (engine answer UNPRICED). The other 33 get no override, because a redundant override would only be a second place to keep in step. Per-scenario fees are the only design that handles shared codes (OS-WI-CONS appears in S34, S35, S39, S40 and S43 with several different grosses).

## 3. Design

**Chosen: (a) per-scenario line fee, set by the dropdown on the fee-sheet line.** The codes table stays at the catalogue price. Gross stays as pinned.

- `M/data/demo_scenarios.json`: a code entry may carry an optional `"fee"`: a plain decimal string (same format rule as `gross`, at most two decimals, above zero). Absent means "use the price core fills in". The 17 scenarios above get it. For a single-code scenario the fee is the scenario's gross.
- **S28 split (assumption).** The line whose catalogue price already fits (SA710B, 2200 from the overlay) is left to the catalogue, and OSD-2B-POLYP carries gross minus that price, which is 2000. This split is an explicit assumption, not workbook data: only the total 4200 is workbook-backed. The assumption is flagged in the module README and in the PR description. The value must be computed from the data, not typed from memory (AC 3).
- `M/src/Demo/DemoScenarioCode.php`, `DemoScenarios.php` (`parseCodes`), `DemoScenario.php` (`fillData`, array-shape docblock): carry and validate the optional fee. A malformed fee drops the scenario with the existing log entry, as other bad values do. `fillData()` returns `fee` for every code, as a string, empty when none. `DemoScenarioSelector::described()` rebuilds the code, so it must keep the fee through `withDescription()`; every constructor and wither call site needs checking.
- `M/public/js/omnisyn-fee-sheet.js`: a new `fillFees(fill, feeForm)` next to `fillDescriptions`, called at both existing call sites (the in-place path in `startScenario` and the after-reload path). For each fill code with a non-empty fee, find the line whose `bill[n][code_type]` and `bill[n][code]` match and set `bill[n][price]` to the fee. It overwrites the value of an already saved line of the same code (the same code can carry a different amount from an earlier scenario). It leaves a line alone when the fee is empty, when the code has no line, or when the price input is the hidden placeholder that core posts for users without price rights. Core `FeeSheet::save` stores `fee = price x units` from the posted price when the user holds `acct/disc` or `acct/bill`, which the demo clerk does through the `OmniSyn Fee Sheet` group. Units stay 1 (the core default), so the line fee is the amount.
- Nothing is sent to OmniSyn: `FeeSheetPostParser` never reads prices, and the toolbar gross (`omnisyn_gross_sgd`) is untouched. `FeeSheetPriceBlindTest` already pins that the mapped body does not depend on line prices. That test must stay green and unmodified.
- `M/README.md` ("Demo scenario dropdown", "Code lists"): state the model. The dropdown sets the line fee of 17 scenarios to the scenario's own Gross, the codes table keeps the catalogue price, a saved line keeps the scenario amount, and the two intentionally differ. List the UNPRICED exception and the S28 split assumption. State that the walkthrough screenshots and `observed.json` still show the old fee column for those 17 scenarios until recaptured (recapture is out of scope). Add the same one-line stale-screenshot note to `docs/omnisyn/walkthrough/README.md`.

**Rejected.**
- (b) change `panel.gross` to the fee sum: contradicts the workbook, the engine reference payloads and expected totals, breaks the pinned gross hash, and would change the engine's answers (S05 CLEARED at 6800, S45 ERR-37 split at 11000).
- (c) change the codes-table fee: one code cannot satisfy several scenarios, and it would break the pinned catalogue and overlay hashes.
- A new codes-table row per scenario: pollutes the catalogue and the pinned counts.
- Core `FeeSheet` change: breaks the module/core boundary; the posted price is already honoured.

## 4. Acceptance criteria

1. A data test over `M/data/demo_scenarios.json`, `tosp.json`, `services.json` and `fee_overlay.json` (overlay wins; a code with no fee in any file counts as no fee) computes, for each of the 51 scenarios, the sum of effective line fees over non-ICD10 codes, where the effective fee is the code's `fee` if present and the catalogue fee otherwise. The sum equals `panel.gross` for every scenario except the pinned exception list, which is exactly `["UNPRICED"]`. The test fails if that list gains or loses an id. Comparison is in whole cents.
2. The set of scenarios that carry any code-level `fee` is pinned as a list: S05, S06, S08, S20, S23, S25, S28, S34, S35, S37, S38, S40, S43, S44, S45, S46, S48. No other scenario has one, and a scenario whose catalogue sum already equals its gross has none. UNPRICED has none.
3. Every code-level `fee` in the file matches `^\d+(\.\d{1,2})?$` and is above zero. For each single-code scenario in the pinned list, the fee equals that scenario's `panel.gross`. For S28 the two effective fees sum to 4200 and the SA710B line is the catalogue price (no `fee` on it).
4. Every `panel.gross` value is unchanged (the existing `FeeOverlayDataTest` gross hash and `DemoScenarioPanelValuesTest` table stay green without edits). `tosp.json`, `services.json`, `fee_overlay.json` and `manifest.json` are byte-identical to the branch base.
5. `DemoScenarios::fromFile` loads all 51 scenarios with no log entry. `fillData()` of each scenario has, for every code, a `fee` string: the data file's fee, or `''` when none. A scenario file entry with `"fee": "abc"`, `"-5"`, `"0"` or a number type is dropped with one log entry and the other scenarios still load. The fee survives `DemoScenarioSelector::forPatient` (which adds descriptions).
6. JS, with a fake fee-sheet form: after the fill (both the no-reload path and the after-reload path), the `bill[n][price]` input of each line whose code has a fee holds exactly that fee. A saved line of the same code that holds a different earlier price is overwritten. A line whose fill fee is `''` keeps its price. A fill code with no matching line, a hidden placeholder price input, and an absent price input cause no exception and no change. Description filling and the Delete ticks behave as before.
7. After the fill and `Save` in a live stack (see the gates), the saved billing lines of S35, then S40 on the same visit, then S28 each total their scenario's gross (450, 180, 4200). The patient printout for S35 lists the fee-sheet items (its total equals the settlement total). This check needs the throwaway stacks and is run by the orchestrator, not an isolated test.
8. The request body that the module sends for a fee sheet posted with a scenario's lines is identical whether the line prices are the scenario fees or the catalogue prices (existing `FeeSheetPriceBlindTest` green and unmodified). No code line or request body contains a price or fee key. `omnisyn_gross_sgd` still carries `panel.gross`.
9. `M/README.md` documents the two prices, the 17 scenarios, the UNPRICED exception, the S28 split as an assumption (only the total 4200 is workbook-backed) and the stale walkthrough screenshots. `docs/omnisyn/walkthrough/README.md` carries the same one-line stale-screenshot note. A test greps the module README for `UNPRICED`, `desync`, `recapture` and `S28`.
10. `data/demo_scenarios.json` and `docs/omnisyn/walkthrough/capture/scenarios.json` still agree under `DemoScenarioDataParityTest` (codes compared by type and code, panel, extra, lines, date), with `capture/scenarios.json` unedited.

## 5. File ownership

**Engineer (may edit):**
- `M/data/demo_scenarios.json`
- `M/src/Demo/DemoScenarioCode.php`, `DemoScenario.php`, `DemoScenarios.php`, `DemoScenarioSelector.php`
- `M/public/js/omnisyn-fee-sheet.js`
- `M/README.md`, `docs/omnisyn/walkthrough/README.md` (one note only)
- own unit tests for new code, as new files only.

**Tester (may edit):** `tests/**` only: a new data test for AC 1 to 4, loader and fill tests for AC 5, a Jest test for AC 6 (new file under `tests/js/`), a README grep test for AC 9. The tester does not edit product source.

**Off limits to both:** `M/data/catalogue/**`, `M/src/Provision/**`, `M/src/Mapping/**`, `M/src/Print/**`, `docs/omnisyn/walkthrough/capture/**`, the screenshots and `observed.json`, core (`src/`, `library/`, `interface/forms/`), `phpunit*.xml`, `.phpstan/**`, CI config, `CLAUDE.md`, `AGENTS.md`. Existing tests are not modified by the engineer. If an existing test breaks, the engineer reports it to the orchestrator.

## 6. Invariants at risk

- Strict types, native types and PHPStan level 10, no baseline growth: `fillData()` array shape and the new constructor argument are the exposure. Guard: update the docblock shape, no `mixed`, run the full PHPStan.
- Module boundary and `Request` input: all edits are inside the module and no superglobal is read. Guard: the file list above.
- Schema and codes table: untouched. Guard: AC 4.
- Prices never reach OmniSyn: AC 8.
- Compliance-governed output: none (no C-CDA, FHIR, QRDA or Direct code is touched).
- A new parameter on `DemoScenarioCode`'s constructor is a signature change only inside the module. Add it last and optional to keep existing callers working. No `!` commit is expected.

## 7. Risks, assumptions and open questions

- **Assumption (flagged in the module README and the PR): S28 split.** The workbook gives only the total 4200. The split 2200 (SA710B, catalogue) plus 2000 (OSD-2B-POLYP) is invented to make the total add up.
- **Pinned hashes.** `FeeOverlayDataTest` pins the gross values and catalogue file hashes. This design does not touch them. A change that does is a defect.
- **Stale walkthrough.** The README already says 134 screenshots were captured on 2026-12-21. The fee column of those 17 scenarios shows the catalogue price until a recapture, which is out of scope and must be stated (AC 9). `capture.mjs` also reads the fee back, so a recapture run will record the new amounts.
- **No price rights.** A user without `acct/disc` or `acct/bill` has core ignore the posted price, so the total falls back to the codes-table price. The demo clerk has the right. Document it; do not work around it in the module.
- **Engine total versus gross.** The printout compares fee-sheet fees to `settlement.total`. For 8 of the 17 the reference `expect.total` equals gross. For the others it is not recorded or unverified, so the printout may still not list the items. Verify live and report.
- **Decision for the user.** All 17 mismatches are treated as "the fee sheet should show what the scenario claims". If any should instead stay as a visible fee-sheet-versus-gross mismatch for a demo, name it and it joins the pinned exception list with a reason. Only UNPRICED is excluded in this plan.

## 8. Gates (orchestrator runs all with its own throwaway containers)

`composer phpcs` on changed PHP, `vendor/bin/phpstan analyse` (full codebase, no new baseline entries), `vendor/bin/rector process --dry-run` (no changes), `php -l` on changed files, codespell, `npm run lint:js` (JS changed), `npx jest tests/js/omnisyn-*`, `vendor/bin/phpunit -c phpunit-isolated.xml --filter OmniSyn` (existing `FeeOverlayDataTest`, `DemoScenarioPanelValuesTest`, `DemoScenarioDataParityTest`, `FeeSheetPriceBlindTest` green and unedited), the new tests, then `npm run check:lane -- --role engineer|tester|planner --base <sha>`. DB suites are not needed (no schema or provisioning change). The live check in AC 7 uses the walkthrough throwaway stacks from `docs/omnisyn/walkthrough/README.md` and tears them down afterwards.
