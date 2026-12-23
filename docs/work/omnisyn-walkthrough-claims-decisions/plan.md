# Plan: walkthrough shows every claim in OmniSyn, found by the patient token, with the insurer's decisions

Branch: `docs/omnisyn-walkthrough-new-panel`. Scope: `docs/omnisyn/walkthrough/` (generator code and text) and the acceptance checks. No module PHP changes (see finding F-TOKEN and Q1).

Story (from the user): the patient takes the printed bill and ID to the insurer; the insurer looks the claim up in OmniSyn Claims (Screen 4) by the patient token on the bill; most claims are a visual check; where a person is needed the insurer decides on the claim (Screen 4) or, for work-injury holds, on the work-queue task (Screen 6).

## 0. Facts found in the sources

Read from `/home/ubuntu/workspace/omnisyn-poc-local/src` (read only) and the walkthrough/module code.

1. **Screen numbers.** Claims is **Screen 4** (`/claims`, `/claims/<ref>`); Screen 3 is Audit; Screen 6 Work Queue; Screen 7 e-LOG. Decided by the user: use Screen 4.
2. **Task decisions (Screen 6)** (`QueueScreen.tsx`, `consequences.ts`, `engine/src/hitl.ts`). Only four fee scenarios raise a task, from `evaluateWorkInjury` only, one per type: S34 (step 21, CONFIRM_ACCIDENT, accident `WICA-P06-WRIST`), S38 (27, MOM_RULING, `WICA-P06-DISPUTED`), S39 (28, MEDICAL_OFFICER, `WICA-P06-CHRONIC`), S40 (30, ADJUSTER_REVIEW, `WICA-P06-LATE`). Decision steps today: 22, 29, 31 (not 52-58). Reason required (1-500 characters). Buttons: "Yes - work accident"/"No - personal" for CONFIRM_ACCIDENT, otherwise "Approve"/"Decline". One decision per task (second attempt 404). APPROVED sets the accident CONFIRMED, DECLINED sets it DISMISSED, except ADJUDICATOR_REVIEW which never changes the accident. The stored claim status is not recomputed. Audit rows `HITL_APPROVED` / `HITL_DECLINED`.
3. **Seeded sibling tasks.** The OmniSyn demo seed raises one pending task per type for exactly these four accidents. The current `runQueueStep` uses `findTask(accidentRef)` = the oldest pending task = the seeded one, so today the walkthrough decides the seed's task and leaves the check's own task pending (observed.json holds HITL-...-0001 to 0004). Fix: decide the check's own task (`claim.response.detail.hitl_task_ref` on the claim page, set by `engine/src/validate.ts`; fallback: newest pending task of that accident and type). Seeded siblings stay pending and are not decided (decided by the user: leave them).
4. **A check can overwrite the accident** (`resolveAccident`): S35 sends CONFIRMED, so S34 must stay APPROVED.
5. **Claim-level decision (Screen 4)** (`ClaimDecision.tsx`, `api/routes/claims.ts` `claimDecision`, `contracts/claims-read.ts`, `codes.ts`):
   - Needs capability `s4.adjudicate` (without it no controls exist); verify on the first run that `superuser.sg` sees the form.
   - Three buttons: **"Approve"**, **"Hold for review"**, **"Decline"** (API values APPROVED, HELD, DECLINED). A reason is required for all three (1-500 characters; buttons disabled while empty). `POST /api/claims/<ref>/decision`.
   - Any stored status accepts any action. The only gate: Approve is hidden, and refused 409 `ACCIDENT_UNRESOLVED`, while the claim's **live** accident status is UNCONFIRMED or DISPUTED.
   - Effect: **audit only.** It writes one sealed audit row `ADJUDICATION_<decision>` (actor PAYER, payload claim_ref, decision, reason, decided_by, actor_role) and nothing else. It does not change the stored claim status, the accident, any task, usage, or what later checks answer (no engine code reads `ADJUDICATION`). The claim page then shows "Recorded decision: <decision> by <user> at <time>: <reason> (<audit_ref>)" (`data-testid=s4-recorded`); the page shows the latest decision.
   - **Not one-shot**: a second decision on the same claim is accepted (the OmniSyn tests do HELD then APPROVED). So the walkthrough enforces one decision per claim itself.
   - The Audit screen (Screen 3) lists the three actions in its Action filter (`KNOWN_AUDIT_ACTIONS`).
6. **Claims list/detail helpers** exist in `omnisyn-web.mjs` (`openClaims`, `searchClaim(text)` finds by claim ref or **member token**, `filterClaims('Source','OPENEMR')`, `latestClaims`, `openClaim(ref)`); the list default page size is 50, newest first. `/claims` is already allow-listed. The claim reference of a check is on the panel but is not recorded in observed.json for fee steps today.
7. **F-TOKEN (finding): the patient token is NOT on the printouts the walkthrough captures.** `templates/omnisyn/patient_estimate.html.twig` line 38 prints `For <name>` when `view.patientName` is not null, and the token **only** when the name is null (then also a blank "Patient name: ____" line). `PrintController` reads the name only when `OpenEmrPatientNameAccess` allows it (OpenEMR ACL section `patients`, value `demo`; no name read without it). The walkthrough prints as `demo_clerk`, which has that permission: observed.json records `printoutNameShown: true` and the README says "the printout carries the patient name: yes (the synthetic name)". So every captured printout shows a synthetic name and no token. The token is visible only on the result panel (app bar "patient token SYN-..."; recorded as `patientToken`). Printouts exist only for fee steps whose panel offers Print and whose Save was done; BLOCKED and UNPRICED answers and the dated steps (S44, S36, S29, S46) have none.
8. **Pinned numbers** (tester's side): rows 1-67 byte-pinned on id/slug/group/kind/system/expected against `e3a53d6828`; group K is steps 68-78 and read only; `BASE_STEPS=67`; "rows after 67 must be K"; "exactly one K directly before F".

## 1. Goal and non-goals

**Goal.** Extend the generated walkthrough so that (a) for every fee scenario the insurer's view is shown: the Claims list searched by the patient token, then the claim's page; (b) every scenario whose result is not CLEARED shows the insurer's claim-level decision (Approve, Hold or Decline, with a reason) and its audit record; (c) the four work-queue tasks are decided on the task the scenario's own check created (S34 approve, S38 decline, S39 decline, S40 approve) and the queue afterwards is shown. Everything is captured live, asserted against the real UI, recorded in `observed.json` and rendered into README and PDF.

**Non-goals.** No module (PHP) or OmniSyn-clone change; no e-LOG decisions (Screen 7 stays read only, step 34); no decisions on seeded tasks; no re-check after a decision; no claim-level decision on CLEARED claims (visual check only); no renumbering of steps 1-78; no weakened assertion; no hand-edited `observed.json`.

## 2. Design

### 2.1 Task decisions (existing steps 22, 29, 31 keep their positions)

| Task | Answer | Reason (synthetic) | Why | After (asserted) |
|---|---|---|---|---|
| S34 CONFIRM_ACCIDENT, step 22 | "Yes - work accident" | "Walkthrough: the accident is a work accident (synthetic data)" | S35 (step 23) is "confirmed" and resends CONFIRMED | task APPROVED, accident CONFIRMED |
| S38 MOM_RULING, step 29 | "Decline" | "Walkthrough: MOM ruled the injury not work-related (synthetic data)" | employer dispute upheld; nothing later uses `WICA-P06-DISPUTED` | task DECLINED, accident DISMISSED |
| S39 MEDICAL_OFFICER, step 29 | "Decline" | "Walkthrough: work causation not established, degenerative condition (synthetic data)" | chronic wear and tear is what the officer rules out | task DECLINED, accident DISMISSED |
| S40 ADJUSTER_REVIEW, step 31 | "Approve" | "Walkthrough: incident report verified (synthetic data)" | late presentation is paid in parallel; verified is the normal result | task APPROVED, accident unchanged (CONFIRMED) |

`scenarios.json` rows 22/29/31: each `tasks` entry gets `scenario`, `answer`, `reason`, `expectAfter` (task state, accident status; source named: `hitl.ts accidentStatusAfter`, `consequences.ts`); id/slug/group/kind/system/expected unchanged. `runQueueStep`: resolve the task from the check's claim (claim reference kept in a per-process map and in observed.json), open the claim page without picture, read `hitl_task_ref`, require PENDING and the expected type, select it in the queue, write the reason, take the input picture, press the button, wait for the notice naming that task, record `taskRef`, `taskType`, `answer`, `decision`, `claimRef`, `seededSiblingsPending`. A missing claim reference throws (group G must run as a whole); no fallback to the oldest task.

### 2.2 New group L "The insurer in OmniSyn", appended as steps 79 and later

Why appended: step numbers are positions and file names; inserting would renumber 1-78 and break pins and cross-references. Rejected: inline steps inside each group (same renumbering); folding into K (K is read only, opt-in, own pair).

Rows (system `omnisyn-backoffice`, group `L`, contiguous after K; run order `H J A B I C D E G L K F`, K stays opt-in, L in the default run after G and before F):

1. **One row per fee scenario** (kind `claimview`, screen 4, id `claim-<scenario id lowercased>`, slug `omnisyn-claim-<scenario slug>`; N = count of `kind: fee` rows, 51 when planned; excluded: `replay-late-1` (skipped, no claim), S41 (gap)). Two PNGs:
   - **input**: Claims list (Screen 4), Source filter OPENEMR, search box holding the **patient token** (what the insurer reads from the bill), the claim's row visible. The scenario's claim is picked among the patient's rows by its claim reference (from the fee step's record); the capture asserts that row is on the page (page size 50) and, if it is not, fails.
   - **output**: CLEARED claim (18 of 51): the claim page (`/claims/<ref>`), visual check only. Non-CLEARED claim (33 of 51): the claim page **after** the insurer's decision, showing "Recorded decision".
2. **`queue-after-decisions`** (screen 6, read only): the work queue after steps 22, 29, 31.
3. **`audit-after-decisions`** (screen 3, read only): the audit trail filtered by Action, input `ADJUDICATION_DECLINED`, output `ADJUDICATION_APPROVED`; the `ADJUDICATION_HELD` and the four `HITL_*` rows are read from the loaded rows and asserted (no extra picture).

New steps = N + 2 (53 now); new step PNGs = 2 x (N + 2) (106 now); total steps 78 + N + 2 (131 now); printout pictures unchanged (`printoutPlan` reads steps 5-67 only). Each PNG stays under the 400 KiB limit pinned by the checks.

Per claim row, always: before any action read the claim page; assert `adjudication` is null (one decision per claim; if a claim already has one, fail "already decided", never press a second time), member token = the scenario patient's token, `source` OPENEMR, claim type, stored status = the panel's `observedStatus`, claimable total = the panel total. Decision rows also: type the reason, press the button, wait for "Recorded decision" naming the audit ref, reload the page data, assert the stored status is **unchanged** and the accident status is unchanged by the decision. Count writes with `beginReadOnly()/decisionsSince()`: view rows expect 0 and no other writes; decision rows expect exactly 1 decision and no other writes.

#### Token link (needs Q1)
Each row asserts: the token the clerk's result panel shows (`patientToken`, already recorded) equals the claim's member token, and the token used in the search is that token. The assertion "the token **printed on the bill** equals the member token" needs the token on the printout, which it is not (F-TOKEN). Until the user picks an option in Q1, rows record `tokenOnPrintout: false` (or `null` with the existing skip reason when there is no printout) and the README says plainly that the printouts of this walkthrough show the name, so the token link is shown from the panel. The README must not claim the bill shows the token.

### 2.3 Claim-level decisions: every non-CLEARED fee scenario (33 of 51)

Key: the scenario's expected status from `scenarios.json` (`expected.status`); the capture also asserts the observed panel status equals it (existing judge). Counts by status: BLOCKED 5, REFERRED 3, STATUTORY_OVERRIDE 1, UNPRICED 1, ADVISORY 23 = 33. CLEARED (visual check only, 18): S01, S12, S44, S33, S35, S22, S26, S04, S05, S06, S09, S14, S19, S23, S27, S32, S43, S46. Result: **12 Approve, 10 Hold, 11 Decline**. The reason text is generated per scenario in `scenarios.json` (`claimDecision: { decision, reason }`, always ending "(synthetic data)") and recorded; rationale below comes from the scenario title and error code in `scenarios.json`.

| Decision | Scenarios and why |
|---|---|
| **Approve** (12) | S34 BLOCKED (accident now confirmed on Screen 6, so the accident gate allows Approve); S18 STATUTORY_OVERRIDE (statutory split pays regardless, ERR-09); S03 (two corrections were applied by the system); S07 (MSP ranking applied, ERR-05); S11 (CDMP complex, shortfall shown); S15 (named doctor, priced without the subsidy, ERR-36); S21 and S28 (tiered cap over two scopes, ERR-17); S30 (band 5B day surgery, advisory only); S31 (oncology line items, ERR-23); S36 (cap spill priced with corporate and cash parts, ERR-29, accident CONFIRMED); S40 (late presentation, adjuster approved the task) |
| **Hold for review** (10) | S08 BLOCKED (guardian is missing, ERR-14); ERR-18 BLOCKED (bill above the approved e-LOG amount, needs the payer's e-LOG decision); UNPRICED (site-local code, no published cap, ERR-05); S10 (enrolled clinic unconfirmed, ERR-12); S16 (non-CHAS GP referral to verify, ERR-36); S24 (depleted MediSave, shortfall to a social worker); S29 (repeat screening inside 10 years, ERR-35); S42 (tenure inside the wait, ERR-07); S45 and S48 (sub-limit exhausted or exceeded, ERR-37) |
| **Decline** (11) | S02 BLOCKED (screening under the age gate, ERR-03); ERR-15 BLOCKED (named doctor, ERR-15); ERR-25 REFERRED (another payer paid in full); S38 and S39 REFERRED (accident dismissed by the task decision, so the work-injury claim is not payable); S13 (plain X-ray excluded, ERR-06); S17 (acute visit on a chronic scheme, ERR-04); S20 and S47 (first-treatment window missed, ERR-34); S25 (pre-existing exclusion, ERR-08); S37 (WICA window expired, ERR-30) |

If a scenario's observed status differs from `expected` (the live API can diverge, see `recordedLive`), the capture reports it as today and the decision for that row still follows the table; the table is data in `scenarios.json`, so the user can change a decision without code changes.

### 2.4 Ordering and what a decision can affect
- Claim-level decisions are **audit only**: they cannot change the stored claim, the accident, tasks, usage, CDMP balances or any later check's answer. They are still placed after every check (group L is after G and before F), and after the task decisions: S34/S36/S40 Approve needs the live accident CONFIRMED (S34 after step 22, S36 and S40 are CONFIRMED already); S38/S39 are declined after steps 29 changed their accident to DISMISSED. Approve is never planned on an UNCONFIRMED or DISPUTED accident (would be a 409).
- Task decisions change accidents (only the four accidents above); no later step uses `WICA-P06-DISPUTED`, `-CHRONIC` or `-LATE`; S35 resends CONFIRMED for `-WRIST`; groups I, J and F use other accidents or none.
- Two scenarios with identical content share one claim (idempotency). The capture verifies at start that no two decision rows resolve to the same claim reference and fails if they do (one decision per claim); view-only rows may share.
- **Group K** stays read only on its **own pair**; L never runs on K's pair (K's step 76 records `decisionRecorded: false` and `decisionsPosted: 0`, and needs S34 unchecked before it). K's S34 claim pages are therefore unaffected. K's functions are not touched.
- **Group F** runs after L: step 39 (Screen 3, "only the skipped check") will now sit in an audit trail that also holds `ADJUDICATION_*` and `HITL_*` rows; its text and pins must be checked (R3). `reset-demo` runs after everything.
- L's decisions are not repeatable: a second L run on the same pair fails on the "already decided" assertion for the first decision row and posts nothing. Re-running G on the same pair fails (task already decided). Use a fresh pair per full run.

### 2.5 Capture, generator and text changes
- `capture.mjs`: record `claimRef`, `claimRefSource` and `patientToken` in every fee record (`runFeeStep`, `runPrintoutAfterSave`), plus `tokenOnPrintout`; new functions `runGroupL`, `runClaimViewStep`, `runQueueAfterStep`, `runAuditAfterStep` (separate from K's, reusing `openClaims/searchClaim/openClaim/openQueue/openAudit/filterAudit`); a claim-decision helper (new web method, name not matching the K read-only pins); `validateConfig`: add `L` to `GROUP_ORDER`, `OUT_OF_FILE_ORDER`, `BACKOFFICE_GROUPS`, `APPENDED_GROUPS`; require one claimview per fee row, every non-CLEARED expected status to carry a `claimDecision`, every CLEARED row none, no duplicate claim among decision rows, `expectAfter` on task entries; update `USAGE`. Missing claim reference on a panel (BLOCKED, UNPRICED have no Print button) fails with a clear message; fallback only by token + type + gross when exactly one list row matches, recorded as `claimRefSource: "list"`.
- `omnisyn-web.mjs`: a method that types the reason and presses Approve / "Hold for review" / Decline on a claim page and waits for the recorded decision; no new allowed path.
- `render-readme.mjs`: group L heading between K and F; branches for `claimview` (before the generic backoffice branch, which prints Screen 3 text), `queue-after-decisions`, `audit-after-decisions`; backoffice screen 6 text with answer, reason, "task of the check; seeded sibling left pending"; table "Every claim as the insurer sees it" (scenario, token, claim ref, OmniSyn status, decision, reason, audit ref, status before and after); in each fee step a derived link "insurer view: step NN"; coverage rows get the step number derived from `scenarios.json` (no typed numbers); a missing field stops the render.
- `readme-text.json`: texts for steps 22, 29, 31, group L, the three new step kinds, F-TOKEN wording, "a claim decision is audit only; the stored claim and later checks do not change". Wording "Steps 75 to 78 post no decision" stays; add "decisions are posted only in steps 22, 29 and 31 (Screen 6 tasks) and in the claim steps of group L that carry a decision (Screen 4); all other steps send no decision".
- `coverage.json`: edit only rows whose text says approved (S34, S38, S39, ERR-27).
- `README.md` hand-written parts outside the BEGIN/END markers: Screen table (Claims and Audit rows add L steps), allow-list sentence, run command `for g in H J A B I C D E G L F`, group K/L paragraphs. `make-pdf.mjs`: no logic change expected; PDF bigger and longer.

## 3. Acceptance criteria

Run from `docs/omnisyn/walkthrough/capture/` unless noted. N = count of `kind: fee` rows; D = count of fee rows whose expected status is not CLEARED (33 when planned).

1. `node capture.mjs --check` exits 0 and prints 78 + N + 2 steps.
2. `scenarios.json`: rows 1-78 keep id, slug, group, kind, system, expected as at the branch start; rows 79 onward are group `L`: N `claimview` rows (fee-row order), then `queue-after-decisions`, then `audit-after-decisions`. Every fee row with a non-CLEARED expected status has `claimDecision` (decision in APPROVED, HELD, DECLINED; non-empty reason ending "(synthetic data)"); CLEARED rows have none; the counts of the three decisions are as in 2.3 unless the user changed them.
3. Task decisions in `scenarios.json`: S34 "Yes - work accident", S38 "Decline", S39 "Decline", S40 "Approve", each with its own reason and `expectAfter`.
4. On a fresh pair the live run `for g in H J A B I C D E G L F` exits 0 for every group (no `PROBLEM` line).
5. `observed.json` steps 22, 29, 31: each task record's `decision` equals the expected state, `taskRef` equals the `hitl_task_ref` of the check's claim, the notice names that task, and `taskRef` is not in `seededSiblingsPending`.
6. In OmniSyn after the run: the four tasks of the checks are APPROVED, DECLINED, DECLINED, APPROVED as in 2.1; accidents `-WRIST` CONFIRMED, `-DISPUTED` DISMISSED, `-CHRONIC` DISMISSED, `-LATE` CONFIRMED; four seeded tasks still PENDING; audit trail holds 2 `HITL_APPROVED` and 2 `HITL_DECLINED` rows by the session user.
7. For every fee row: `screenshots/<NN>-omnisyn-claim-<slug>-input.png` and `-output.png` exist (NN from 79); the record has `searchedBy` equal to the patient token, `claimRef` equal to the one recorded on the fee step, `memberToken` equal to the panel's `patientToken`, `source: "OPENEMR"`, `matchesPanel: true`, `adjudicationBefore: null`.
8. For each of the D decision rows the record has `claimDecision.decision` and `reason` as in `scenarios.json`, `statusBefore` equal to `statusAfter` (the stored claim status), `accidentStatusBefore` equal to `accidentStatusAfter`, `adjudicationAfter` with the same decision and reason, a non-empty `auditRef` (the audit ref the claim page shows), `decisionsPosted: 1`, `otherWrites: 0`. For the N - D CLEARED rows: `claimDecision` absent, `decisionsPosted: 0`, `otherWrites: 0`.
9. `audit-after-decisions` record: rows read from the Audit screen contain exactly D `ADJUDICATION_*` rows (one per decision row, with the same audit refs as step 8 and actions matching the decisions: 12/10/11 unless changed) and the four `HITL_*` rows; chain status recorded.
10. `queue-after-decisions` record: none of the four decided task refs is pending; the seeded siblings are; `decisionsPosted: 0`.
11. Token: every claimview record carries `tokenOnPrintout` as `true`, `false` or `null` with the printout skip reason; the README states what it is. If the user picks option A or C of Q1, every claimview row whose scenario has a printout records `tokenOnPrintout: true` and `printoutToken` equal to `memberToken`.
12. Total PNGs in `screenshots/` = 2 x (78 + N + 2) + the existing printouts; every PNG under 400 KiB; `screenshots-dropdown/` still 5 files.
13. `node render-readme.mjs --check`, `node make-pdf.mjs --verify`, `node make-pdf.mjs --check` exit 0; README has one `### Step NN` per step in order, group L heading between K and F, the table "Every claim as the insurer sees it" has N rows, each fee step links its insurer-view step, the text of steps 22/29/31 states answers and reasons, and the README says that decisions are posted only in steps 22, 29, 31 and the decision rows of group L.
14. `npx eslint capture/*.mjs` 0 errors; secrets scan (key, id, base URL) of `docs`, `tests`, `tmp`, PNGs finds nothing.
15. `cd tests/Tests/Isolated/Modules/OmniSyn/acceptance/walkthrough && node run-all.mjs` exits 0 after the tester's updates (section 4).
16. `node capture.mjs --group K` on its own fresh pair still exits 0, 11 steps, `decisionsPosted` 0, no adjudication on its claim pages.
17. Second run of `--group L` on the same pair exits 1 on "already decided" before posting anything (the count of `ADJUDICATION_*` rows in OmniSyn is unchanged); second run of `--group G` exits 1 and decides nothing.

## 4. File ownership

| Role | May edit | Must not edit |
|---|---|---|
| Engineer | `docs/omnisyn/walkthrough/capture/capture.mjs`, `omnisyn-web.mjs`, `render-readme.mjs`, `scenarios.json`, `readme-text.json`, `coverage.json`, `make-pdf.mjs` only if a gate needs it; hand-written README parts outside the markers | `tests/**`, `acceptance/**`, `.claude/**`, evaluator configs, generated `observed.json`/`screenshots*/`/PDF by hand, module PHP and templates, the OmniSyn clone |
| Tester | `tests/Tests/Isolated/Modules/OmniSyn/acceptance/walkthrough/*` (`lib.mjs`, `checks.mjs`, `checks-k.mjs`, new `checks-l.mjs`, `run-all.mjs`) | `docs/omnisyn/walkthrough/**`, product source; does not read the engineer's report |
| Orchestrator | live capture on throwaway stacks, gates, lane checks, `render-readme.mjs`, `make-pdf.mjs`, `.claude/skills/omnisyn-walkthrough/SKILL.md` (counts, run order, L, traps) | |

### Pins the tester must update (grep to confirm)
- `lib.mjs`: add `L_GROUP`, `K_END = 78`, `kRows()` (group K only) and `lRows()`; `BASE_STEPS` stays 67.
- `checks-k.mjs`: everything built on `kRows()` (line 95 means "rows after 67", now includes L): k2_rows 170-190, roles, trail steps, README K heading and "directly before F", `steps78 = slice(0, 78)` and the PNG count 311-340 (total must count L steps), 400 KiB check ~387, size totals ~526, PDF size rule 1916-1927, `decisionsPosted: 0` checks 1226-1233; restrict to group K. The read-only function scan 1476-1514 stays about K's functions and `openClaims/searchClaim/openClaim`; new web methods must not be named like those.
- `checks.mjs`: c2 207-239 ("rows after 67 not group K"), README step order (K block then L before first F), "exactly one K directly before F" (add L), `GROUP_ORDER`/`NEW_GROUPS`, group-of-step map (`## L.`), PNG formula 264; c8 972-1058: `kBack` now includes L (observed screen equality; screens 4, 6, 3), the six pinned back-office steps 22,26,29,31,34,39 stay, task checks 1010-1040 also assert decision equals the scenario's `answer` and the task is not a seeded sibling; line 1752 maps observed records to scenarios by id (`claim-...` ids must be mapped or skipped); L ids must not equal demo scenario ids (checks-k 183); README pins on "approved"/"Approve" wording of steps 22/29/31; any pin on step 39's text or the audit `chain` string (R3).
- New `checks-l.mjs` registered in `run-all.mjs`: criteria 2, 3, 5, 7-13 and 17 (from `scenarios.json`, `observed.json`, PNG folder, README; no knowledge of code), including a read-only-ness check: no decision click in `runClaimViewStep` for CLEARED rows.

## 5. Invariants at risk

- Engineer never edits tests or evaluators: lane check. Assertions are never weakened; missing fields stop the render.
- **Group K read only** and its allow-list: L adds no path; separate functions; K never shares a pair with L.
- **Decisions only where planned**: exactly 4 task decisions and D claim decisions; counted by `decisionsSince`/audit rows (criteria 6, 8, 9). A stray decision or a second decision on a claim fails the run.
- Secrets: `site.shot` masks and asserts on every picture; scan in criterion 14.
- Synthetic data only: reasons say so; no real names. The printouts show the synthetic name (F-TOKEN), unchanged.
- Throwaway Docker, fresh stacks, no reuse (AGENTS.md). No module/core code touched; if Q1 option C is chosen, module boundary, strict types, PHPStan, Twig render fixtures and the "patient name appears here and nowhere else" comment of the template are in play and that becomes its own pipeline.

## 6. Runtime estimate (an estimate; replace by the first measured run)

Sources: about 70 min for the full run and about 5 min for K's 11 steps (SKILL). A view row is two page loads, one search settle, two screenshots (about the cost of K's steps 75/76, say 10-20 s); a decision row adds typing, a click and a refetch wait (about 5-10 s). So N rows of 10-20 s plus D x 5-10 s, plus the queue and audit steps: roughly 12-25 min added to the full run, now about 85-95 min; L alone about the same added time. The engineer reports the measured seconds per row. PDF size and page count grow with 106 more PNGs (each under 400 KiB); the PR states the size.

## 7. Risks

- **R1 Fresh pairs only.** H, J, I, C, G and the decisions of L cannot be repeated on a used pair (visit per patient per day, usage, one-shot tasks, one decision per claim by the walkthrough's own rule). A failed run is redone on a new pair; never skip an assertion to get green.
- **R2 Claim reference missing** on some panels (BLOCKED, UNPRICED, Save-blocked S02): handled by 2.5; report each use of the token fallback.
- **R3 Step 39 and the audit trail.** F's step 39 shows the audit trail with L's `ADJUDICATION_*` rows; check its text, `chain` record and any pin before accepting the run.
- **R4 Seeded tasks** may be absent in another seed version: `seededSiblingsPending` can be empty; record, do not fail. `hitl_task_ref` may not be in the claim response: use the fallback and record `taskRefFrom`.
- **R5 Patient with many claims.** SYN-P01 has the most claims; the list page is 50 rows, newest first; if the claim is not on the page the step fails (add a "next page" or narrow with the claim-type filter only if that happens).
- **R6 A decision's audit row hash chain**: the audit chain status is recorded; a broken chain fails the run.
- **R7 Observed status differing from `expected`** (live divergences listed under `recordedLive`): the decision still follows the table; the README shows both.
- **R8 `superuser.sg` may lack `s4.adjudicate`** in some OmniSyn builds: the capture fails with a clear message on the first decision row.
- **R9 Larger README and PDF**: 131 steps; the PDF may exceed what reviewers expect; state size in the PR.

## 8. Remaining questions for the user

- **Q1 (token on the bill, from F-TOKEN).** The printouts show the synthetic name and never the token, because `demo_clerk` has the OpenEMR demographics permission; the template prints the token only when the name is not allowed. Options, not decided here: **A** (no module change) capture the printouts with a clerk who lacks `patients:demo` (needs such a user in the provisioning, or created by the capture as admin, and the printout capture of group B-J re-done with that login; the token then shows with a blank name line; unverified whether any current demo user lacks the permission); **B** (no module change) keep the printouts as they are and show the token link from the result panel only, with the README saying so (what this plan does by default); **C** (module change) always print the token on the bill, for example a "Patient token" line under the name, in `patient_estimate.html.twig` and `PrintViewModel`, with the Twig fixtures and tests updated, and the template comment "the name appears here and nowhere else" revisited; it needs its own full pipeline. Which one?
- **Q2.** Is the claim-level decision table in 2.3 (12 Approve, 10 Hold, 11 Decline) acceptable, in particular Approve on S34 (BLOCKED, stale after the task was approved) and S36/S40, and Decline on S38/S39/S37? It is data in `scenarios.json`, so it can be changed later.
- **Q3.** Should a Hold be followed by a second decision (Hold then Approve) on one claim to show the "latest decision wins" behaviour? The plan keeps one decision per claim.
