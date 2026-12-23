# Plan: walkthrough shows every claim in OmniSyn, found by the token on the bill, with the insurer's decisions

Branch: `docs/omnisyn-walkthrough-new-panel`, which sits on PR #41 (branch `feat/omnisyn-print-token`) and PR #40 (the redesigned panel). Scope: `docs/omnisyn/walkthrough/` (generator code and text) and the acceptance checks. No module PHP changes in this task.

Story (from the user): the patient takes the printed bill and ID to the insurer; the bill shows the unique patient token; the insurer looks the claim up in OmniSyn Claims (Screen 4) by that token; most claims are a visual check; where a person is needed the insurer decides on the claim (Screen 4) or, for work-injury holds, on the work-queue task (Screen 6).

## 0. Facts

Read from `/home/ubuntu/workspace/omnisyn-poc-local/src` (read only), the module and the walkthrough code.

1. **Screen numbers.** Claims is **Screen 4** (`/claims`, `/claims/<ref>`); Screen 3 Audit; Screen 6 Work Queue; Screen 7 e-LOG. Decided: use Screen 4.
2. **Task decisions (Screen 6)** (`QueueScreen.tsx`, `consequences.ts`, `engine/src/hitl.ts`). Only four fee scenarios raise a task, from `evaluateWorkInjury` only, one per type: S34 (step 21, CONFIRM_ACCIDENT, accident `WICA-P06-WRIST`), S38 (27, MOM_RULING, `WICA-P06-DISPUTED`), S39 (28, MEDICAL_OFFICER, `WICA-P06-CHRONIC`), S40 (30, ADJUSTER_REVIEW, `WICA-P06-LATE`). Decision steps today: 22, 29, 31 (not 52-58). Reason required (1-500 characters). Buttons: "Yes - work accident"/"No - personal" for CONFIRM_ACCIDENT, otherwise "Approve"/"Decline". One decision per task (second attempt 404). APPROVED sets the accident CONFIRMED, DECLINED sets it DISMISSED, except ADJUSTER_REVIEW, which never changes the accident. The stored claim status is not recomputed. Audit rows `HITL_APPROVED` / `HITL_DECLINED`.
3. **Seeded sibling tasks.** The OmniSyn demo seed raises one pending task per type for exactly these four accidents. The current `runQueueStep` uses `findTask(accidentRef)` = the oldest pending task = the seeded one, so today the walkthrough decides the seed's task and leaves the check's own task pending (observed.json holds HITL-...-0001 to 0004). Fix: decide the check's own task (`claim.response.detail.hitl_task_ref` on the claim page, set by `engine/src/validate.ts`; fallback: newest pending task of that accident and type). Seeded siblings stay pending and are not decided (decided by the user).
4. **A check can overwrite the accident** (`resolveAccident`): S35 sends CONFIRMED, so S34 must stay APPROVED.
5. **Claim-level decision (Screen 4)** (`ClaimDecision.tsx`, `api/routes/claims.ts` `claimDecision`, `contracts/claims-read.ts`, `codes.ts`):
   - Needs capability `s4.adjudicate` (without it no controls exist); verify on the first run that `superuser.sg` sees the form.
   - Buttons **"Approve"**, **"Hold for review"**, **"Decline"** (API values APPROVED, HELD, DECLINED). A reason is required for all three (1-500 characters; buttons disabled while empty). `POST /api/claims/<ref>/decision`.
   - Any stored status accepts any action. Only gate: Approve is hidden, and refused 409 `ACCIDENT_UNRESOLVED`, while the claim's **live** accident status is UNCONFIRMED or DISPUTED.
   - Effect: **audit only.** One sealed audit row `ADJUDICATION_<decision>` (actor PAYER; payload claim_ref, decision, reason, decided_by, actor_role) and nothing else: no change to the stored claim status, accident, tasks, usage, or later checks (no engine code reads `ADJUDICATION`). The claim page then shows "Recorded decision: <decision> by <user> at <time>: <reason> (<audit_ref>)" (`data-testid=s4-recorded`); the latest decision is shown.
   - **Not one-shot** (OmniSyn's own tests do HELD then APPROVED), so the walkthrough enforces one decision per claim itself.
   - Screen 3's Action filter lists the three actions (`KNOWN_AUDIT_ACTIONS`).
6. **Claims helpers** exist in `omnisyn-web.mjs` (`openClaims`, `searchClaim(text)` by claim ref or **member token**, `filterClaims('Source','OPENEMR')`, `latestClaims`, `openClaim(ref)`); list page size 50, newest first; `/claims` is allow-listed. Group K already compares each claim's claimable total and known total on Screen 4 with the panel (the "Known total comparison"); L reuses that rule.
7. **Token on the bill is now printed (decided Q1, option C; PR #41).** The module always prints the patient token on the cost estimate: element `code.omnisyn-est-token-value` inside a `.omnisyn-est-token` box, label "Patient token", whether or not the name is shown (the name still shows for `demo_clerk`). `runPrintoutAfterSave` already opens each printout's html in a page of the same browser context (`photographPrintout`); the capture reads the token from that DOM. Printouts exist only for fee steps whose panel offers Print and that were saved; BLOCKED and UNPRICED answers and the dated steps (S44, S36, S29, S46) have none, and the README says why (existing skip reasons).
8. **The capture script already reads the redesigned panel (PR #40)**: `readStatus`/`panelFigures` use the new DOM (`.omnisyn-bill`, `.omnisyn-claimable-value`, `.omnisyn-refresh-claim[data-claim-ref]`, `.omnisyn-appbar-token`, MAF-aware figures). No selector rework is part of this task.
9. **Pins** (tester's side): rows 1-67 byte-pinned on id/slug/group/kind/system/expected against `e3a53d6828`; group K is steps 68-78 and read only; `BASE_STEPS=67`; "rows after 67 must be K"; "exactly one K directly before F".

## 1. Goal and non-goals

**Goal.** Recapture the whole walkthrough (printouts and panels changed) and extend it so that (a) for every fee scenario the insurer's view is shown: the Claims list searched by the patient token read from that scenario's printout, then the claim's page; (b) every non-CLEARED scenario shows the insurer's claim-level decision (Approve, Hold or Decline, with a reason) and its audit record; (c) the four work-queue tasks are decided on the task the scenario's own check created (S34 approve, S38 decline, S39 decline, S40 approve) and the queue afterwards is shown. Captured live, asserted against the real UI, recorded in `observed.json`, rendered into README and PDF.

**Non-goals.** No module or OmniSyn-clone change; no e-LOG decisions (Screen 7 stays read only, step 34); no decisions on seeded tasks; no re-check after a decision; no second decision after a Hold; no claim-level decision on CLEARED claims (visual check only); no renumbering of steps 1-78; no weakened assertion; no hand-edited `observed.json`.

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

Rows (system `omnisyn-backoffice`, group `L`, contiguous after K; run order `H J A B I C D E G L K F`; K stays opt-in and runs on its own pair; L is in the default run after G and before F):

1. **One row per fee scenario** (kind `claimview`, screen 4, id `claim-<scenario id lowercased>`, slug `omnisyn-claim-<scenario slug>`; N = count of `kind: fee` rows, 51 when planned; excluded: `replay-late-1` (skipped, no claim), S41 (gap)). Two PNGs:
   - **input**: Claims list (Screen 4), Source filter OPENEMR, search box holding the **token read from that scenario's printout** (what the insurer reads on the bill; for a scenario without a printout, the token of the result panel, recorded as `tokenSource: "panel"` with the printout skip reason). The scenario's claim is picked among the patient's rows by its claim reference from the fee step's record; the capture asserts that row is on the page (page size 50) and fails if not.
   - **output**: CLEARED claim (18 of 51): the claim page (`/claims/<ref>`), visual check only. Non-CLEARED claim (33 of 51): the claim page **after** the insurer's decision, showing "Recorded decision".
2. **`queue-after-decisions`** (screen 6, read only): the work queue after steps 22, 29, 31.
3. **`audit-after-decisions`** (screen 3, read only): the audit trail filtered by Action, input `ADJUDICATION_DECLINED`, output `ADJUDICATION_APPROVED`; the `ADJUDICATION_HELD` and the four `HITL_*` rows are read from the loaded rows and asserted (no extra picture).

New steps = N + 2 (53); new step PNGs = 2 x (N + 2) (106); total steps 78 + N + 2 (131). The recapture also replaces every existing PNG, including the printout pictures (same file names; the printout count is derived from the run, as today). Each PNG stays under the 400 KiB pinned limit.

Per claim row, always: read the claim page first; assert `adjudication` is null (one decision per claim; if present, fail "already decided" and post nothing), the claim's member token equals the token found on the printout (or panel, see above), equals the panel token of the check, `source` OPENEMR, claim type, stored status = the panel's `observedStatus`, claimable total and known total = the panel figures (the rule K uses; null stays null). Decision rows also: type the reason, press the button, wait for "Recorded decision" with the audit ref, reload the page data, assert the stored claim status and the accident status are **unchanged** by the decision. Count writes with `beginReadOnly()/decisionsSince()`: view rows expect 0 decisions and no other writes; decision rows exactly 1 decision and no other writes.

#### Token link (decided)
Record per fee step (in `runPrintoutAfterSave`, where the printout html is already opened): `tokenOnPrintout` (true when `.omnisyn-est-token code.omnisyn-est-token-value` exists with a non-empty text), `printoutToken` (its text), and assert it equals the panel's `patientToken` (`.omnisyn-appbar-token`) of the same check; mismatch is a `PROBLEM`. Scenarios without a printout record `tokenOnPrintout: null`, `tokenSource: "panel"` and the skip reason. Group L reads these from observed.json and fails when a scenario that has a printout lacks `printoutToken`.

### 2.3 Claim-level decisions: every non-CLEARED fee scenario (33 of 51), accepted by the user

Key: the scenario's expected status in `scenarios.json` (`expected.status`); the capture also asserts the observed panel status equals it (existing judge). By status: BLOCKED 5, REFERRED 3, STATUTORY_OVERRIDE 1, UNPRICED 1, ADVISORY 23 = 33. CLEARED (visual check only, 18): S01, S12, S44, S33, S35, S22, S26, S04, S05, S06, S09, S14, S19, S23, S27, S32, S43, S46. Result: **12 Approve, 10 Hold, 11 Decline**. Reason text per scenario lives in `scenarios.json` (`claimDecision: { decision, reason }`, ending "(synthetic data)").

| Decision | Scenarios and why |
|---|---|
| **Approve** (12) | S34 BLOCKED (accident now confirmed on Screen 6, so the accident gate allows Approve); S18 STATUTORY_OVERRIDE (statutory split pays regardless, ERR-09); S03 (two corrections applied by the system); S07 (MSP ranking applied, ERR-05); S11 (CDMP complex, shortfall shown); S15 (named doctor, priced without the subsidy, ERR-36); S21 and S28 (tiered cap over two scopes, ERR-17); S30 (band 5B day surgery, advisory only); S31 (oncology line items, ERR-23); S36 (cap spill priced with corporate and cash parts, ERR-29, accident CONFIRMED); S40 (late presentation, adjuster approved the task) |
| **Hold for review** (10) | S08 BLOCKED (guardian missing, ERR-14); ERR-18 BLOCKED (bill above the approved e-LOG amount, needs the payer's e-LOG decision); UNPRICED (site-local code, no published cap, ERR-05); S10 (enrolled clinic unconfirmed, ERR-12); S16 (non-CHAS GP referral to verify, ERR-36); S24 (depleted MediSave, shortfall to a social worker); S29 (repeat screening inside 10 years, ERR-35); S42 (tenure inside the wait, ERR-07); S45 and S48 (sub-limit exhausted or exceeded, ERR-37) |
| **Decline** (11) | S02 BLOCKED (screening under the age gate, ERR-03); ERR-15 BLOCKED (named doctor); ERR-25 REFERRED (another payer paid in full); S38 and S39 REFERRED (accident dismissed by the task decision, so the work-injury claim is not payable); S13 (plain X-ray excluded, ERR-06); S17 (acute visit on a chronic scheme, ERR-04); S20 and S47 (first-treatment window missed, ERR-34); S25 (pre-existing exclusion, ERR-08); S37 (WICA window expired, ERR-30) |

If a live status differs from `expected` (see `recordedLive`), the capture reports it as today and the decision still follows the table.

### 2.4 Ordering and what a decision can affect
- Claim-level decisions are **audit only**: no effect on the stored claim, accident, tasks, usage, CDMP balances or later checks. They are still placed after every check (L is after G) and after the task decisions: S34/S36/S40 Approve needs the live accident CONFIRMED; S38/S39 are declined after steps 29 turned their accident DISMISSED. Approve is never planned on an UNCONFIRMED or DISPUTED accident (would be a 409).
- Task decisions change only the four accidents above; no later step uses `-DISPUTED`, `-CHRONIC` or `-LATE`; S35 resends CONFIRMED for `-WRIST`; groups I, J, F use other accidents or none.
- Two scenarios with identical content share one claim (idempotency). The capture verifies at start that no two decision rows resolve to the same claim reference; if they do it fails. View-only rows may share a claim.
- **Group K** stays read only on its **own pair**; L never runs on K's pair (K's step 76 records `decisionRecorded: false`, `decisionsPosted: 0`, and needs S34 unchecked before it). K's functions are not touched.
- **Group F** runs after L: step 39 (Screen 3) will sit in an audit trail that also holds `ADJUDICATION_*` and `HITL_*` rows; check its text and pins (R3). `reset-demo` runs last.
- Decisions are not repeatable: a second L run on the same pair fails at the first decision row ("already decided") and posts nothing; re-running G fails (task already decided). One fresh pair per full run.

### 2.5 Capture, generator and text changes
- `capture.mjs`: in every fee record add `claimRef`, `claimRefSource`, `patientToken`, `tokenOnPrintout`, `printoutToken`, `tokenSource` (`runFeeStep`, `runPrintoutAfterSave`; a step reached by the Save-and-print path records the token from the printout it photographed); new functions `runGroupL`, `runClaimViewStep`, `runQueueAfterStep`, `runAuditAfterStep` (separate from K's; reuse `openClaims/searchClaim/openClaim/openQueue/openAudit/filterAudit`); a claim-decision helper; `validateConfig`: add `L` to `GROUP_ORDER`, `OUT_OF_FILE_ORDER`, `BACKOFFICE_GROUPS`, `APPENDED_GROUPS`; require one claimview per fee row, a `claimDecision` on every non-CLEARED expected status and none on CLEARED, no duplicate claim among decision rows, `expectAfter` on task entries; update `USAGE`. If a panel shows no claim reference (BLOCKED, UNPRICED have no Print button) the L row fails with a clear message; fallback only by token + type + gross when exactly one list row matches, recorded as `claimRefSource: "list"`.
- `omnisyn-web.mjs`: a method that types the reason and presses Approve / "Hold for review" / Decline on a claim page and waits for the recorded decision (name must not match the K read-only pins); no new allowed path.
- `render-readme.mjs`: group L heading between K and F; branches for `claimview` (before the generic backoffice branch, which prints Screen 3 text), `queue-after-decisions`, `audit-after-decisions`; screen 6 text with answer, reason, "task of the check; seeded sibling left pending"; table "Every claim as the insurer sees it" (scenario, token on the bill and where it was read, claim ref, OmniSyn status, decision, reason, audit ref, status before and after); in each fee step a derived link "insurer view: step NN"; coverage rows get the step number derived from `scenarios.json` (no typed numbers); a missing field stops the render.
- `readme-text.json`: texts for steps 22, 29, 31, group L and the new step kinds; "the bill shows the patient token (box 'Patient token'); the insurer finds the claim by it"; "a claim decision is audit only; the stored claim and later checks do not change"; and: "Decisions are posted only in steps 22, 29 and 31 (Screen 6 tasks) and in the group L claim steps that carry a decision (Screen 4); all other steps send no decision." The sentence "Steps 75 to 78 post no decision" stays.
- `coverage.json`: edit only rows whose text says approved (S34, S38, S39, ERR-27).
- `README.md` hand-written parts outside the BEGIN/END markers: Screen table (Claims and Audit rows add L steps), allow-list sentence, run command `for g in H J A B I C D E G L F`, group K/L paragraphs, the line about what the printout shows (now also the token). `make-pdf.mjs`: no logic change expected; PDF bigger and longer.

### 2.6 Run plan for the orchestrator
One fresh pair for the full recapture `for g in H J A B I C D E G L F` (every group is recaptured: panel and printouts changed), one other fresh pair for `--group K`. Two recapture runs of the same group never share a pair. The recapture overwrites all step PNGs and printouts, so the committed PNG diff is the whole folder; back up first (SKILL).

## 3. Acceptance criteria

Run from `docs/omnisyn/walkthrough/capture/` unless noted. N = count of `kind: fee` rows; D = count of fee rows whose expected status is not CLEARED (33 when planned).

1. `node capture.mjs --check` exits 0 and prints 78 + N + 2 steps.
2. `scenarios.json`: rows 1-78 keep id, slug, group, kind, system, expected as at the branch start; rows 79 onward are group `L`: N `claimview` rows (fee-row order), then `queue-after-decisions`, then `audit-after-decisions`. Every fee row with a non-CLEARED expected status has `claimDecision` (APPROVED, HELD or DECLINED; non-empty reason ending "(synthetic data)"); CLEARED rows have none; the decision counts are 12 / 10 / 11 as in 2.3.
3. Task decisions in `scenarios.json`: S34 "Yes - work accident", S38 "Decline", S39 "Decline", S40 "Approve", each with its own reason and `expectAfter`.
4. The live runs exit 0: `for g in H J A B I C D E G L F` on one fresh pair and `--group K` on another (no `PROBLEM` line).
5. `observed.json` steps 22, 29, 31: each task record's `decision` equals the expected state, `taskRef` equals the `hitl_task_ref` of the check's claim, the notice names that task, and `taskRef` is not in `seededSiblingsPending`.
6. In OmniSyn after the run: the four tasks of the checks are APPROVED, DECLINED, DECLINED, APPROVED; accidents `-WRIST` CONFIRMED, `-DISPUTED` DISMISSED, `-CHRONIC` DISMISSED, `-LATE` CONFIRMED; four seeded tasks still PENDING; audit trail holds 2 `HITL_APPROVED` and 2 `HITL_DECLINED` rows by the session user.
7. Token: for every fee step that has a printout picture, the record has `tokenOnPrintout: true` and `printoutToken` equal to its `patientToken`; every other fee step has `tokenOnPrintout: null`, `tokenSource: "panel"` and the printout skip reason. The printout pictures show the "Patient token" box (checked by the capture through the DOM, listed in the record).
8. For every fee row: `screenshots/<NN>-omnisyn-claim-<slug>-input.png` and `-output.png` exist (NN from 79); the record has `searchedBy` equal to `printoutToken` (or the panel token when there is no printout), `claimRef` equal to the fee step's, `memberToken` equal to that token, `source: "OPENEMR"`, `matchesPanel: true` (status, claimable total, known total), `adjudicationBefore: null`.
9. For each of the D decision rows: `claimDecision.decision` and `reason` as in `scenarios.json`, `statusBefore` equal to `statusAfter`, `accidentStatusBefore` equal to `accidentStatusAfter`, `adjudicationAfter` with the same decision and reason, non-empty `auditRef` (as the claim page shows it), `decisionsPosted: 1`, `otherWrites: 0`. For the N - D CLEARED rows: no `claimDecision`, `decisionsPosted: 0`, `otherWrites: 0`.
10. `audit-after-decisions` record: the Audit screen rows contain exactly D `ADJUDICATION_*` rows (one per decision row, same audit refs as criterion 9; 12 APPROVED, 10 HELD, 11 DECLINED) and the four `HITL_*` rows; chain status recorded.
11. `queue-after-decisions` record: none of the four decided task refs is pending; the seeded siblings are; `decisionsPosted: 0`.
12. Total PNGs in `screenshots/` = 2 x (78 + N + 2) + the printouts the run produced (count derived as today); every PNG under 400 KiB; `screenshots-dropdown/` still 5 files.
13. `node render-readme.mjs --check`, `node make-pdf.mjs --verify`, `node make-pdf.mjs --check` exit 0; README has one `### Step NN` per step in order, group L heading between K and F, the table "Every claim as the insurer sees it" has N rows, each fee step links its insurer-view step, steps 22/29/31 state answers and reasons, and the README states that decisions are posted only in steps 22, 29, 31 and the decision rows of group L.
14. `npx eslint capture/*.mjs` 0 errors; secrets scan (key, id, base URL) of `docs`, `tests`, `tmp`, PNGs finds nothing.
15. `cd tests/Tests/Isolated/Modules/OmniSyn/acceptance/walkthrough && node run-all.mjs` exits 0 after the tester's updates (section 4).
16. Group K on its own pair: 11 steps, `decisionsPosted` 0, no adjudication on its claim pages.
17. A second `--group L` on the same pair exits 1 at the first decision row, before posting (the `ADJUDICATION_*` count in OmniSyn is unchanged); a second `--group G` exits 1 and decides nothing.

## 4. File ownership

| Role | May edit | Must not edit |
|---|---|---|
| Engineer | `docs/omnisyn/walkthrough/capture/capture.mjs`, `omnisyn-web.mjs`, `render-readme.mjs`, `scenarios.json`, `readme-text.json`, `coverage.json`, `make-pdf.mjs` only if a gate needs it; hand-written README parts outside the markers | `tests/**`, `acceptance/**`, `.claude/**`, evaluator configs, generated `observed.json`/`screenshots*/`/PDF by hand, module PHP and templates, the OmniSyn clone |
| Tester | `tests/Tests/Isolated/Modules/OmniSyn/acceptance/walkthrough/*` (`lib.mjs`, `checks.mjs`, `checks-k.mjs`, new `checks-l.mjs`, `run-all.mjs`) | `docs/omnisyn/walkthrough/**`, product source; does not read the engineer's report |
| Orchestrator | the live recapture on throwaway stacks (two pairs), gates, lane checks, `render-readme.mjs`, `make-pdf.mjs`, `.claude/skills/omnisyn-walkthrough/SKILL.md` (counts, run order, L, token on the bill, traps) | |

### Pins the tester must update (grep to confirm)
- `lib.mjs`: add `L_GROUP`, `K_END = 78`, `kRows()` (group K only) and `lRows()`; `BASE_STEPS` stays 67.
- `checks-k.mjs`: everything built on `kRows()` (line 95 means "rows after 67", now includes L): k2_rows 170-190, roles, trail steps, README K heading and "directly before F", `steps78 = slice(0, 78)` and the PNG count 311-340 (total counts L steps), 400 KiB check ~387, size totals ~526, PDF size rule 1916-1927, `decisionsPosted: 0` checks 1226-1233; restrict to group K. The read-only scan 1476-1514 stays about K's functions and `openClaims/searchClaim/openClaim`; new web methods must not be named like those.
- `checks.mjs`: c2 207-239 ("rows after 67 not group K"), README step order (K block then L before first F), "exactly one K directly before F" (add L), `GROUP_ORDER`/`NEW_GROUPS`, group-of-step map (`## L.`), PNG formula 264; c8 972-1058: `kBack` includes L (observed screen equality; screens 4, 6, 3), the six pinned back-office steps 22,26,29,31,34,39 stay, task checks 1010-1040 also assert decision equals the scenario's `answer` and the task is not a seeded sibling; line 1752 maps observed records to scenarios by id (`claim-...` ids mapped or skipped); L ids must not equal demo scenario ids (checks-k 183); README pins on "approved"/"Approve" wording of steps 22/29/31; any pin quoting the old printout wording ("carries the patient name", old printout layout, panel text) that the recapture changes; pins on step 39's text or the audit `chain` string (R3).
- New `checks-l.mjs` registered in `run-all.mjs`: criteria 2, 3, 5, 7-13 and 17 (from `scenarios.json`, `observed.json`, PNG folder, README; no knowledge of code), including a read-only check that no decision click exists in the claimview path for CLEARED rows, and a token check (criterion 7) that does not depend on the engineer's field names beyond those listed.

## 5. Invariants at risk

- Engineer never edits tests or evaluators: lane check. Assertions are never weakened; missing fields stop the render.
- **Group K read only** and the allow-list: L adds no path; separate functions; K never shares a pair with L.
- **Decisions only where planned**: exactly 4 task decisions and D claim decisions, counted by `decisionsSince` and audit rows (criteria 6, 9, 10). A stray or second decision fails the run.
- Secrets: `site.shot` masks and asserts on every picture; scan in criterion 14. Synthetic data only: reasons say so; the printouts still show the synthetic name beside the token.
- Throwaway Docker, fresh stacks, no reuse (AGENTS.md). No module/core code touched here.

## 6. Runtime estimate (an estimate; replace by the first measured run)

Sources: about 70 min for the full run H J A B I C D E G F, about 5 min for K's 11 steps (SKILL). The full recapture is that 70 min plus L. A view row is two page loads, one search settle and two screenshots (about the cost of K's steps 75/76, 10-20 s); a decision row adds typing, a click and a refetch wait (5-10 s). So N rows x 10-20 s plus D x 5-10 s plus the queue and audit steps: about 12-25 min for L, total about 85-95 min on pair 1, plus about 5 min for K on pair 2 (stack builds and teardown extra). The engineer reports measured seconds per row. PDF size and page count grow with 106 more PNGs and the whole folder is replaced; the PR states the size.

## 7. Risks

- **R1 Fresh pairs only.** H, J, I, C, G and L's decisions cannot be repeated on a used pair; a failed run is redone on a new pair; never skip an assertion to get green.
- **R2 Claim reference missing** on some panels (BLOCKED, UNPRICED, S02 with Save): handled in 2.5; report each use of the token fallback.
- **R3 Step 39 and the audit trail.** F's step 39 shows the audit trail with L's rows; check its text, `chain` record and pins.
- **R4 Seeded tasks** may be absent in another seed version (`seededSiblingsPending` may be empty: record, do not fail); `hitl_task_ref` may be absent in the claim response: use the fallback and record `taskRefFrom`.
- **R5 Patient with many claims.** SYN-P01 has the most; page is 50 rows newest first; if the claim is not on the page the step fails (then narrow by claim type or page forward).
- **R6 Token not on a printout** (a printout taken before PR #41 code, or a layout change): the fee step fails its token assertion; fix the capture to the real DOM, do not relax it.
- **R7 Observed status differing from `expected`** (`recordedLive` divergences): the decision still follows the table; the README shows both.
- **R8 `superuser.sg` may lack `s4.adjudicate`**: the first decision row fails with a clear message.
- **R9 Larger README and PDF**: 131 steps; the PDF size is stated in the PR. The recapture of all groups lasts longer than one session slot; run in the background with a long timeout.

## 8. Remaining questions

None. Decided by the user: Screen 4; token on the bill (module change done in PR #41), group L finds claims by the token read from the printout; the decision table in 2.3 (12 Approve, 10 Hold, 11 Decline) and the four task decisions; e-LOG read only; seeded tasks stay pending; no re-check; one claim decision per claim.
