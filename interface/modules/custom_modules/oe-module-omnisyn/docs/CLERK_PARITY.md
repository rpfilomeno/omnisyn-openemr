# Clerk parity: OmniSyn demo scenarios against the OpenEMR fee sheet

This matrix says which clerk-screen scenarios of the OmniSyn demo (screens 1, 6 and 8 of the reference app, and the 48 engine scenarios) a clerk can do again from the OpenEMR fee sheet through this module, and which not.

What the module sends (see `MAPPING.md`): `patient_token` (token override), `tosp_codes` (fee-sheet lines of the configured code type, in line order), `service_date`, `primary_diagnosis`, `facility_id`, `encounter_ref`, and the panel fields `claim_type`, `care_setting` and `gross_sgd` (typed value first; a rejected typed value sends nothing; else, when blank, the sum of the posted line fees except for oncology and CDL, `0` if all prices are empty on counted lines, and nothing if there is no such line or the sum overflows). The patient sync sends `age` and `residency` only. Phase 2 added 22 optional clerk fields, entered in the "More OmniSyn fields" part of the OmniSyn panel and sent as typed after validation, with numbers normalised (an empty or invalid entry is omitted): `screening`, `exclusion`, `panel_specialist`, `named_doctor`, `at_enrolled_clinic`, `approved_log_sgd`, `scheme`, `cdmp_chronicity`, `referral`, `service`, `scan_type`, `accident_flag`, `accident_status`, `accident_ref`, `days_since_accident`, `service_type`, `mc_days`, `light_duty_days`, `service_class`, `other_payer_paid_sgd`, `admission_token` and `line_items` (oncology rows only). The deferred and refused keys stay omitted: every other key of the OmniSyn contract is sent as omitted, including the identity keys (`patient_name`, `nric`), which the PHI guard refuses by design.

OmniSyn keeps the history (tier, policy, MediSave, guardian limit, accidents, usage, e-LOG), keyed by the token `SYN-Pxx`. The demo seed (`OMNISYN_SEED_DEMO=1`) creates the 16 patients `SYN-P01` to `SYN-P16` with the OmniSyn age and residency, so a clerk who opens the fee sheet of one of them reaches the same history. No encounter, billing line or diagnosis is seeded: the clerk creates them.

Classes:

- **R** (reproducible): the payload is inside the sent keys, so the clerk gets the same result.
- **P** (partial): the fee-sheet check is reproduced or has a recorded live divergence, but part of the scenario cannot happen in OpenEMR or diverges live.
- **G** (gap): the scenario depends on keys the module never sends, or on an action outside the fee sheet.

The classes come from the sendable keys against each reference payload, plus live runs on 2026-12-14. A row is R when the module's own parser and mapper body (or, for rows that need no pass-through keys, the fixture payload) matched the recorded expectation (status, error codes, settlement) live. The live runs built the bodies by calling the parser and mapper directly, not through the controller, the browser or the JavaScript. The rows that need pass-through keys had their bodies built by the module's parser and mapper in the live phase 2 run; the legacy R rows (which need none) used the fixture payloads. ERR-15 is R because the module result is BLOCKED ERR-15; there is no recorded fixture expectation for it. The identity guard was simplified afterwards (rules (e) and (f) removed as subsumed by (j) and (i); that the behaviour is unchanged is argued by subsumption in MAPPING.md, and the unchanged live result below confirms it), and on 2026-12-14 the module-built live pass was re-run against the live OmniSyn API (recorded in `evidence/clerk-parity-live-2026-12-14.json`) (bodies built by the module's own parser and mapper, demo usage rows cleared first, runner `--include-degraded --via-module`): 36 MODULE-MATCH, 3 recorded divergences (S33, ERR-25, UNPRICED), S41 and ERR-28 not sent, 0 failures. Of the 57 rows, 41 are R, 14 are P (S33, ERR-25 and UNPRICED with a recorded live divergence, and eleven with a step that happens outside OpenEMR) and 2 are G by design (S41, ERR-28).

R rows with limits:

- S08 and ERR-14: the guardian limit and signature are not synced.
- S31: drug name and cancer type are not sent.

P because a step happens outside OpenEMR: REPLAY (no Replay button), S22 and S26 (the e-LOG request and variance steps are done in OmniSyn), and S34 to S40 and ERR-27 (the CONFIRM_ACCIDENT or ruling answer is given on OmniSyn Screen 6). In these rows the fee-sheet check itself is reproduced.

S33: closed. It diverged on 2026-12-14 because of OmniSyn, and matches since OmniSyn PR #27 (https://github.com/OmnisynSG/omnisyn-poc/pull/27, fixing https://github.com/OmnisynSG/omnisyn-poc/issues/26); see "Status after the 2026-12-15 walkthrough" below. No open divergence remains.

## Live evidence (2026-12-14)

- Before phase 2, with the module's then sendable keys only, most P and G scenarios diverged from the fixtures, because the missing fields change the outcome. For example, ERR-03 and S25 cleared instead of blocking or advising, and S31 got HTTP 400 without `line_items`. Sending each full OmniSyn fixture payload matched 36 of 38, so the live API accepts and prices the extra fields and the gap was only on the module side.
- Phase 2 live run: the request bodies were built by the module's own parser and mapper from the clerk fields, and sent to the live API. 36 matched the recorded expectation, and 3 diverged (recorded in the rows S33, ERR-25 and UNPRICED). S41 and ERR-28 were never sent, because identity in a payload is impossible from OpenEMR by design.
- S33: OmniSyn compares `primary_diagnosis` by exact string. The admission value is 'K80.2 gallstones' while the module sends the code only, and the live answer on 2026-12-14 was ADVISORY ERR-21. The cause was proven on 2026-12-15 and fixed upstream the same day (OmniSyn PR #27; see "Status after the 2026-12-15 walkthrough").
- ERR-25: same error code, but the status is REFERRED, not BLOCKED; this is the engine's designed answer (explained below). UNPRICED: 7C prices and clears, because every MOH TOSP band is priced (explained below).
- Caveat: the usage rows in the demo database had to be cleared before each run (oracle-replay draws for the accident refs of S44, S45, S46, S48 and S36, and today's runs). The PA and WICA usage draws persist, so re-running without clearing them diverges again. The e-LOG pre step (S22, S26) was not exercised.
- Recorded run, generated by the runner (not hand-pasted): [`evidence/clerk-parity-live-2026-12-14.json`](evidence/clerk-parity-live-2026-12-14.json) is the report file written by `node parity-runner.mjs --include-degraded --via-module --report <file>` (run from `tests/Tests/Isolated/Modules/OmniSyn/acceptance/parity/`) against the OmniSyn demo API on 2026-12-14, after the demo usage rows were cleared. The file is unedited. A reader can re-run the same command with the integration key and cleared usage rows; the demo API state changes over time, so a re-run can differ.
- What the file shows: the module-built pass has 41 entries, of which 36 are MODULE-MATCH (`matches_expectation` true), 3 are MODULE-DIVERGES-RECORDED (S33, ERR-25, UNPRICED; S33 has since been fixed upstream) and 2 are SKIPPED identity controls (S41, ERR-28, never sent). The runner's own plain pass over the 16 class R scenarios is `R 16/16 match`, with 1 finding and 0 failures. The finding is that claim_type SOC is accepted by the API (HTTP 200) although it is not in the reference contract enum; it is a finding, not a failure. The identity guardrail control S41, sent raw, got HTTP 422 with ERR-28 and PHI_REFUSED.
- The three divergences, as the file records them (history, the file is unedited): S33 expected CLEARED, got ADVISORY ERR-21; ERR-25 expected BLOCKED, got REFERRED with the same error code; UNPRICED expected UNPRICED, got CLEARED for code 7C. Their causes are in "Status after the 2026-12-15 walkthrough".
- Limits: this is a recorded result. No automated test regenerates it, and no test checks the file against the live API. The file does not record the commit it ran on. The e-LOG pre step (S22, S26) was not exercised.

- Identity probes, 2026-12-14, OmniSyn demo API `POST /integration/v1/claims/validate`, synthetic values only, 7 probes (not an exhaustive test of the server PHI scan). Base body: patient SYN-P01, service_date 2026-11-22. A PERSONAL_ACCIDENT claim with accident_ref PA-ACC-P01-PHI0 (clean control) gave 200 CLEARED. The name-like or digit-heavy values PA-ACC-TAN-AH-KOW-1, PA-ACC-123-4567 and WICA-AH-KOW-2 each gave 200 CLEARED, and admission_token OMN-EP-ADM-TAN-1 gave 200 CLEARED. An ONCOLOGY claim with line drug_code JOHN-DOE-1 and another with AB-123-4567 each gave 200 ADVISORY ERR-23. No probe got a PHI refusal. The demo database stored the accident references of the 4 PERSONAL_ACCIDENT probes (the control and the three name-like or digit-heavy values), 4 rows; the probe rows were deleted afterwards.

Not verified when this matrix was written: the PHP gates (phpstan, phpcs, rector, PHPUnit), the DB-backed seed and reset, and the fee-sheet UI.

Note: the S33 and S35 fixtures carry a described `primary_diagnosis` (e.g. "K80.2 gallstones") while the module sends only the code, so live comparisons must use the code only.

Rows R/P/G for scenario ids come from the reference fixture; `ERR-*`, `UNPRICED` and `REPLAY` are Screen 8 preset ids.

| Id | Patient | Class | Missing keys | Note |
|---|---|---|---|---|
| S01 | SYN-P01 | R |  |  |
| S02 | SYN-P01 | R | none (needs the phase 2 clerk fields) | Reproduced live with the phase 2 clerk fields `screening`. |
| S03 | SYN-P01 | R |  |  |
| S04 | SYN-P01 | R |  |  |
| S05 | SYN-P01 | R |  |  |
| S06 | SYN-P01 | R | none (needs the phase 2 clerk fields) | Reproduced live with the phase 2 clerk fields `panel_specialist`. |
| S07 | SYN-P01 | R |  |  |
| S08 | SYN-P09 | R | guardian limit (patient attribute) | The block (ERR-14) is reproduced; the fix, a guardian signature recorded as a patient attribute, is never synced by the module. |
| S09 | SYN-P03 | R | none (needs the phase 2 clerk fields) | Reproduced live with the phase 2 clerk fields `scheme`, `cdmp_chronicity`. |
| S10 | SYN-P03 | R | none (needs the phase 2 clerk fields) | Reproduced live with the phase 2 clerk fields `scheme`, `cdmp_chronicity`, `at_enrolled_clinic`. |
| S11 | SYN-P03 | R | none (needs the phase 2 clerk fields) | Reproduced live with the phase 2 clerk fields `scheme`, `cdmp_chronicity`. |
| S12 | SYN-P05 | R | none (needs the phase 2 clerk fields) | Reproduced live with the phase 2 clerk fields `referral`, `service`. |
| S13 | SYN-P02 | R | none (needs the phase 2 clerk fields) | Reproduced live with the phase 2 clerk fields `referral`, `scan_type`. |
| S14 | SYN-P04 | R | none (needs the phase 2 clerk fields) | Reproduced live with the phase 2 clerk fields `referral`. |
| S15 | SYN-P04 | R | none (needs the phase 2 clerk fields) | Reproduced live with the phase 2 clerk fields `referral`, `named_doctor`. |
| S16 | SYN-P07 | R | none (needs the phase 2 clerk fields) | Reproduced live with the phase 2 clerk fields `referral`. |
| S17 | SYN-P08 | R | none (needs the phase 2 clerk fields) | Reproduced live with the phase 2 clerk fields `scheme`. |
| S18 | SYN-P06 | R |  |  |
| S19 | SYN-P01 | R | none (needs the phase 2 clerk fields) | Reproduced live with the phase 2 clerk fields `accident_flag`, `days_since_accident`. |
| S20 | SYN-P01 | R | none (needs the phase 2 clerk fields) | Reproduced live with the phase 2 clerk fields `accident_flag`, `days_since_accident`. |
| S21 | SYN-P03 | R |  |  |
| S22 | SYN-P01 | P | none (the fee-sheet check is reproduced) | The fee-sheet check is reproduced. The e-LOG request and variance steps that come before this check are performed in OmniSyn, not in OpenEMR. |
| S23 | SYN-P12 | R | none (needs the phase 2 clerk fields) | Reproduced live with the phase 2 clerk fields `accident_flag`, `accident_status`. |
| S24 | SYN-P11 | R | none (needs the phase 2 clerk fields) | Reproduced live with the phase 2 clerk fields `referral`. |
| S25 | SYN-P03 | R | none (needs the phase 2 clerk fields) | Reproduced live with the phase 2 clerk fields `exclusion`. |
| S26 | SYN-P01 | P | none (the fee-sheet check is reproduced) | The fee-sheet check is reproduced. The e-LOG request and variance steps that come before this check are performed in OmniSyn, not in OpenEMR. |
| S27 | SYN-P07 | R |  |  |
| S28 | SYN-P03 | R |  |  |
| S29 | SYN-P05 | R | none (needs the phase 2 clerk fields) | Reproduced live with the phase 2 clerk fields `screening`. |
| S30 | SYN-P13 | R |  |  |
| S31 | SYN-P14 | R | none (needs the phase 2 clerk fields) | Reproduced live with the phase 2 clerk fields `line_items`. |
| S32 | SYN-P14 | R | none (needs the phase 2 clerk fields) | Reproduced live with the phase 2 clerk fields `service_class`. |
| S33 | SYN-P15 | P |  | Closed: matches since OmniSyn PR #27 (2026-12-15; upstream issue OmnisynSG/omnisyn-poc#26 (https://github.com/OmnisynSG/omnisyn-poc/issues/26)). Before it, the engine compared `primary_diagnosis` by exact string with the admission value 'K80.2 gallstones' and answered ADVISORY ERR-21 for the bare code (history; the 2026-12-14 evidence file records it). The ERR-21 check now compares the ICD-10 code part (3-character category plus prefix extension), so the bare `K80.20` the module sends matches and the walkthrough observes CLEARED (first observed on OmniSyn main at 27c1043a20, the commit that carried PR #27; observed again on the 2026-12-24 capture, whose commit is named in the group L provenance line: e078e7f, a descendant of 27c1043a20, typed in by hand). The module is unchanged. The demo seed adds ICD10 rows including `K80.20` (the fixture says `K80.2`), so the diagnosis can be picked on the fee sheet. |
| S34 | SYN-P06 | P | none (the fee-sheet check is reproduced) | The fee-sheet check is reproduced. The CONFIRM_ACCIDENT or ruling answer for this accident is given on OmniSyn Screen 6, by design, not in OpenEMR. |
| S35 | SYN-P06 | P | none (the fee-sheet check is reproduced) | The fee-sheet check is reproduced. The CONFIRM_ACCIDENT or ruling answer for this accident is given on OmniSyn Screen 6, by design, not in OpenEMR. |
| S36 | SYN-P06 | P | none (the fee-sheet check is reproduced) | The fee-sheet check is reproduced. The CONFIRM_ACCIDENT or ruling answer for this accident is given on OmniSyn Screen 6, by design, not in OpenEMR. The encounter must be dated 2026-11-27 (the OmniSyn as-of date), because, per the 2026-12-15 simulator probe, usage draws are keyed by service date. |
| S37 | SYN-P06 | P | none (the fee-sheet check is reproduced) | The fee-sheet check is reproduced. The CONFIRM_ACCIDENT or ruling answer for this accident is given on OmniSyn Screen 6, by design, not in OpenEMR. |
| S38 | SYN-P06 | P | none (the fee-sheet check is reproduced) | The fee-sheet check is reproduced. The CONFIRM_ACCIDENT or ruling answer for this accident is given on OmniSyn Screen 6, by design, not in OpenEMR. |
| S39 | SYN-P06 | P | none (the fee-sheet check is reproduced) | The fee-sheet check is reproduced. The CONFIRM_ACCIDENT or ruling answer for this accident is given on OmniSyn Screen 6, by design, not in OpenEMR. |
| S40 | SYN-P06 | P | none (the fee-sheet check is reproduced) | The fee-sheet check is reproduced. The CONFIRM_ACCIDENT or ruling answer for this accident is given on OmniSyn Screen 6, by design, not in OpenEMR. |
| S41 | SYN-P06 | G | `patient_name`, `nric` | Gap by design: BodyAllowList and the PHI guard make identity in a payload impossible from OpenEMR; the live API answers 422 ERR-28 to the raw payload. |
| S42 | SYN-P10 | R |  |  |
| S43 | SYN-P16 | R | none (needs the phase 2 clerk fields) | Reproduced live with the phase 2 clerk fields `accident_ref`. |
| S44 | SYN-P01 | R | none (needs the phase 2 clerk fields) | Reproduced live with the phase 2 clerk fields `accident_flag`, `days_since_accident`, `accident_ref`, `service_type`. The encounter must be dated 2026-11-27 (the OmniSyn as-of date), because, per the 2026-12-15 simulator probe, usage draws are keyed by service date. |
| S45 | SYN-P01 | R | none (needs the phase 2 clerk fields) | Reproduced live with the phase 2 clerk fields `accident_flag`, `days_since_accident`, `accident_ref`, `service_type`. |
| S46 | SYN-P05 | R | none (needs the phase 2 clerk fields) | Reproduced live with the phase 2 clerk fields `accident_flag`, `days_since_accident`, `accident_ref`, `service_type`. |
| S47 | SYN-P05 | R | none (needs the phase 2 clerk fields) | Reproduced live with the phase 2 clerk fields `accident_flag`, `days_since_accident`, `accident_ref`, `service_type`. |
| S48 | SYN-P05 | R | none (needs the phase 2 clerk fields) | Reproduced live with the phase 2 clerk fields `accident_flag`, `days_since_accident`, `accident_ref`, `service_type`. |
| ERR-03 | SYN-P01 | R | none (needs the phase 2 clerk fields) | Reproduced live with the phase 2 clerk fields `screening`. |
| ERR-14 | SYN-P09 | R | guardian limit (patient attribute) | The block is reproduced (same payload as S08); the fix is a patient attribute the module never syncs. |
| ERR-15 | SYN-P04 | R | none (needs the phase 2 clerk fields) | Reproduced live with the phase 2 clerk fields `named_doctor`. |
| ERR-18 | SYN-P01 | R | none (needs the phase 2 clerk fields) | Reproduced live with the phase 2 clerk fields `approved_log_sgd`. |
| ERR-25 | SYN-P14 | P |  | Explained (2026-12-15): the engine returns REFERRED with ERR-25 by design when the other payer paid at least the gross (`cob.ts`); the module does not block on REFERRED; the BLOCKED grade of the fixture is stale. The 2026-12-14 run recorded the same answer. |
| ERR-27 | SYN-P06 | P | none (the fee-sheet check is reproduced) | The fee-sheet check is reproduced. The CONFIRM_ACCIDENT or ruling answer for this accident is given on OmniSyn Screen 6, by design, not in OpenEMR. |
| ERR-28 | SYN-P06 | G | `patient_name`, `nric` | Gap by design: same as S41. |
| REPLAY | SYN-P01 | P | none (the fee-sheet check is reproduced) | The fee-sheet check is reproduced. OpenEMR has no Replay button: the same-key replay of a check cannot be done from the fee sheet. |
| UNPRICED | SYN-P01 | P |  | Explained (2026-12-15): 7C and every MOH TOSP band is priced, so the 2026-12-14 run answered CLEARED for 7C. UNPRICED with ERR-05 appears only for a sent code with no published cap; reproduced with the site-local CPT4 code `SITE-LOCAL-1`. |

Other Screen 8 features:

| Feature | Class | Note |
|---|---|---|
| Patient attribute editor (ten attributes) | G | Only `age` and `residency` are synced from OpenEMR. |
| Outage control and "Not checked" list | R | The module fails open and retries; covered by `OmniSynFailOpenLiveTest`. |

Ages drift: the seed sets the birth date so the age is right on the day of creation, and the module then syncs the computed age. After the birthday the sync changes a shared demo patient. Use "Reset demo" to repair it.

## Status after the 2026-12-15 walkthrough

The step-by-step walkthrough (`docs/omnisyn/walkthrough/README.md` in the repository root) was captured again on 2026-12-15 against a local OmniSyn stack, and the probes below were read through the OmniSyn debug simulator on the same day. No divergence is open. S33 was upstream in OmniSyn and is closed by OmniSyn PR #27; ERR-25, UNPRICED, S36 and S44 are explained and reproduced. The 2026-12-14 evidence file stays as recorded history.

- S33 (closed): before OmniSyn PR #27 (2026-12-15) the engine compared `primary_diagnosis` by exact string (`prepost.ts`, "(c) diagnosis match") against the seeded admission `K80.2 gallstones`. The probes of 2026-12-15 on the older build gave `K80.2 gallstones` CLEARED; `K80.2` ADVISORY ERR-21; `K80.20` ADVISORY ERR-21; no diagnosis CLEARED. Upstream issue OmnisynSG/omnisyn-poc#26 (https://github.com/OmnisynSG/omnisyn-poc/issues/26) was fixed by PR #27 (https://github.com/OmnisynSG/omnisyn-poc/pull/27): the ERR-21 check compares the ICD-10 code part, so a bare `K80.20` matches. The walkthrough first observed CLEARED on OmniSyn main at 27c1043a20 (the commit that carried PR #27) and observed it again on the 2026-12-24 capture, whose commit is the one named in the group L provenance line (e078e7f, a descendant of 27c1043a20; typed in by hand), as the fixture expects. The earlier ADVISORY is history; the module (code-only diagnosis) was not changed.
- ERR-25 (explained): the engine returns REFERRED with ERR-25 on purpose when the other payer paid at least the gross amount (OmniSyn `packages/engine/src/cob.ts`). The module blocks a Save only for BLOCKED, so the Save is not blocked here by design, although the error text says "Do not submit". The BLOCKED grade in the OmniSyn fixture is stale. The walkthrough expects REFERRED; the engine returns ERR-25, and the panel shows its message ("Another payer has already settled this bill in full"), not the code, so the capture checks that message. The codes ERR-25, ERR-05 and ERR-21 are not observed in the capture (the panel prints no code): code not observed in this capture; taken from OmniSyn source (cob.ts / prepost.ts / tosp cap lookup) and the 2026-12-15 simulator probe. ERR-21 was never observed on the panel either (history only).
- UNPRICED (explained): code 7C and every other MOH TOSP band is priced, so a TOSP code never gives UNPRICED. UNPRICED with ERR-05 appears only for a code that is sent and has no published cap. The walkthrough reproduces it with a site-local CPT4 code, `SITE-LOCAL-1`, that is not in the MOH catalogue and is created by the capture as admin (Administration > Practice > Codes). In the committed run the capture created it as admin (`observed.json`: `created`, fee 4800); the creation is not screenshotted, and a re-run on the same stack finds it existing. To see it: Administration > Practice > Codes, filter CPT4, code `SITE-LOCAL-1`, fee 4800 in the standard price level.
- S36 and S44 (explained per the 2026-12-15 simulator probe, an inference consistent with the probe values and not shown by the capture): OmniSyn keys a usage draw by patient, accident reference, service date and gross amount, and records the seeded draws of these two scenarios under its demo as-of date, 2026-11-27. The module sends the date of the encounter as `service_date`, so the walkthrough dates the visit 2026-11-27 (Date of Service on the New Encounter form). On a visit dated another day the same draw counts as earlier usage: S36 would give corporate 0, insurance 3150 and cash 1850, and S44 would give ADVISORY ERR-37.

## Open questions

- claim_type `SOC`: the module offers it in the panel, but the reference contract enum has `SOC_OUTPATIENT`, not `SOC`. The live API accepted `SOC` with HTTP 200 on 2026-12-14. Whether to keep or remove `SOC` is left to the maintainer; the code is unchanged.
