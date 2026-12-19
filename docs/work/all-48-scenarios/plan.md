# Plan: all-48-scenarios

Branch `feat/all-48-scenarios`, stacked on `fix/scenario-toolbar-autofill` (PR #22). Module root `M` = `interface/modules/custom_modules/oe-module-omnisyn/`. Engine fixture `F` = `/home/ubuntu/workspace/omnisyn-poc-local/src/packages/engine/test/fixtures/scenarios_43.json` (outside the repo; the tester gets the values from the tables below, not from a path).

## 1. Goal and non-goals

**Goal.** The 48 workbook scenarios (S01 to S48, sheet "Scenarios" of OmniSyn_Master_Data_v12.xlsx) can be tested from the fee-sheet dropdown wherever the module can express them. Today 20 of the 48 are in the dropdown. After this work 47 are: choose scenario, the toolbar is filled (claim type, care setting, gross, extra fields, oncology rows), the code lines are added, Check returns the status the fixture expects. S41 is the one scenario the module cannot express (identity in the payload; refused by design). The orchestrator proves it live on fresh throwaway stacks. A scenario whose live answer differs from the fixture is reported as a discrepancy, never hidden.

**Non-goals.** No change to PHP, JS, Twig, the mapper, the clerk field catalogue, the catalogue code lists, the seed patients or the OmniSyn engine. No back-office steps (e-LOG request, CONFIRM_ACCIDENT, MOM ruling) from OpenEMR. No new code in `tosp.json` or `services.json` (a scenario that needs one is listed as blocked, section 6). No attempt to cover the workbook's patient variants (S02 vs P03, S04 at 60 days, S17 vs P02, S31b, S32b, S33b to d): the fixture and the seed hold one patient state each. Existing 24 entries keep their values.

## 2. Design

Data and docs only.

1. **Classification** (all 48; the first 20 rows of the existing set are unchanged):
   - Already in the dropdown (20): S01, S02, S03, S08, S10, S12, S18, S22, S25, S26, S31, S33, S34 to S40, S44. Plus four non-workbook presets kept as they are: ERR-15, ERR-18, ERR-25, UNPRICED.
   - **New, class R, add now (27):** S04, S05, S06, S07, S09, S11, S13, S14, S15, S16, S17, S19, S20, S21, S23, S24, S27, S28, S29, S30, S32, S42, S43, S45, S46, S47, S48. None needs the OmniSyn back-office (their state is seeded at OmniSyn).
   - **Not testable (1), class G:** S41. Reason: `BodyAllowList` and the PHI guard make `patient_name` and `nric` unsendable from OpenEMR; the dropdown must NOT offer S41.
   - Result: 47 of 48 workbook ids plus the 4 presets = 51 dropdown entries (24 + 27).
2. **Entry shape**: the existing one in `M/data/demo_scenarios.json` (`id`, `title`, `patient`, `codes`, `panel{claimType,careSetting,gross}`, `extra`, `oncologyLines`, `encounterDate`). Title format `Sxx: short meaning`, same style as the existing ones.
3. **Mapping rule** (read from `M/src/Mapping/FeeSheetMapper.php`): a CPT4 code line is sent as its TOSP band (band = the `short` field "TOSP nn" of the code in `M/data/catalogue/tosp.json`, in line order); HCPCS lines are not sent as `tosp_codes`; the sent body gets `claim_type`, `care_setting`, `gross_sgd` from the panel and the extras as typed. So each entry is built to reproduce the fixture payload `F[id].payload`, key for key. Claim type is the fixture's `claim_type` when it has one; otherwise the value the previous plan used (surgical TOSP bands and `DAY_SURGERY` care: `DAY_SURGERY`; CDMP lines: `CDMP`; SOC lines: `SOC_OUTPATIENT`; acute GP: `ACUTE_GP`).
4. **Per-scenario definitions** (care = care setting; claim = claim type; the `Codes` column is what to put in `codes`; "cat" = a code the catalogue already holds; gross is the fixture's `payload.gross_sgd` and is NOT the sum of line fees, as for the existing S44 and S26):

| Id | Patient | Codes (type code, cat band/fee) | Claim | Care | Gross | Extras | Fixture status `F.expect.s` |
|---|---|---|---|---|---|---|---|
| S04 | SYN-P01 | CPT4 SA705B (4A) | DAY_SURGERY | DAY_SURGERY | 5500 | none | CLEARED |
| S05 | SYN-P01 | CPT4 SA701B (3A) | see 6.1 | INPATIENT | 6800 | none | CLEARED |
| S06 | SYN-P01 | CPT4 SA705B (4A) | DAY_SURGERY | DAY_SURGERY | 8900 | panel_specialist=true | CLEARED |
| S07 | SYN-P01 | CPT4 OSD-MSP-SKIN (MSP) | DAY_SURGERY | DAY_SURGERY | 1100 | none | ADVISORY |
| S09 | SYN-P03 | HCPCS OS-CDMP-CX | CDMP | OUTPATIENT | 135 | scheme=CDMP, cdmp_chronicity=COMPLEX | CLEARED |
| S11 | SYN-P03 | HCPCS OS-CDMP-CX + OS-LAB-CHR (135+285=420) | CDMP | OUTPATIENT | 420 | scheme=CDMP, cdmp_chronicity=COMPLEX | ADVISORY |
| S13 | SYN-P02 | HCPCS OS-XR-PLAIN | SOC_OUTPATIENT | OUTPATIENT | 85 | referral=POLYCLINIC, scan_type=PLAIN_XRAY | ADVISORY |
| S14 | SYN-P04 | HCPCS OS-SOC-FU | SOC_OUTPATIENT | OUTPATIENT | 240 | referral=POLYCLINIC | CLEARED |
| S15 | SYN-P04 | HCPCS OS-SOC-NEW | SOC_OUTPATIENT | OUTPATIENT | 210 | referral=POLYCLINIC, named_doctor=true | ADVISORY |
| S16 | SYN-P07 | HCPCS OS-SOC-NEW | SOC_OUTPATIENT | OUTPATIENT | 210 | referral=PRIVATE_GP_NON_CHAS | ADVISORY |
| S17 | SYN-P08 | HCPCS OS-GP-ACUTE | ACUTE_GP | OUTPATIENT | 65 | scheme=CDMP | ADVISORY |
| S19 | SYN-P01 | HCPCS OS-ACC-CONS | PERSONAL_ACCIDENT | OUTPATIENT | 480 | accident_flag=NON_WORKPLACE, days_since_accident=1 | CLEARED |
| S20 | SYN-P01 | HCPCS OS-ACC-CONS | PERSONAL_ACCIDENT | OUTPATIENT | 350 | accident_flag=NON_WORKPLACE, days_since_accident=10 | ADVISORY |
| S21 | SYN-P03 | CPT4 SA711B (3B), OSD-2B-UMBH (2B), in this order | DAY_SURGERY | DAY_SURGERY | 6500 | none | ADVISORY |
| S23 | SYN-P12 | CPT4 SA711B (3B) | WORK_INJURY | INPATIENT | 22000 | accident_flag=WORKPLACE, accident_status=CONFIRMED | CLEARED |
| S24 | SYN-P11 | HCPCS OS-SOC-FU | SOC_OUTPATIENT | OUTPATIENT | 240 | referral=POLYCLINIC | ADVISORY |
| S27 | SYN-P07 | CPT4 SA705B (4A) | DAY_SURGERY | DAY_SURGERY | 5500 | none | CLEARED |
| S28 | SYN-P03 | CPT4 OSD-2B-POLYP (2B), SA710B (1B), in this order | DAY_SURGERY | DAY_SURGERY | 4200 | none | ADVISORY |
| S29 | SYN-P05 | CPT4 OSD-1C-SCRCOL (1C) | DAY_SURGERY | DAY_SURGERY | 1600 | screening=true; encounterDate = `F.S29.payload.service_date` | ADVISORY |
| S30 | SYN-P13 | CPT4 SA804B (5B) | DAY_SURGERY | DAY_SURGERY | 22000 | none | ADVISORY |
| S32 | SYN-P14 | HCPCS OS-SPEC-CI | COB | OUTPATIENT | 5200 | service_class=SPECIALIST | CLEARED |
| S42 | SYN-P10 | CPT4 SA705B (4A) | DAY_SURGERY | DAY_SURGERY | 5500 | none | ADVISORY |
| S43 | SYN-P16 | HCPCS OS-WI-CONS | WORK_INJURY | OUTPATIENT | 380 | accident_ref=WICA-P16-SCALD | CLEARED |
| S45 | SYN-P01 | HCPCS OS-ACC-PROC | PERSONAL_ACCIDENT | OUTPATIENT | 11000 | accident_flag=NON_WORKPLACE, days_since_accident=1, accident_ref=PA-ACC-P01-S45, service_type=CONSULT; dated, see 5 | ADVISORY |
| S46 | SYN-P05 | HCPCS OS-ACC-PHYS | PERSONAL_ACCIDENT | OUTPATIENT | 1200 | accident_flag=NON_WORKPLACE, days_since_accident=0.5, accident_ref=PA-ACC-P05-S46, service_type=PHYSIO; dated, see 5 | CLEARED |
| S47 | SYN-P05 | HCPCS OS-ACC-CONS | PERSONAL_ACCIDENT | OUTPATIENT | 480 | accident_flag=NON_WORKPLACE, days_since_accident=2, accident_ref=PA-ACC-P05-S47, service_type=CONSULT | ADVISORY |
| S48 | SYN-P05 | HCPCS OS-ACC-PHYS | PERSONAL_ACCIDENT | OUTPATIENT | 2400 | accident_flag=NON_WORKPLACE, days_since_accident=0.5, accident_ref=PA-ACC-P05-S48, service_type=PHYSIO; dated, see 5 | ADVISORY |

   Status source: `F[id].expect.s`, which is the engine's own assertion and wins over the workbook text. The two differ on purpose for several rows (for example S05 and S22 are CLEARED in `F` but "Intercepted" in the workbook; S06 is CLEARED in `F` but a "Settlement Gate" in the workbook; S27 CLEARED vs "e-LOG Declined"). The final report must list each such difference as "workbook text vs engine fixture", not as a module defect. Existing 24 entries keep the `expected` of `capture/scenarios.json`.
5. **Dates.** OmniSyn keys a usage draw by patient, accident reference, service date and gross, and records seeded draws under its as-of date (`docs/omnisyn/walkthrough/README.md` and `M/docs/CLERK_PARITY.md`, "S36 and S44"). So any scenario that carries an accident reference with a draw, and S29 (the fixture carries `service_date`), needs the visit dated at the as-of date; the existing `encounterDate` mechanism (S36, S44) is reused with the as-of date from those entries. Initial set: S29 (mandatory), S45, S46, S48 (same family as S44; the live run decides, see criterion 9). The fill does not set the visit date, so the title must say "dated <as-of date>" as the existing S36 and S44 entries do.
6. **Docs**: `docs/omnisyn/walkthrough/README.md` ("Fill a scenario from the fee sheet", coverage table), `capture/coverage.json` (27 new phrases), `capture/render-readme.mjs` (one new allowed coverage phrase for "in the dropdown, checked live, not screenshotted"; the old "Same mechanism as ..., not captured" phrase stays for none of the 27 once they are live-checked). `node render-readme.mjs --check` must still exit 0. `M/docs/CLERK_PARITY.md` and `M/README.md`: where they say how many scenarios the dropdown offers or that others are "not captured", correct the count and keep S41 as G.
7. **Parity decision.** The walkthrough `capture/scenarios.json` is NOT extended: adding 27 `fee` steps means 54 new screenshots, a renumbering of every step reference and a full recapture. The 27 are dropdown-only entries. `DemoScenarioDataParityTest::dataFileListsNothingThatIsNotAFeeStep` and `perPatientListsEqualTheCaptureFileGroupedByPatient` therefore need a documented allowlist of the 27 ids (a constant in the test with a one-line reason), and a new data test checks the 27 against the table in section 2.4. Only the tester may change those tests. Rejected: adding capture steps (cost above, no extra assurance beyond the live run); a second mirror file under `capture/` (a copy of the data that nothing reads).

Rejected alternatives for the design as a whole: new JS defaults for blank fields (hides data; the earlier plan rejected it); a server-side derivation of claim type (changes requests); teaching the module back-office calls (out of scope, G/P by design).

## 3. Acceptance criteria

1. `vendor/bin/phpunit -c phpunit-isolated.xml --filter DemoScenario` exits 0, with the allowlist change in 2.7 and the table in the existing panel-values test extended.
2. `DemoScenarios::fromFile(M/data/demo_scenarios.json)` returns 51 scenarios and logs no "demo scenario dropped" (count read from the file, which the test compares to the number of ids in sections 1 and 2.4: 24 existing plus 27 new). No id is duplicated. S41 is not in the file.
3. For each of the 27 new ids, the file's patient, code list (type and code, in order), claim type, care setting, gross, extras and encounter date equal the row in 2.4 exactly. For CPT4 lines, the TOSP band of each code in `tosp.json` (the `short` field) equals, in order, `tosp_codes` of the fixture: S04 `4A`; S05 `3A`; S06 `4A`; S07 `MSP`; S21 `3B,2B`; S23 `3B`; S27 `4A`; S28 `2B,1B`; S29 `1C`; S30 `5B`; S42 `4A`. For HCPCS and ICD10 lines the code exists in `services.json` or `icd10.json`. Every extra key and value is accepted by `ClerkFieldCatalog::parseText`.
4. S11 gross equals the sum of its two HCPCS line fees in `services.json`.
5. Claim type is a `ResultPresenter::CLAIM_TYPES` value for every scenario except those on one list in the data test (initially S18 only; 6.1 may add S05). Care setting is a `CARE_SETTINGS` value and gross a positive number for every scenario. Entries S05 and S23 use care setting `INPATIENT`.
6. Jest (`npx jest tests/js`) passes and includes: a scenario with care setting INPATIENT fills the care setting select in place and after the reload; a scenario with a decimal extra (`days_since_accident` `0.5`) fills it as typed; choosing S23 (claim type WORK_INJURY) shows and fills the accident group; a scenario with `encounterDate` still does not set the visit date.
7. `cd docs/omnisyn/walkthrough/capture && node render-readme.mjs --check` exits 0. The coverage table in the README has a row for each id... (the table lists the CLERK_PARITY.md ids; S41 reads "Gap by design, step 20"; each of the 27 new ids reads with the new phrase). The "Fill a scenario" section states the dropdown offers every scenario except S41, and that the claim type may be empty only for the ids on the data-test list.
8. Live, fresh throwaway stacks (AGENTS.md recipe: own project names and ports, empty volumes, key in an env file outside the repo, `localhost` bridge, everything torn down afterwards). The orchestrator drives the real fee sheet as `demo_clerk`, one fresh encounter per patient per day, as `tmp/orch/drive-all.mjs` does, and for every entry of the file (not S41, not UNPRICED unless an admin makes `SITE-LOCAL-1`) records: toolbar claim type, care setting, gross, extras and oncology rows equal the data; the code lines are present; the status after Check equals the "Fixture status" column of 2.4 (or the capture `expected` for the existing 24). The raw rows go in the PR description and `tmp/`, not into `docs/`. Run order and encounters:
   - One chain (one encounter) per patient. P01 chain: S01, S02, S03, S04, S05, S06, S07, S19, S20, ERR-18, S22, S26. P01 dated chain, a second encounter dated at the as-of date: S44, S45. P03: S11 first, then S09, S10, S25, S21, S28 (see 6.3). P04: ERR-15, S14, S15. P05 dated chain: S29, S46, S48; P05 undated chain: S12, S47. P06: S18, S34, S35, S37 to S40, plus S36 in a dated encounter. P07: S16, S27. P14: S31, S32, ERR-25. One-entry patients: P02 S13, P08 S17, P09 S08, P10 S42, P11 S24, P12 S23, P13 S30, P15 S33, P16 S43.
   - Pass condition: no row differs. A row that differs is listed with the observed status, the expected status, the request body the module sent (from the audit or outbox) and the fixture payload, and classified as one of: module mapping gap (data fixable), seed or OmniSyn state difference, workbook-versus-engine difference. A data-fixable difference goes back to the engineer as a finding; expected values are never edited.
9. If a dated and an undated visit give different answers for S45, S46 or S48, the dated one that matches the fixture is the entry; if the undated one matches, `encounterDate` is removed from the entry. The deciding rows are recorded in the report.
10. Gates: `phpcs`, `phpstan`, `rector --dry-run`, `codespell` clean on changed files (expected: no PHP changed); `npm run check:lane -- --role engineer --base <round start sha>` and `--role tester` pass.

## 4. File ownership

**Engineer** (data and docs only): `M/data/demo_scenarios.json`; `docs/omnisyn/walkthrough/README.md`; `docs/omnisyn/walkthrough/capture/coverage.json`; `docs/omnisyn/walkthrough/capture/render-readme.mjs` (the phrase list only); `M/docs/CLERK_PARITY.md`, `M/README.md` (counts and wording). No `src/**`, `templates/**`, `public/**`, `tests/**`. Must not read `tests/**/acceptance/`.

**Tester** (`tests/**` only): `tests/Tests/Isolated/Modules/OmniSyn/Acceptance/DemoScenarioDataParityTest.php` (allowlist), `tests/Tests/Isolated/Modules/OmniSyn/Demo/DemoScenarioPanelValuesTest.php` (its `TABLE` is asserted equal in size to the data file, so it must grow to 51), `DemoScenarioLabelTest.php`, a new data test for 2.4, `tests/js/omnisyn-fee-sheet-demo.test.js` and new Jest checks, and a live driver under `tests/Tests/Isolated/Modules/OmniSyn/acceptance/` if one is wanted. Tests are written from section 3, without the engineer's report.

**Orchestrator**: the live run (criterion 8), the lane checks, commits.

**Off limits to the engineer**: `expected` blocks and `panel` of the existing 24 entries in `capture/scenarios.json` and `data/demo_scenarios.json`, `AGENTS.md`, `CLAUDE.md`, `.claude/**`, `.github/**`, `phpunit*.xml`, `jest.config.js`, `.phpstan/**`, any `*Test.php`.

## 5. Invariants at risk

- Compliance-governed output: none touched; the request body is the module's existing body.
- Core must not name module classes: no PHP changes.
- Clinical data and ACL: demo data is synthetic; `SYN-Pxx` tokens only; no NRIC or name-like values. New tokens (`PA-ACC-P01-S45`, `PA-ACC-P05-S46` to `S48`, `WICA-P16-SCALD`) are exactly those the fixture uses and must pass `ClerkFieldCatalog::tokenAllowed` (criterion 3 checks it through `parseText`).
- Weakening of tests: the engineer cannot touch tests; the lane check catches it.
- Secrets: the OmniSyn integration key stays in an env file outside the repo and is never printed.

## 6. Risks and open questions

1. **S05 claim type (user decision).** Fixture S05 has care setting INPATIENT and no claim type. `DAY_SURGERY` as claim type contradicts an inpatient stay, and S18 showed that a claim type can change the answer. Default: try `DAY_SURGERY`; if the live answer is not CLEARED, leave claim type empty (as S18), add S05 to the data-test list, and say so in the title and the README. Decide whether an empty claim type is acceptable for S05.
2. **Claim type changes answers.** The same effect as S18 may hit any new row; the live run decides. A fix is only ever "leave the claim type empty and document it", never a change of the expected status.
3. **Order dependence.** CDMP usage (S09, S10, S11) and the shared PA policy (S19, S20, S44 to S48) may draw from balances that persist between checks, so the answer can depend on the order. The chain order in criterion 8 is a first guess. If a row diverges only because of order, rerun that scenario alone on fresh stacks and report both.
4. **Gross is not the line total** for most new rows (for example S45 11000 against one 9000 line), as for the existing S44 and S26. Gross comes from the fixture because the expected outcome depends on it.
5. **S31** sends no drug name or cancer type (module limit already recorded); unchanged.
6. **Blocked pieces.** S41 (identity, by design). Workbook variants that need another patient state (S02 at age 56, S04 tenure 60 days, S17 for SYN-P02, S31b, S32b, S33b to d). S22 and S26: the e-LOG request and variance steps stay in OmniSyn; only the fee-sheet check is tested. S34 to S40: the CONFIRM_ACCIDENT or ruling answer stays on OmniSyn Screen 6. No scenario is blocked by a missing catalogue code: every code in 2.4 is already in `tosp.json` or `services.json`.
7. **Workbook versus engine.** The workbook's expected text and the engine fixture disagree for some rows (see 2.4). The user asked for the workbook's 48; this plan tests against the engine fixture, because that is what OmniSyn actually answers. The user should confirm that reading.
8. **Age drift.** The seed ages (`DemoPatients::AGES`) drift on birthdays; "Reset demo" repairs them. A fresh stack makes this a non-issue for the run.
9. **Cost.** 27 new entries plus a live run of about 50 checks on two fresh stacks; the run cannot be repeated on the same stacks (usage persists), so a failed run means rebuilding both stacks.
