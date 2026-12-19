# Plan: scenario-fill-still-empty

Branch `fix/scenario-fill-still-empty` (from master 7dcdbdcff4). Module root (M): `interface/modules/custom_modules/oe-module-omnisyn/`. Diagnosis by code reading and by reading the workbook extracts (`tmp/xlsx/all_sheets_dump.json`, `workbook_scenarios.json`); nothing was run.

**Phases.** Phase 1 (this task, ordered by the user's latest instruction "fix preseeded OpenEMR codes if there's missing values"): seeded codes get the fees they lack. Phase 2 (optional, section 9): the toolbar-fill robustness items from the first diagnosis. A new live run (fresh stack from master, Chromium, `demo_clerk`) filled the toolbar on the reload path, on repeat choice and after a manual clear, so the browser path is not the proven cause of the original report.

## 0. New findings (Phase 1)

1. **Fee gap.** Only 18 of 2120 TOSP rows and all 23 service rows carry a fee in `M/data/catalogue/tosp.json` / `services.json` (manifest `counts.prices` 41, `source_sha256` a1da5b7a...). The seeder inserts `codes.fee` from the row and, when not null, a `prices` row (`src/Provision/DemoSeeder.php:156-166`, `QueryUtilsCodeStore.php:67-79`, `QueryUtilsCatalogueExtras.php:23-32`). Rows with `fee: null` get neither, so a scenario line shows 0.00.
2. **Codes with no fee that dropdown scenarios add** (read from `M/data/demo_scenarios.json`, fee read from `tosp.json`): SA701B, SA702B, SA704B, SA705B, SA706B, SA710B, SA711B, SA702R, SA804B. Codes already priced: all `OS-*` services, `OSD-1C-SCRCOL`, `OSD-2B-POLYP`, `OSD-2B-UMBH`, `OSD-3B-KNEESCOPE`, `OSD-MSP-SKIN`. `SITE-LOCAL-1` (UNPRICED scenario) is made by an admin, not seeded, and must stay unpriced.
3. **The dump already priced the intended procedures, under other codes.** Its 18 priced TOSP rows carry as fee exactly the scenario gross of the workbook (Scenarios sheet, column H "CMS: Gross Bill (SGD)", `xl/worksheets/sheet22.xml`): SF701I [1B] 2200 (S01), SF703C [2C] 1600 (S02), SF702C [2C] 1200 + SF715C [3A] 3600 = 4800 (S03), SL808L [4A] 5500 (S04/S27/S42), SK717N [3A] 6800 (S05), SB808K [4A] 8900 (S06), SM705T [3B] 6200 (S08), SB802H [5A] 3800 (S18), SF819A [3B] 4000 + OSD-2B-UMBH 2500 = 6500 (S21), SF849A [3B] 22000 (S23), SF801G [4A] 5200 (S25), SD838H [5B] 22000 (S30). The module's scenarios instead point at SA7xxB / SA702R / SA804B (same band, other procedure; e.g. S05 "carpal tunnel" adds a breast code, `SA701B`). Same band means the engine answer is the same (the mapper sends a seeded code as its band, `FeeSheetMapper.php:138`).
4. **Line fees never reach the engine.** `FeeSheetPostParser` says "Prices are never read" (`:20`); the mapper sets `gross_sgd` only from the toolbar value (`FeeSheetMapper.php:86-88`). So fees on the sheet cosmetic for every status, and no "fee-based derived value" exists in the module. Adding fees cannot change an expected status.
5. **Gross.** Every scenario in the file has an explicit `panel.gross` (count read from the file); no default is needed. One code serves scenarios with different grosses (SA705B: S04, S06, S25, S27, S42; SA711B: S08, S21, S23; SA710B: S01, S28; OSD-2B-POLYP: ERR-18, S22, S28), so a per-code fee cannot equal every gross, and `OSD-2B-POLYP` (6200, dump value) plus `SA710B` cannot make S28's 4200. Therefore the line sum is not used as gross and no gross changes (statuses depend on them). Only S31 (sum asserted by `DemoScenarioPanelValuesTest`, fee sum = gross) and S21/S03 (below) are exact.
6. **Other columns** (from the rows in `tosp.json`, `services.json`, `icd10.json`): description and short text are present for every scenario code; `modifier ''`, `units 1`, `active 1`, `reportable 1`, `financial_reporting 1` are set by the insert (`QueryUtilsCodeStore.php:75`); `superbill` is `''` for the nine unpriced codes and the 2100+ other TOSP rows (priced rows carry `omn_tosp`, services `omn_svc`); ICD10 `K80.20` exists (`icd10.json:23`). The only empty values are fee and superbill. Band codes `1B 1C 2B 2C 3A 3B 4A 5A 5B 7C MSP` (`DemoPatients::CODES`) are seeded as "OmniSyn demo code N" with no fee; no scenario uses them.

## 1. Goal and non-goals

**Goal.** Every code a demo scenario adds shows a non-zero fee on the fee sheet, on a fresh stack and on an existing stack already seeded with fee NULL, without overwriting any fee an admin set, and without changing any engine status, scenario gross, code, or the dump-derived catalogue files.

**Non-goals.** No change to `tosp.json`, `services.json`, `icd10.json`, `superbill.json`, `manifest.json`, `scripts/build_catalogue.php` (provenance of the SHA), `data/demo_scenarios.json`, capture `scenarios.json`, check requests or the JS. No gross default from line fees. No re-pointing of scenarios to the dump's twin codes (Option B, Q2). No MOH cap table in the seed.

## 2. Evidence: intended price per code

Rule used: the fee is the dump's convention, the workbook gross of the scenario the dump priced for the same band (so the existing 18 rows and the new rows agree), not the MediSave cap. Caps are different data and are not used as fees: the workbook band caps (Scenarios col J, TOSP verification sheet, v11 change log) are 1B 420, 1C 490, 2A 760, 2B 1120, 2C 1120, 3A 1390, 3B 1740, 4A 2380, 5A 2610, 5B 2660, 5C 2770, 7C 5290, MSP 0, facility 830. The "full 21-band table" named in the v11 change log is not in the extracted workbook (no sheet holds it), so there is no band price table to import.

| Code | Band (tosp.json) | Scenarios using it | Proposed fee (SGD) | Workbook / dump evidence |
|---|---|---|---|---|
| SA710B | 1B | S01, S28 | 2200.00 | Scenarios!H S01 = 2200; dump twin SF701I [1B] 2200.00 (`tosp.json:1007`). S28 (4200) cannot sum, see 0.5 |
| SA702B | 2C | S02 | 1600.00 | Scenarios!H S02 = 1600; twin SF703C [2C] 1600.00 (`:1026`) |
| SA706B | 2C | S03 | 1200.00 | twin SF702C [2C] 1200.00 (`:1015`); with SA701B sums to S03 gross 4800 (Scenarios!H S03) |
| SA701B | 3A | S03, S05 | 3600.00 | twin SF715C [3A] 3600.00 (`:1113`); 1200 + 3600 = 4800. S05 gross 6800 (twin SK717N) differs, see 0.5 |
| SA704B | 2B | ERR-15 | 210.00 | scenario `panel.gross` 210 = workbook S15 gross (Scenarios!H S15 = 210); no dump twin |
| SA705B | 4A | S04, S06, S25, S27, S42 | 5500.00 | Scenarios!H S04 = S27 = S42 = 5500; twin SL808L [4A] 5500.00 (`:1933`). S06 (8900) and S25 (5200) differ |
| SA711B | 3B | S08, S21, S23 | 4000.00 | twin SF819A [3B] 4000.00 (`:1274`); with OSD-2B-UMBH 2500 = S21 gross 6500 (Scenarios!H S21). S08 (6200) and S23 (22000) differ |
| SA702R | 5A | S18 | 3800.00 | Scenarios!H S18 = 3800; twin SB802H [5A] 3800.00 (`:433`) |
| SA804B | 5B | S30 | 22000.00 | Scenarios!H S30 = 22000; twin SD838H [5B] 22000.00 (`:923`) |

The values are proposals computed from the cited cells; the engineer reads each again from `tmp/xlsx/workbook_scenarios.json` and `tosp.json` and records the evidence beside each entry. The workbook's own SHA-256 is to be supplied by the orchestrator (not available to the planner). Optional (Q3): the 11 band codes with the band caps above as fee (not charges).

## 3. Design (module only)

1. **Overlay data file** `M/data/catalogue/fee_overlay.json`: list of `{type, code, fee, superbill (optional), source}`; `source` names workbook sheet, column, scenario id (or the twin dump code). It is read by a new small class, separate from `CatalogueDataset`, so `dataset->tosp()` / `services()` and the manifest count test (`CatalogueDataTest.php:52-57`) are untouched and the dump provenance stays valid. Rejected: editing `tosp.json` (breaks `source_sha256`/count pins and "same dump gives same files"); changing `build_catalogue.php` to merge (same provenance break).
2. **Seeder step.** `DemoSeeder::writeCodes` gains a last step "apply fee overlay": for each overlay entry whose code exists under its code type, set `codes.fee` and the `standard` price row only when `codes.fee IS NULL` and there is no standard price row with a non-null price; set `superbill` only when it is `''`. Otherwise untouched. It runs on every provisioning (`Provisioner.php:56`, demo reset `DemoResetService.php:131`), so an existing stack is repaired on the next provisioning with no migration. Already-filled rows (fee not NULL, including an admin's 0.00) are never changed; a re-run writes nothing. Report entry `codes.fees` (Applied when it wrote, AlreadyPresent when nothing was missing, Skipped when the code type is absent), like `codes.prices` (`DemoSeeder.php:172`).
3. **New narrow interface** `FeeOverlayStore` (read the fee state of one code, write fee/price/superbill) with a `QueryUtilsFeeOverlayStore` using `QueryUtils` and nowdoc SQL, injected as an optional last constructor argument of `DemoSeeder`, wired in both `new DemoSeeder(...)` places of `ServiceFactory.php` (`:243`, `:282`). Rejected: adding methods to `CodeStore` / `CatalogueExtras` (the test doubles `MemoryCodeStore`, `MemoryCatalogueExtras`, `CountingCodeStore`, `RecordingDemoStore`, `ResetWorld` implement them and would all break).
4. Both `codes.fee` and the `prices` row are written, as the seeder already does for priced codes; the live check (L1) confirms which one the fee sheet displays.
5. Docs: walkthrough README and `M/docs` say that the scenario lines carry list prices that are not used by the check, and that gross comes from the toolbar.

## 4. Acceptance criteria (Phase 1)

PHPUnit isolated (`vendor/bin/phpunit -c phpunit-isolated.xml --filter OmniSyn`, exit 0). All sets are read from the data files, never typed into the tests.

A1. Every code of every scenario in `demo_scenarios.json` that is not `siteLocal` has a fee greater than zero with two decimals, from `tosp.json`/`services.json` or the overlay. `SITE-LOCAL-1` has none.
A2. The overlay does not touch any code that already has a fee in `tosp.json`/`services.json`; every overlay code exists in those files; no duplicate entries; fees are decimal text, greater than zero, at most two decimals; each entry has a non-empty `source`.
A3. `manifest.json` counts (including `prices`) and `source_sha256` equal their values on master, and `tosp.json`, `services.json`, `icd10.json`, `superbill.json` are unmodified (checked by manifest counts plus the existing parity tests).
A4. Seeder with in-memory doubles: (i) fresh seed writes the fee and a standard price for each overlay code, once; (ii) a second run writes nothing and reports `codes.fees` AlreadyPresent; (iii) a pre-existing row with NULL fee gets the fee; (iv) a pre-existing row with fee 99.00 or with an admin standard price keeps it, no write; (v) code type missing: Skipped, no exception; (vi) `superbill` set only when empty.
A5. Mapping is price blind: the mapped body for the same lines posted with different `bill[n][price]` values is identical.
A6. `DemoScenarioPanelValuesTest` (S31 line sum equals gross) and the scenario/capture parity tests pass unmodified; every `panel.gross` and every `expected` block equals master's. For S03 and S21 the sum of the line fees of their codes equals the scenario gross (computed). A report (not an assertion) lists the scenarios whose line sum differs from gross.

Live (fresh throwaway stacks per the walkthrough README; `demo_clerk`):
L1. After choosing each scenario in the dropdown, every added line on the fee sheet shows the fee of its code (value read from the DB or from the data files) and none shows 0.00; the field read is the one the fee sheet displays (state which of `codes.fee` / `prices`).
L2. All statuses of the capture run equal `expected.status` in `capture/scenarios.json` (same count as master, no change), and the three toolbar values equal the data.
L3. Upgrade: on a stack provisioned from master's code (fees NULL), run provisioning with the new code (`omnisyn-provision`, or the demo reset): the nine codes get their fee; a fee set by hand before (one code edited to 99.00 through the code admin or SQL in the throwaway DB) is unchanged; a second run changes nothing.
L4. Teardown per `AGENTS.md`; no secrets in the repo; report what was not run.

Gates: phpcs, PHPStan (full, no baseline entries), rector, codespell, `node render-readme.mjs --check`, `npm run check:lane -- --role <engineer|tester|planner>`.

## 5. File ownership

**Engineer (M only):** `data/catalogue/fee_overlay.json`; new `src/Provision/Catalogue/FeeOverlay.php` (reader), `src/Provision/FeeOverlayStore.php`, `src/Provision/QueryUtilsFeeOverlayStore.php`; `src/Provision/DemoSeeder.php`; `src/ServiceFactory.php`; `docs/omnisyn/walkthrough/README.md` and `M/docs/` text. Must not read `tests/**/acceptance/`.
**Tester:** `tests/**`: new overlay data test, seeder overlay tests with a new in-memory `FeeOverlayStore` double, update of any exact-report-name assertions (`CatalogueSeedTest.php:115-124`), live driver under `tmp/`.
**Off limits to the engineer:** all tests/fixtures, evaluator configs, `AGENTS.md`, `CLAUDE.md`, `.claude/**`, `tosp.json`, `services.json`, `icd10.json`, `superbill.json`, `manifest.json`, `scripts/build_catalogue.php`, `src/Provision/Catalogue/Build/**`, `data/demo_scenarios.json`, `capture/scenarios.json`, `sql/**`, `version.php`, core.

## 6. Invariants at risk

- Schema: none (existing `codes`/`prices` tables; no sql_upgrade, no `v_database` change).
- Clinical/billing data: only demo catalogue rows; guard A4(iv) (never overwrite admin fees) and L3.
- `QueryUtils` and nowdoc SQL; strict types; constructor injection; PSR-3 logging with context; catches name exceptions, no `getMessage()` to users.
- Provenance: dump-derived files unchanged (A3). Compliance output: none touched.
- Audit/transaction: the new writes run inside the same `ResetTransaction` wrapper as the other code writes (`DemoSeeder::seedCodes`).

## 7. Risks and open questions (user decisions, no defaults invented)

- Q1. Fee = scenario gross of the dump twin (proposal), not the MediSave cap. Codes shared by scenarios with different grosses show a fee that matches one of them (section 2). Accept, or give a price list.
- Q2. Option B: re-point scenarios to the dump's priced twin codes (S01 SF701I, S05 SK717N, S25 SF801G, ...). Same bands and exact sums, semantically correct (S05 would no longer add a breast code), but it changes codes in `demo_scenarios.json`, `capture/scenarios.json`, README and the pinned tests, and the live statuses must be re-proven. Separate task unless the user says yes.
- Q3. Give the 11 band codes (`1B`..`MSP`) the band cap as fee? They are not used by any scenario.
- Q4. Admin "cleared" fees: a NULL fee is treated as missing; an admin who blanks a fee gets it back on the next provisioning. Accept.
- Q5. The workbook SHA-256 for the `source` field is not available to the planner.
- Not verified: which of `codes.fee` / `prices` the fee sheet displays (L1 decides); the number of scenarios (51 per the coordinator, count to be read from the file).

## 8. Earlier diagnosis (condensed; reload-path fill)

Data is complete for all scenarios (S18 claim type blank on purpose); `applyFill` cannot miss an option; CSS does not hide the inputs. The reload-path fill relies on browser-owned state (storage carrier, 30 s TTL `omnisyn-fee-sheet.js:25`, `encounter_key` from init `:1044`, `CheckController.php:147`), and every failure is silent. Ranked hypotheses: H1 fill lost on the reload path (second script instance `:1040-1047`; empty `encounter_key` when `session.encounter` is 0 `OpenEmrAccessGate.php:61-65`; slow init; two tabs; storage rules); H2 stale cached JS (`Bootstrap.php:64`, core `?v=v_js_includes` is a release counter, `src/Core/Header.php:377-385`); H3 in-place path with codes already on the sheet; H4 by-design empty toolbar after Save/Back or a suppressed confirm. The new live run did not reproduce H1, H3 or the base path in Chromium; admin login was not tested.
Experiments if Phase 2 proceeds: E1 count `#omnisyn-toolbar`/script/init requests; E2 open the fee sheet where `session.encounter` is 0 and capture the confirm text; E3 delay init 31 s; E4 two tabs, blocked `sessionStorage`, Firefox/WebKit if installed; E5 serve an older module JS against the current HTML and read cache headers; E6 repeat choices; E7 declined confirm, Save then look, Back; E8 role mapping removed.

## 9. Phase 2 (optional, after Phase 1, same branch only if the user asks)

Design: carry the chosen scenario id in the form action's query string and read it on load (no storage, TTL or key), remove it with `replaceState`, keep storage as fallback; read-back of the three controls with a visible status line and `data-omnisyn-fill="applied|partial|failed"`; one-toolbar guard in `init()`; cache-buster (file mtime/hash) on the module JS and CSS URLs in `Bootstrap::addScript/addStyle`. Acceptance (Jest J1-J6, isolated P1-P2, live L-P1..L-P5) as drafted earlier: URL carries the id and survives blocked storage and a 31 s init; unknown id or unsettable value shows the status line; two script copies give one toolbar and one init; module asset URL changes with the file. Ownership: engineer `public/js/omnisyn-fee-sheet.js`, `templates/omnisyn/toolbar.html.twig`, `public/css/omnisyn.css`, `src/Bootstrap.php`; tester `tests/**`. Open: whether the core fee sheet drops a query on its POST (decides the primary carrier); acceptability of the scenario id in the web server log. Rejected: server session keyed by pid+encounter (new endpoint, session writes, tab races).
