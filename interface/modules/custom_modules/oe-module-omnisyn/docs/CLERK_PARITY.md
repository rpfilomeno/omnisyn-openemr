# Clerk parity: OmniSyn demo scenarios against the OpenEMR fee sheet

This matrix says which clerk-screen scenarios of the OmniSyn demo (screens 1, 6 and 8 of the reference app, and the 48 engine scenarios) a clerk can do again from the OpenEMR fee sheet through this module, and which not.

What the module sends (see `MAPPING.md`): `patient_token` (token override), `tosp_codes` (fee-sheet lines of the configured code type, in line order), `service_date`, `primary_diagnosis`, `facility_id`, `encounter_ref`, and the panel fields `claim_type`, `care_setting` and `gross_sgd`. The patient sync sends `age` and `residency` only. Phase 2 added 22 optional clerk fields, entered in the "More OmniSyn fields" part of the OmniSyn panel and sent as typed after validation, with numbers normalised (an empty or invalid entry is omitted): `screening`, `exclusion`, `panel_specialist`, `named_doctor`, `at_enrolled_clinic`, `approved_log_sgd`, `scheme`, `cdmp_chronicity`, `referral`, `service`, `scan_type`, `accident_flag`, `accident_status`, `accident_ref`, `days_since_accident`, `service_type`, `mc_days`, `light_duty_days`, `service_class`, `other_payer_paid_sgd`, `admission_token` and `line_items` (oncology rows only). The deferred and refused keys stay omitted: every other key of the OmniSyn contract is sent as omitted, including the identity keys (`patient_name`, `nric`), which the PHI guard refuses by design.

OmniSyn keeps the history (tier, policy, MediSave, guardian limit, accidents, usage, e-LOG), keyed by the token `SYN-Pxx`. The demo seed (`OMNISYN_SEED_DEMO=1`) creates the 16 patients `SYN-P01` to `SYN-P16` with the OmniSyn age and residency, so a clerk who opens the fee sheet of one of them reaches the same history. No encounter, billing line or diagnosis is seeded: the clerk creates them.

Classes:

- **R** (reproducible): the payload is inside the sent keys, so the clerk gets the same result.
- **P** (partial): the fee-sheet check is reproduced or has a recorded live divergence, but part of the scenario cannot happen in OpenEMR or diverges live.
- **G** (gap): the scenario depends on keys the module never sends, or on an action outside the fee sheet.

The classes come from the sendable keys against each reference payload, plus live runs on 2026-12-14. A row is R when the module's own parser and mapper body (or, for rows that need no pass-through keys, the fixture payload) matched the recorded expectation (status, error codes, settlement) live. The live runs built the bodies by calling the parser and mapper directly, not through the controller, the browser or the JavaScript. The rows that need pass-through keys had their bodies built by the module's parser and mapper in the live phase 2 run; the legacy R rows (which need none) used the fixture payloads. ERR-15 is R because the module result is BLOCKED ERR-15; there is no recorded fixture expectation for it. The identity guard was simplified afterwards (rules (e) and (f) removed as subsumed by (j) and (i); that the behaviour is unchanged is argued by subsumption in MAPPING.md, and the unchanged live result below confirms it), and on 2026-12-14 the module-built live pass was re-run on commit b82a9fc7e0 against the live OmniSyn API (bodies built by the module's own parser and mapper, demo usage rows cleared first, runner `--include-degraded --via-module`): 36 MODULE-MATCH, 3 recorded divergences (S33, ERR-25, UNPRICED), S41 and ERR-28 not sent, 0 failures, exit 0. Of the 57 rows, 41 are R, 14 are P (S33, ERR-25 and UNPRICED with a recorded live divergence, and eleven with a step that happens outside OpenEMR) and 2 are G by design (S41, ERR-28).

R rows with limits:

- S08 and ERR-14: the guardian limit and signature are not synced.
- S31: drug name and cancer type are not sent.

P because a step happens outside OpenEMR: REPLAY (no Replay button), S22 and S26 (the e-LOG request and variance steps are done in OmniSyn), and S34 to S40 and ERR-27 (the CONFIRM_ACCIDENT or ruling answer is given on OmniSyn Screen 6). In these rows the fee-sheet check itself is reproduced.

S33: see the probable cause below (not proven).

## Live evidence (2026-12-14)

- Before phase 2, with the module's then sendable keys only, most P and G scenarios diverged from the fixtures, because the missing fields change the outcome. For example, ERR-03 and S25 cleared instead of blocking or advising, and S31 got HTTP 400 without `line_items`. Sending each full OmniSyn fixture payload matched 36 of 38, so the live API accepts and prices the extra fields and the gap was only on the module side.
- Phase 2 live run: the request bodies were built by the module's own parser and mapper from the clerk fields, and sent to the live API. 36 matched the recorded expectation, and 3 diverged (recorded in the rows S33, ERR-25 and UNPRICED). S41 and ERR-28 were never sent, because identity in a payload is impossible from OpenEMR by design.
- S33: probable cause: OmniSyn compares `primary_diagnosis` by exact string (not proven). The admission value is 'K80.2 gallstones' while the module sends the code only, and the live answer is ADVISORY ERR-21. This is an open decision: OmniSyn compares codes only, or the module sends code plus description.
- ERR-25: same error code, but the status is REFERRED, not BLOCKED (probably fixture grading, not checked against the contract). UNPRICED: 7C now prices and clears, which is unrelated to missing fields.
- Caveat: the usage rows in the demo database had to be cleared before each run (oracle-replay draws for the accident refs of S44, S45, S46, S48 and S36, and today's runs). The PA and WICA usage draws persist, so re-running without clearing them diverges again. The e-LOG pre step (S22, S26) was not exercised.
- Unaudited recorded transcript, hand-pasted from a runner output file on 2026-12-14 (commit b82a9fc7e0). It was not regenerated by any test. It can be reproduced only by running `node parity-runner.mjs --include-degraded --via-module` against the demo API with the integration key and cleared usage rows. Raw MOD result lines (id, verdict, http, status, error codes only):

```text
MOD S02 MODULE-MATCH http=200 status=BLOCKED err=[ERR-03]
MOD S06 MODULE-MATCH http=200 status=CLEARED err=[]
MOD S23 MODULE-MATCH http=200 status=CLEARED err=[]
MOD S25 MODULE-MATCH http=200 status=ADVISORY err=[ERR-08]
MOD S29 MODULE-MATCH http=200 status=ADVISORY err=[ERR-35]
MOD S09 MODULE-MATCH http=200 status=CLEARED err=[]
MOD S10 MODULE-MATCH http=200 status=ADVISORY err=[ERR-12]
MOD S11 MODULE-MATCH http=200 status=ADVISORY err=[ERR-11]
MOD S12 MODULE-MATCH http=200 status=CLEARED err=[]
MOD S13 MODULE-MATCH http=200 status=ADVISORY err=[ERR-06]
MOD S14 MODULE-MATCH http=200 status=CLEARED err=[]
MOD S15 MODULE-MATCH http=200 status=ADVISORY err=[ERR-36]
MOD S16 MODULE-MATCH http=200 status=ADVISORY err=[ERR-36]
MOD S24 MODULE-MATCH http=200 status=ADVISORY err=[]
MOD S17 MODULE-MATCH http=200 status=ADVISORY err=[ERR-04]
MOD S19 MODULE-MATCH http=200 status=CLEARED err=[]
MOD S20 MODULE-MATCH http=200 status=ADVISORY err=[ERR-34]
MOD S44 MODULE-MATCH http=200 status=CLEARED err=[]
MOD S45 MODULE-MATCH http=200 status=ADVISORY err=[ERR-37]
MOD S46 MODULE-MATCH http=200 status=CLEARED err=[]
MOD S48 MODULE-MATCH http=200 status=ADVISORY err=[ERR-37]
MOD S47 MODULE-MATCH http=200 status=ADVISORY err=[ERR-34]
MOD S31 MODULE-MATCH http=200 status=ADVISORY err=[ERR-23,ERR-22]
MOD S32 MODULE-MATCH http=200 status=CLEARED err=[]
MOD S33 MODULE-DIVERGES-RECORDED http=200 status=ADVISORY err=[ERR-21]
MOD S34 MODULE-MATCH http=200 status=BLOCKED err=[ERR-27]
MOD S35 MODULE-MATCH http=200 status=CLEARED err=[]
MOD S36 MODULE-MATCH http=200 status=ADVISORY err=[ERR-29]
MOD S37 MODULE-MATCH http=200 status=ADVISORY err=[ERR-30]
MOD S38 MODULE-MATCH http=200 status=REFERRED err=[ERR-31]
MOD S39 MODULE-MATCH http=200 status=REFERRED err=[ERR-32]
MOD S40 MODULE-MATCH http=200 status=ADVISORY err=[ERR-33]
MOD S43 MODULE-MATCH http=200 status=CLEARED err=[]
MOD S41 SKIPPED identity payload stays a control, never sent
MOD ERR-15 MODULE-MATCH http=200 status=BLOCKED err=[ERR-15]
MOD ERR-18 MODULE-MATCH http=200 status=BLOCKED err=[ERR-18]
MOD ERR-03 MODULE-MATCH http=200 status=BLOCKED err=[ERR-03]
MOD ERR-25 MODULE-DIVERGES-RECORDED http=200 status=REFERRED err=[ERR-25]
MOD ERR-27 MODULE-MATCH http=200 status=BLOCKED err=[ERR-27]
MOD ERR-28 SKIPPED identity payload stays a control, never sent
MOD UNPRICED MODULE-DIVERGES-RECORDED http=200 status=CLEARED err=[]
summary: R 16/16 match; findings 1; failures 0
```

The runner prints two things in one pass. The first is the module-built pass (the MOD lines): 36 MODULE-MATCH, 3 MODULE-DIVERGES-RECORDED and 2 SKIPPED identity controls, which are the units of the headline above. The second is the runner's own plain pass over the 16 class R scenarios, whose summary line is `R 16/16 match; findings 1; failures 0`. The "findings 1" is the claim_type SOC probe: the API accepted SOC although it is not in the reference contract enum. It is a finding, not a failure. The block is a recorded result from the run on commit b82a9fc7e0 on 2026-12-14 and was not re-run when these docs were last reviewed.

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
| S33 | SYN-P15 | P |  | Live divergence (2026-12-14), probable cause: OmniSyn compares `primary_diagnosis` by exact string (not proven); the admission value is 'K80.2 gallstones', the module sends the code only, and the live answer is ADVISORY ERR-21. Open decision: OmniSyn compares codes only, or the module sends code plus description. |
| S34 | SYN-P06 | P | none (the fee-sheet check is reproduced) | The fee-sheet check is reproduced. The CONFIRM_ACCIDENT or ruling answer for this accident is given on OmniSyn Screen 6, by design, not in OpenEMR. |
| S35 | SYN-P06 | P | none (the fee-sheet check is reproduced) | The fee-sheet check is reproduced. The CONFIRM_ACCIDENT or ruling answer for this accident is given on OmniSyn Screen 6, by design, not in OpenEMR. |
| S36 | SYN-P06 | P | none (the fee-sheet check is reproduced) | The fee-sheet check is reproduced. The CONFIRM_ACCIDENT or ruling answer for this accident is given on OmniSyn Screen 6, by design, not in OpenEMR. |
| S37 | SYN-P06 | P | none (the fee-sheet check is reproduced) | The fee-sheet check is reproduced. The CONFIRM_ACCIDENT or ruling answer for this accident is given on OmniSyn Screen 6, by design, not in OpenEMR. |
| S38 | SYN-P06 | P | none (the fee-sheet check is reproduced) | The fee-sheet check is reproduced. The CONFIRM_ACCIDENT or ruling answer for this accident is given on OmniSyn Screen 6, by design, not in OpenEMR. |
| S39 | SYN-P06 | P | none (the fee-sheet check is reproduced) | The fee-sheet check is reproduced. The CONFIRM_ACCIDENT or ruling answer for this accident is given on OmniSyn Screen 6, by design, not in OpenEMR. |
| S40 | SYN-P06 | P | none (the fee-sheet check is reproduced) | The fee-sheet check is reproduced. The CONFIRM_ACCIDENT or ruling answer for this accident is given on OmniSyn Screen 6, by design, not in OpenEMR. |
| S41 | SYN-P06 | G | `patient_name`, `nric` | Gap by design: BodyAllowList and the PHI guard make identity in a payload impossible from OpenEMR; the live API answers 422 ERR-28 to the raw payload. |
| S42 | SYN-P10 | R |  |  |
| S43 | SYN-P16 | R | none (needs the phase 2 clerk fields) | Reproduced live with the phase 2 clerk fields `accident_ref`. |
| S44 | SYN-P01 | R | none (needs the phase 2 clerk fields) | Reproduced live with the phase 2 clerk fields `accident_flag`, `days_since_accident`, `accident_ref`, `service_type`. |
| S45 | SYN-P01 | R | none (needs the phase 2 clerk fields) | Reproduced live with the phase 2 clerk fields `accident_flag`, `days_since_accident`, `accident_ref`, `service_type`. |
| S46 | SYN-P05 | R | none (needs the phase 2 clerk fields) | Reproduced live with the phase 2 clerk fields `accident_flag`, `days_since_accident`, `accident_ref`, `service_type`. |
| S47 | SYN-P05 | R | none (needs the phase 2 clerk fields) | Reproduced live with the phase 2 clerk fields `accident_flag`, `days_since_accident`, `accident_ref`, `service_type`. |
| S48 | SYN-P05 | R | none (needs the phase 2 clerk fields) | Reproduced live with the phase 2 clerk fields `accident_flag`, `days_since_accident`, `accident_ref`, `service_type`. |
| ERR-03 | SYN-P01 | R | none (needs the phase 2 clerk fields) | Reproduced live with the phase 2 clerk fields `screening`. |
| ERR-14 | SYN-P09 | R | guardian limit (patient attribute) | The block is reproduced (same payload as S08); the fix is a patient attribute the module never syncs. |
| ERR-15 | SYN-P04 | R | none (needs the phase 2 clerk fields) | Reproduced live with the phase 2 clerk fields `named_doctor`. |
| ERR-18 | SYN-P01 | R | none (needs the phase 2 clerk fields) | Reproduced live with the phase 2 clerk fields `approved_log_sgd`. |
| ERR-25 | SYN-P14 | P |  | Live divergence (2026-12-14): the engine returns the same error code, but the status is REFERRED, not BLOCKED; probably fixture grading, not checked against the contract. |
| ERR-27 | SYN-P06 | P | none (the fee-sheet check is reproduced) | The fee-sheet check is reproduced. The CONFIRM_ACCIDENT or ruling answer for this accident is given on OmniSyn Screen 6, by design, not in OpenEMR. |
| ERR-28 | SYN-P06 | G | `patient_name`, `nric` | Gap by design: same as S41. |
| REPLAY | SYN-P01 | P | none (the fee-sheet check is reproduced) | The fee-sheet check is reproduced. OpenEMR has no Replay button: the same-key replay of a check cannot be done from the fee sheet. |
| UNPRICED | SYN-P01 | P |  | Live divergence (2026-12-14): the payload is fully sendable, but the live API now prices 7C and answers HTTP 200 CLEARED (corp 4800), not UNPRICED; the difference comes from the live pricing rules, not from the sent keys. |

Other Screen 8 features:

| Feature | Class | Note |
|---|---|---|
| Patient attribute editor (ten attributes) | G | Only `age` and `residency` are synced from OpenEMR. |
| Outage control and "Not checked" list | R | The module fails open and retries; covered by `OmniSynFailOpenLiveTest`. |

Ages drift: the seed sets the birth date so the age is right on the day of creation, and the module then syncs the computed age. After the birthday the sync changes a shared demo patient. Use "Reset demo" to repair it.

## Open questions

- claim_type `SOC`: the module offers it in the panel, but the reference contract enum has `SOC_OUTPATIENT`, not `SOC`. The live API accepted `SOC` with HTTP 200 on 2026-12-14. Whether to keep or remove `SOC` is left to the maintainer; the code is unchanged.
