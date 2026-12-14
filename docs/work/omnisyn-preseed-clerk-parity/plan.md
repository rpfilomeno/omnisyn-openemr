# Plan: pre-seed OpenEMR to match the OmniSyn demo, and prove clerk-screen parity through the fee sheet

Branch: rpfilomeno/feat-omnisyn-preseed-openemr. Module: `interface/modules/custom_modules/oe-module-omnisyn` (called "the module"). Reference (read-only): `/home/ubuntu/workspace/omnisyn-poc` (called "the reference").

## 1. Goal and non-goals

**Goal.** (a) Extend the module's demo seed so OpenEMR holds one synthetic patient for every patient the OmniSyn demo database holds, with the same token, age and residency, so a clerk who opens a fee sheet for that patient reaches the same OmniSyn history. (b) Establish, with evidence, which clerk-screen scenarios can be re-done from the OpenEMR fee sheet through the module and which cannot, and why. The result is a parity matrix in the module docs plus a live-API runner that checks the "can" half against the real OmniSyn API with exactly the body the module's mapper builds.

**Non-goals.** No change to what the module sends (`BodyAllowList`, `FeeSheetMapper` behaviour, `PatientAttributeMapper`) and no new clerk pass-through fields: that closes the gaps and is a product decision (section 6, Q1). No seeding of encounters, billing lines or diagnoses. No schema or `sql/` change. No edit to the reference repo. No real or identity-bearing data. The module still never resolves tasks or sends decisions.

## 2. Findings that drive the design

Sources: `apps/web/src/screens`, `docs/handover/*`, `packages/engine/test/fixtures/scenarios_43.json`, `packages/db/sql/seed.sql`, `apps/api/src/routes/integration.ts`, and the module's `docs/MAPPING.md`, `FeeSheetMapper.php`, `PatientAttributeMapper.php`, `DemoPatients.php`, `DemoSeeder.php`, `DemoResetService.php`.

1. **Clerk screens.** Screen 1 (provider/counter assurance: nine claim forms, waterfall, e-LOG deposit card), Screen 6 (work queue: tasks a human answers, e.g. CONFIRM_ACCIDENT) and Screen 8 (OpenEMR plugin simulator: 19 presets, patient-attribute editor, Re-check, Replay, outage control). Screens 2, 3, 4, 5, 7 are registry, audit, claims-engine, insurer-ops and payer-desk views and are out of scope. Screen 8 is the one that mirrors what the module renders.
2. **What the module can send.** Validate body: `patient_token` (via token override), `tosp_codes` (fee-sheet lines of the configured code type, in line order), `service_date` (encounter date), `primary_diagnosis` (exactly one ICD line), `facility_id`, `encounter_ref`, and the three clerk panel fields `claim_type`, `care_setting`, `gross_sgd`. Patient PUT: `age` and `residency` only. Every other contract key is "sent as omitted" (`docs/MAPPING.md`).
3. **OmniSyn keeps the history.** The patient PUT is a partial upsert (`integration.ts`: only supplied columns are updated). Tiers, policies, MediSave, guardian limit, WICA accidents, PA usage, episodes and e-LOG requests live only in OmniSyn, keyed by `SYN-Pxx`. So token alignment is enough to inherit the history; OpenEMR must hold only a patient with a matching token, age and residency.
4. **Seed gap.** The module seeds 7 of the reference's 16 patients (P01, P03, P06, P07, P09, P10, P13). The fixtures use also P02, P04, P05, P08, P11, P12, P14, P15, P16 (P11 and P02 appear only via presets or the demo set; P14, P15, P16 for ONCOLOGY, COB, PRE_POST, WORK_INJURY-with-subsidy). Residency map defaults only cover SC and PR, so a seeded EP (P08) or MDW (P12) patient would hit `ResidencyUnmapped` and make no call.
5. **Code gap.** The seed has CPT4 `1B 2B 2C 3A 3B 4A 5A 5B MSP`. The fixtures and presets also use `1C` (S29) and `7C` (UNPRICED preset, a band with no cap on purpose).
6. **Age drift.** The seeder sets DOB so age equals the catalogue age on the day of creation. The module then PUTs the computed age into the shared OmniSyn patient. After the birthday the PUT silently changes a shared demo patient (for example the under-50 screening gate). Setting the birthday to today is already the longest hold (365 days); this is documented, and "Reset demo" is the repair.
7. **Possible defect to verify, not assume.** `FeeSheetMapper::CLAIM_TYPES` and `ResultPresenter::CLAIM_TYPES` list `SOC`, which the reference `CLAIM_TYPES` enum (`packages/contracts/src/codes.ts`) does not (it has `SOC_OUTPATIENT`). If the panel offers `SOC` the live API should answer 422. The runner checks this (AC 14); a fix is only planned if it is confirmed.

## 3. Design

### 3.1 Seed extension (module `Provision/`)
- `DemoPatients` stays the single catalogue used by `DemoSeeder`, `DemoResetService` (purge selection by pubpid, first name, last name, then reseed) and the purger, so extending it extends seed and reset together. Grow `AGES` and `RESIDENCY_EXCEPTIONS` to all 16 suffixes `P01..P16`. Age and residency per patient come from the reference `packages/db/sql/seed.sql` (`ops.patient` rows and the later inserts); the engineer copies them and the tester's fixture (AC 1) is the check. Same shape as today: pubpid `SYN-Pxx`, first name `Synthetic`, last name `Pxx`.
- Residency text for each reference residency code (SC, PR, EP, MDW) is defined once in `DemoPatients` (existing `Singaporean`, `Permanent Resident`; add one text each for EP and MDW). `DemoSeeder` merges these into the stored `residency_map` additively, exactly as it already merges token overrides: add an entry only when its key is absent, never replace an admin entry, one settings save, `Outcome::Applied` or `AlreadyPresent`. Reason: otherwise EP and MDW patients silently make no call.
- `CODES` becomes the union of every `tosp_codes` value in the reference fixtures plus the UNPRICED preset code (`1C`, `7C` added). Insert-if-missing as today.
- Token overrides: unchanged rule (add where the pid has no override and the token is used by no other pid), but each skipped token is now reported as its own report entry `token_override.<pubpid>` with `Outcome::Skipped` instead of being dropped silently (AGENTS.md: tell the user when seed data is skipped).
- Everything stays behind `OMNISYN_SEED_DEMO=1` (exact match, existing gate) and the existing "never modify an existing patient" rule; re-running only adds missing patients, codes, overrides and map entries.
- `DemoResetService` needs no logic change: it iterates `DemoPatients::all()` and throws if any is not recreated. It must still refuse before writing on the same conditions. Reset result counts and the README sentence "the seven patients" become the catalogue size.
- Docs: new `docs/CLERK_PARITY.md` (the matrix in 3.3, rendered from this plan, with the gap reasons) and README edits (seed paragraph, reset paragraph, "Demo scenarios" table points to the matrix).
- Rejected alternatives: seeding encounters, billing lines and ICD diagnoses (writes clinical rows through many tables, widens the reset purge risk, and the clerk creates the encounter in the demo anyway); a second catalogue for the extra patients (two lists drift, the reset would miss one); having the module PUT extra attributes to make seeded OpenEMR rows "carry" the OmniSyn tiers (breaks the "never invent" rule and PHI minimisation); a generated PHP catalogue read from the reference repo at runtime (the reference is not present on a deployment).

### 3.2 Live-API scenario runner (tester-owned, no PHP needed)
A Node script under the tester's `acceptance/parity/` directory. For each reference scenario it builds the request the module would build from the OpenEMR record (section 3.3, "sendable" set, plus a `facility_id` and `encounter_ref` of the module's token shapes and `service_date` = today) and posts it to `${OMNISYN_BASE_URL}/integration/v1/claims/validate` with a fresh `Idempotency-Key` and an HS256 acting-user token for role CLINIC_CLERK minted the way `src/Auth/TokenMinter.php` does (claims and lifetime copied from that file; id from `OMNISYN_INTEGRATION_ID`, secret from `OMNISYN_INTEGRATION_KEY`). It also sends the patient PUT body the mapper would build (age, residency) for each of the 16 tokens. Reads env only; never prints, logs or writes the key or a minted token. Output: a JSON report in `tmp/` (git-ignored) with, per scenario: planned class, sent body keys, actual `status`, `err_codes`, settlement figures, `diverges_from_fixture`.

### 3.3 Parity matrix (clerk scenario to OmniSyn record to OpenEMR record)
Sendable set S = {patient_token, tosp_codes, service_date, primary_diagnosis, facility_id, encounter_ref, claim_type, care_setting, gross_sgd}. Class **R** (reproducible): the fixture payload minus ignorable extras is inside S, so the OpenEMR clerk can reproduce the result. **P** (partial): the payload needs one or two keys outside S; the module can send a degraded claim, so the status or amounts may differ; the live run measures how. **G** (gap): the scenario's point depends on keys the module never sends, or on an action done outside the fee sheet.

OpenEMR record for every R and P row: patient `SYN-Pxx` from the seed (token via override, age from DOB, residency from the residency field); a new encounter; fee-sheet lines of code type CPT4 for the listed codes, in the listed order; panel `care_setting`, `gross_sgd`, and `claim_type` where listed; no payer or insurance row is created (OmniSyn holds the policy history by token; OpenEMR holds no insurance in this demo).

| Scenario (clerk screen) | OmniSyn record | OpenEMR record: lines, panel | Expected (fixture) | Class |
|---|---|---|---|---|
| S01 clean day surgery (S8 preset, S1) | SYN-P01 | 1B; DAY_SURGERY; gross per fixture | CLEARED | R |
| S03 unbundling, 2 corrections (S8 preset) | SYN-P01 | 2C then 3A; DAY_SURGERY | ADVISORY, ERR-01 ERR-17 | R |
| S04, S06 | SYN-P01 | 4A; DAY_SURGERY (S06 also needs `panel_specialist`) | CLEARED | S04 R, S06 P |
| S05 inpatient 3A | SYN-P01 | 3A; INPATIENT | CLEARED | R |
| S07 MSP over-code | SYN-P01 | MSP; DAY_SURGERY | ADVISORY, ERR-05 | R |
| S08 minor, no guardian (S8 preset, demo moment 1) | SYN-P09 (age 7) | 3B; DAY_SURGERY | BLOCKED, ERR-14 | R for the block, G for the fix (guardian limit is a patient attribute the module never syncs) |
| S18 statutory override (S8 preset) | SYN-P06 | 5A; DAY_SURGERY | STATUTORY_OVERRIDE, ERR-09 | R |
| S21, S28 tiered cap | SYN-P03 | 3B,2B / 2B,1B (order as fixture); DAY_SURGERY | ADVISORY | R |
| S22, S26 claim part | SYN-P01 | 2B / 3B; DAY_SURGERY | CLEARED | R (the e-LOG request/variance step is created in OmniSyn, not on the fee sheet: G) |
| S27 | SYN-P07 (PR) | 4A; DAY_SURGERY | CLEARED | R |
| S30 ambulatory 5B (S8 preset) | SYN-P13 | 5B; DAY_SURGERY | ADVISORY | R |
| S42 waiting period | SYN-P10 | 4A; DAY_SURGERY | ADVISORY, ERR-07 | R |
| UNPRICED preset | SYN-P01 | 7C; gross per preset | UNPRICED | R |
| REPLAY preset (same key twice) | SYN-P01 | as S01; same Idempotency-Key | first response replayed | R in the runner (module reuses the key only for outbox retries, not on a clerk Replay button: G for the button) |
| S02, ERR-03 screening under 50 (S8 demo moment 2) | SYN-P01 | 2C | BLOCKED, ERR-03 | G: `screening`, `symptom_code` never sent; the same lines clear |
| S29 repeat screening | SYN-P05 | 1C; service date | ADVISORY, ERR-35 | G: `screening` |
| S25 exclusion | SYN-P03 | 4A | ADVISORY | G: `exclusion` / `exclusion_active` |
| S23 MDW work injury | SYN-P12 (MDW) | 3B; INPATIENT; WORK_INJURY | CLEARED | P: `accident_flag`, `accident_status` |
| S09, S10, S11 CDMP | SYN-P03 | claim_type CDMP; gross | CLEARED / ADVISORY | P: `scheme`, `cdmp_chronicity`, `at_enrolled_clinic` |
| S12, S13, S14, S15, S16, S24 SOC outpatient; ERR-15 | SYN-P05, P02, P04, P04, P07, P11 | claim_type SOC_OUTPATIENT; gross | CLEARED / ADVISORY (ERR-06, ERR-36) | P: `referral`, `scan_type`, `service`, `named_doctor` |
| S17 acute GP | SYN-P08 (EP) | claim_type ACUTE_GP; gross | ADVISORY, ERR-04 | P: `scheme` |
| S19, S20, S44 to S48 personal accident | SYN-P01, P05 | claim_type PERSONAL_ACCIDENT; gross | CLEARED / ADVISORY (ERR-34, ERR-37) | G: `accident_flag`, `days_since_accident`, `accident_ref`, `service_type` |
| S31 oncology | SYN-P14 | claim_type ONCOLOGY | ADVISORY | G: `line_items` (module never sends amounts) |
| S32 COB, ERR-25 | SYN-P14 | claim_type COB; gross | CLEARED / BLOCKED ERR-25 | P / G: `service_class`, `other_payer_paid_sgd` |
| S33 pre/post-op | SYN-P15 | claim_type PRE_POST; one ICD line; gross; service date | CLEARED | P: `admission_token` |
| S34, S35, S36, S37, S38, S39, S40, S43, ERR-27 | SYN-P06, P16 | claim_type WORK_INJURY; gross | BLOCKED ERR-27 / CLEARED / ADVISORY / REFERRED | G: `accident_ref`, `accident_status`; and the human answer is given on OmniSyn Screen 6 (the module is read-only on tasks) |
| ERR-18 over e-LOG estimate | SYN-P01 | 2B | BLOCKED | G: `approved_log_sgd` |
| S41, ERR-28 identity in payload | SYN-P06 | n/a | HTTP 422 | G by design: `BodyAllowList` and the PHI guard make this impossible from OpenEMR; proven as a negative |
| Screen 8 patient editor (ten attributes) | any | n/a | n/a | G: only `age` and `residency` are synced from OpenEMR |
| Screen 8 outage and "Not checked" list | n/a | unreachable base URL | NOT_CHECKED, event queued and retried | R (already covered by `OmniSynFailOpenLiveTest`) |

Seed patient list (all from the reference `seed.sql`): P01 38 SC, P02 32 SC, P03 56 SC, P04 78 SC, P05 68 SC, P06 29 SC, P07 44 PR, P08 41 EP, P09 7 SC, P10 35 SC, P11 72 SC, P12 31 MDW, P13 58 SC, P14 61 SC, P15 44 SC, P16 34 SC. The tester's fixture is the authority if they disagree.

## 4. Acceptance criteria

Unit-level criteria run in the isolated suite (no DB) unless stated; DB-backed ones run later in CI.

**Seed (engineer unit tests plus tester tests)**
1. `DemoPatients::all()` returns exactly 16 entries, pubpids `SYN-P01`..`SYN-P16` once each, first name `Synthetic`, last name equal to the suffix; each age and residency code (after the residency map) equals the row in the tester's reference fixture (copied from `seed.sql`).
2. `DemoPatients::CODES` equals the set of codes appearing in any `tosp_codes` of the reference fixtures plus the UNPRICED preset code (fixture-derived, no hand list in the test).
3. A seed run with `OMNISYN_SEED_DEMO=1` on an empty site creates 16 patients whose DOB makes `AgeCalculator` return the catalogue age at the clock's today, writes 16 pid-to-`SYN-Pxx` overrides, and every catalogue code. A second run changes nothing and reports `AlreadyPresent` for every item.
4. After seeding, the stored residency map resolves every catalogue residency text to its code; an admin-set entry for the same key is left unchanged; a run with the map already complete does not write settings.
5. For each of the 16 seeded patients `PatientAttributeMapper::map` returns a body (not a setup issue) equal to `{age, residency}` with the catalogue values.
6. With `OMNISYN_SEED_DEMO` unset, `0`, `true` or padded, provisioning creates no patient, code, override or map entry (existing behaviour, kept).
7. A pid that already holds an override, or a token already used by another pid, yields a `token_override.<pubpid>` report entry `Skipped` and no override change.
8. Reset (fake store and DB-backed): deletes all 16 matching patients and their rows, recreates 16, reports 16 deleted and 16 created, removes only demo overrides, and still refuses before writing when a catalogue pubpid belongs to a non-demo patient. A real patient with pubpid `SYN-P02` but another name is neither deleted nor overwritten.
9. A repo grep of the module `src/` finds no second list of `SYN-P` pubpids outside `DemoPatients`.

**Parity (tester-owned)**
10. Offline mapping test: for every class R scenario in the fixture, building an OpenEMR snapshot (seeded pid, CPT4 lines in fixture order, panel values) through `FeeSheetMapper` gives a body whose `patient_token`, `tosp_codes` (same order), `claim_type`, `care_setting` and `gross_sgd` equal the fixture payload, and whose only other keys are `encounter_ref`, `facility_id` and `service_date`.
11. Offline gap test: for every class G and P scenario, the mapper cannot produce at least one payload key the fixture requires (the listed missing keys), whatever the snapshot holds. If a future change makes a gap key sendable the test names the scenario so the matrix gets updated.
12. `docs/CLERK_PARITY.md` has one row per fixture scenario id and per Screen 8 preset id (every id in the reference fixture and presets file appears exactly once), a class in {R, P, G}, and for every P and G row the list of missing keys and the reason. A test parses it against the fixture.
13. Live runner (`node <runner>`; needs `OMNISYN_BASE_URL`, `OMNISYN_INTEGRATION_ID`, `OMNISYN_INTEGRATION_KEY` in the environment): exit code 0 only when every class R scenario returns HTTP 200 with `status` equal to the fixture `expect.s`, `err_codes` containing the fixture `err` codes, and, where the fixture has `total`/`corp`/`ip`/`msv`/`cash`, equal settlement figures; exit 1 on any R mismatch (the report names scenario, expected, actual); exit 2 when a variable is missing (no network call). All 16 patient PUTs answer 200 (a 201 means the token was absent in OmniSyn and is listed as a finding).
14. The runner posts each contract `claim_type` value, and the extra `SOC` the module offers, once with a minimal body; `SOC` is reported as accepted or refused, and the report states it. P and G scenarios are only run with `--include-degraded` (default off, section 5); their report rows give actual status and `diverges_from_fixture`. A G row that does not diverge is listed as an "upgrade candidate", not a failure.
15. The runner output (stdout, stderr and the report file) contains no byte sequence equal to the integration key value or to any minted token. A tester check runs the runner with a dummy key against a local stub and greps all output.
16. S41 negative: sending the raw S41 payload yields HTTP 422 with ERR-28 (control for the guardrail); and an offline test shows `FeeSheetMapper` and `BodyAllowList` cannot emit `patient_name` or `nric`.

**Gates (orchestrator, not runnable here, see section 7)**
17. `openemr-cmd phpstan` shows no new baseline entry; `psr12-report`, `rector-dry-run`, `php-parserror`, `codespell`, `phpunit-isolated`, and the DB suites (`unit-test`, `services-test`) are green after the tester has updated tests that assert the old catalogue size.
18. `git diff` contains no value of the integration key, no `.env`, and `npm run check:lane` passes for planner, engineer and tester.

## 5. File ownership

**Engineer (may edit)**: under `interface/modules/custom_modules/oe-module-omnisyn/`: `src/Provision/DemoPatients.php`, `DemoSeeder.php`, and only if needed `DemoPatient.php`, `DemoResetService.php` (counts and wording only), `ProvisionReport`/`Step` additions for the new report entries; `README.md`; new `docs/CLERK_PARITY.md`. Only if AC 14 confirms the `SOC` defect: `src/Mapping/FeeSheetMapper.php` and `src/Web/ResultPresenter.php` list constants. New unit tests only as new files under `tests/Tests/Isolated/Modules/OmniSyn/Seed/`. The engineer may not read `tests/**/acceptance/**`.
**Engineer (must not edit)**: any existing test, fixture or evaluator config; `BodyAllowList`, `PatientAttributeMapper`, mapping behaviour; `table.sql`, `cleanup.sql`, `version.php`, `sql/**`; `docs/omnisyn/openapi.json`; the reference repo; `.claude/**`, `AGENTS.md`, `CLAUDE.md`, `docs/work/**`.
**Tester (may edit)**: `tests/**` only, including updating existing tests that assert 7 patients or 9 codes (list found by grep for `SYN-P`, `CODES`, "seven" in `tests/Tests/**/OmniSyn/**`), the fixture `tests/Tests/Isolated/Modules/OmniSyn/acceptance/parity/reference.json` (scenarios, expectations, patient age and residency copied read-only from the reference), and the runner under `.../acceptance/parity/`. Reports go to `tmp/` (ignored), not committed.
**Tester (must not edit)**: product source, module docs, the reference repo.
**Planner**: `docs/work/omnisyn-preseed-clerk-parity/plan.md` only.

## 6. Invariants at risk and guards

- Clinical data writes: synthetic patients only, gated by the exact `OMNISYN_SEED_DEMO=1`; guard: AC 6; no encounter, billing or ACL rows are created. Skipped seed items are reported (AC 7).
- Audit events inside a transaction: reset already writes `demo-reset` after commit; the change adds no event. Guard: AC 8 (existing reset tests stay).
- PHI minimisation: nothing new is sent; names are `Synthetic`/`Pxx`; guard: AC 16 and existing `PhiGuard*` tests.
- Strict typing, PHPStan level 10, no baseline growth, DI, no `$_GET` or `filter_input`, clock injected (seeder already takes `ClockInterface`): AC 17.
- Settings writes (residency map) go through the existing `SettingsRepositoryInterface`; no new SQL; if any SQL is added it uses `QueryUtils` and a nowdoc.
- Core/module boundary: all code stays inside the module; nothing under `src/`, `library/`, `interface/` outside `interface/modules/` names a module class.
- Reset refusal semantics (pubpid conflict, unsupported forms) must not weaken: AC 8.
- Secrets: the key never enters a file, log, argument list or report: AC 15, 18.

## 7. Risks, open questions, and what cannot be verified here

**Open questions for the user (not decided by this plan)**
- Q1. The module cannot reproduce most scenarios (all personal-accident, work-injury, oncology, screening, CDMP and referral rows) because it never sends those keys. Closing that means adding clerk pass-through fields to the toolbar and the allow-listed mapper, which widens the PHI surface and needs its own plan. Do you want a second phase for it, and for which scenario groups?
- Q2. The live runner calls the shared OmniSyn demo API with the real integration key. Validate calls write audit rows and the R set is cap-free, but `--include-degraded` (work-injury, S34) can create HITL tasks and draw usage. Is it acceptable to run only the R set by default, and who approves `--include-degraded`?
- Q3. Should "pre-seed OpenEMR records" also mean ready-made encounters with fee-sheet lines? Recommended no (see 3.1); this plan seeds patients and codes only.
- Q4. Residency display texts for EP and MDW are new strings the demo shows in the chart; confirm wording.
- Q5. Confirm the OmniSyn demo database holds all 16 tokens; the runner's PUT status (201) reveals any missing one, and it cannot be fixed from the OpenEMR side.

**Risks**
- R-class status is tentative until the live run: the module always adds `service_date` (today), `facility_id` and `encounter_ref`, which the fixtures do not carry; date-dependent rules (tenure, rule year, windows) may change a result. A mismatch moves the scenario to P and the matrix is corrected from the report.
- Age drift (finding 6) can alter shared OmniSyn state a year after seeding; documented, repaired by Reset demo.
- Existing tests that assert 7 patients, 9 codes or the `token_overrides` report key will fail until the tester updates them; this is expected, not an engineer defect, and the engineer must report rather than edit them.
- Mapper claim-type constants may include a value the contract rejects (finding 7).

**Cannot verify on this host (no PHP, no docker)**
- All PHP gates: PHPStan, phpcs, rector, `php -l`, codespell on PHP, PHPUnit isolated and DB-backed suites, the seed and reset against a real OpenEMR database, the fee-sheet UI, Twig rendering, real `AgeCalculator` output.
- The residency-map merge against the stored settings row, and the ACL/role resolution of the demo users.
- The matrix cells for P and G rows are static analysis of the sendable set until a runner pass on a machine with Node and network; a runner pass with the live key can be done here only if Node is installed (not checked by the planner, which has no shell). The planner did not call the live API.
- That the module's PUT of `age`/`residency` leaves every other OmniSyn attribute untouched in the live database (read from `integration.ts`, not exercised).
