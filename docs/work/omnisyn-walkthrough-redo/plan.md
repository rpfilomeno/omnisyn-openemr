# Plan: redo the OmniSyn walkthrough on fresh stacks (seeded code lists, no Screen 1 or Screen 8, class P steps)

Branch `docs/omnisyn-walkthrough-redo`. Docs, capture scripts and screenshots only. No PHP, SQL or module behaviour change.

Note on inputs: `docs/work/omnisyn-walkthrough-class-p/plan.md` (23 steps, 26-48, group G) is not in this worktree or any sibling worktree. This plan is built from the brief and supersedes it. Rule carried over: any step of that plan that used OmniSyn Screen 1 or Screen 8 is dropped.

## 1. Goal and non-goals

**Goal.** Re-capture the whole walkthrough (`docs/omnisyn/walkthrough/`: README, `capture/capture.mjs`, `scenarios.json`, `observed.json`, `screenshots/`) on freshly built stacks so that: (a) the fee-sheet shots show real code descriptions from the seeded lists (TOSP, `OS-*`, ICD10) instead of `OmniSyn demo code 1B`; (b) every action a clerk or plugin takes is done in OpenEMR through the module (fee-sheet panel, Save, settings, outbox retry), never on OmniSyn Screen 1 (clerk) or Screen 8 (plugin simulator), which are debug only; (c) the 14 class P rows of `CLERK_PARITY.md` get their extra steps in the OmniSyn back-office (Screen 6 HITL queue, Screen 7 e-LOG desk, Screen 2 registries, Screen 3 audit) where the module cannot do them, and say "Not performed (module has no such call)" where nothing can be done; (d) the README fresh-volume procedure relies on `OMNISYN_SEED_DEMO=1` seeding the code lists, with no manual dump load.

**Non-goals.** No module, mapping or seed change. No fix for recorded divergences. No use of OmniSyn Screen 1, Screen 8, the integrations page or any page that shows the base URL, integration id or key. No e-LOG request or final bill (the module has no call for them and Screen 1 is forbidden). No true same-key replay (no module call). No docker by sub-agents.

## 2. Design

### 2.1 Code choice (payload-driven)

The module sends a seeded CPT4 line as its band (`FeeSheetMapper::asBands`, short text `TOSP <band>`); HCPCS `OS-*` lines are not TOSP types and are never sent in `tosp_codes`; ICD10 sends `primary_diagnosis` only when the code matches `[A-Z]\d{2}(\.\d{1,4})?`. Therefore:

- A scenario whose payload (`scenarios.json` `codes`, from the OmniSyn fixture) carries `tosp_codes` gets a real TOSP code of the same band, so the OmniSyn answer is unchanged. Band to code is read from `data/catalogue/tosp.json` (field `short` = `TOSP <band>`), and every band must be in `manifest.json` `bands`. Verified at planning time (engineer re-checks): 1B `SA710B`, 2B `SA704B` (or demo `OSD-2B-POLYP`, fee 6200), 2C `SA702B`/`SA706B`, 3A `SA701B`, 3B `SA711B` (or `OSD-3B-KNEESCOPE`, fee 8750), 4A `SA705B`, 5A `SA702R`, 7C `SA724S`. S22 and S26 use `OSD-2B-POLYP` and `OSD-3B-KNEESCOPE` because their fees equal the fixture gross (6200, 8750).
- A scenario without `tosp_codes` gets the matching `OS-*` line from `data/catalogue/services.json` (its `short` field names the claim type or field it serves): S10 `OS-CDMP-SG`, S12 `OS-SCAN-MRI`, S31 `OS-ONC-PEMB`, `OS-ONC-PALB`, `OS-ONC-SVC`, S44 `OS-ACC-CONS`, ERR-25 `OS-SPEC-CI`, S33 `OS-POSTOP`, work-injury steps `OS-WI-CONS`, `OS-WI-PROC` (5000), `OS-WI-XR`. The line only shows the description; the gross still comes from the panel.
- S33: ICD10 `K80.20` (the fixture says `K80.2`; the catalogue has only `K80.20`) plus `OS-POSTOP`. The observed answer is recorded, whatever it is.
- S35: no ICD10 line. The fixture's `S52.5` has no catalogue match, and `S52.501A` fails the diagnosis pattern (letter after the dot) so it would never be sent. The README says so.
- Steps with no code in `scenarios.json` before (S10, S12, S31, S44, ERR-25, S38) now have an `OS-*` line, so no fee-sheet table is empty. The "Steps without a code line" note in the README is removed.

### 2.2 Systems per step

Each step in the README and `scenarios.json` has `system`: `openemr-clerk` (demo_clerk), `openemr-admin` (admin), or `omnisyn-backoffice` with the screen (2, 3, 6, 7). The capture script has an allow-list of OmniSyn web paths: `/login`, `/registries`, `/audit`, `/queue`, `/elog`. Any other path (in particular `/provider`, `/sim/plugin`, `/integrations`) makes it throw before navigating. The string `/provider` or `/sim` must not appear in a navigation call.

OmniSyn web login: the demo-user dropdown if the local stack shows it, else `OMNISYN_WEB_USER` and `OMNISYN_WEB_PASSWORD` from the process environment (names only here; never logged). The role is the demo super-user (holds every capability per the OmniSyn acceptance map) or whichever role may decide the task type; the orchestrator confirms. Base: `OMNISYN_WEB_URL` (local web, port from the stack, not hard-coded in the script).

### 2.3 Step list (README order = screenshot number; each step has `NN-<slug>-input.png` and `NN-<slug>-output.png`)

Group A, setup, `openemr-clerk`, patient SYN-P01 (as today): 01 login picker, 02 patient search, 03 new encounter (dismiss "Happy Birthday"), 04 fee sheet toolbar.

Group B, core, `openemr-clerk` (codes from 2.1; panel and expected status from `scenarios.json`, unchanged):

| NN | Id | Patient | Lines | Panel and fields | Expected |
|---|---|---|---|---|---|
| 05 | S01 | P01 | band 1B | DAY_SURGERY, 2200 | CLEARED |
| 06 | S02 | P01 | band 2C | DAY_SURGERY, 1600, screening Yes, Save | BLOCKED ERR-03, Save blocked |
| 07 | S03 | P01 | bands 2C and 3A | DAY_SURGERY, 4800 | ADVISORY (ERR-01, ERR-17) |
| 08 | S18 | P06 | band 5A | DAY_SURGERY, 3800 | STATUTORY_OVERRIDE (ERR-09) |

Group C, clerk fields, `openemr-clerk`:

| NN | Id | Patient | Lines | Fields | Expected |
|---|---|---|---|---|---|
| 09 | S08 | P09 | band 3B | DAY_SURGERY, 6200 | BLOCKED ERR-14 |
| 10 | ERR-15 | P04 | band 2B | 210, named doctor Yes | BLOCKED ERR-15 |
| 11 | ERR-18 | P01 | band 2B | 6200, approved e-LOG 4800 | BLOCKED ERR-18 |
| 12 | S10 | P03 | `OS-CDMP-SG` | 110, scheme CDMP, SINGLE, enrolled No | ADVISORY (ERR-12) |
| 13 | S12 | P05 | `OS-SCAN-MRI` | SOC_OUTPATIENT, 580, POLYCLINIC, SCAN | CLEARED |
| 14 | S25 | P03 | band 4A | DAY_SURGERY, 5200, exclusion Yes | ADVISORY (ERR-08) |
| 15 | S31 | P14 | three `OS-ONC-*` | ONCOLOGY, OUTPATIENT, three oncology rows | ADVISORY (ERR-23, ERR-22) |
| 16 | S44 | P01 | `OS-ACC-CONS` | PERSONAL_ACCIDENT, 1350, accident fields from `scenarios.json` | per fixture, first run only |

Group D, recorded divergences, `openemr-clerk` (class P): 17 S33 (P15, `K80.20` + `OS-POSTOP`, PRE_POST 640, admission `OMN-EP-ADM-2026-001`; fixture CLEARED, recorded ADVISORY ERR-21), 18 ERR-25 (P14, `OS-SPEC-CI`, COB 5200, SPECIALIST, other payer 5200; fixture BLOCKED, recorded REFERRED), 19 UNPRICED (P01, band 7C, 4800; fixture UNPRICED, recorded CLEARED).

Group E, gap, `openemr-clerk`: 20 S41 and ERR-28 (SYN-P06 panel with no identity field; nothing sent; "Not performed (gap by design)").

Group G, class P extras (patient SYN-P06 unless noted; module steps are `openemr-clerk` with one `OS-WI-*` line; accident refs, statuses and expected results come from `scenarios_43.json`; the OmniSyn tasks are found by accident ref, the task type shown is recorded, not assumed):

| NN | System | Action | Expected |
|---|---|---|---|
| 21 | module | S34 and ERR-27: WORK_INJURY 450, `WICA-P06-WRIST`, status UNCONFIRMED | BLOCKED ERR-27 (creates a pending task) |
| 22 | OmniSyn Screen 6 | find the task for `WICA-P06-WRIST`, answer "Yes - work accident" | task decided |
| 23 | module | S35: same ref, CONFIRMED, MC 5, light duty 7, no ICD10 line | CLEARED, corporate 450 |
| 24 | module | S36: `OS-WI-PROC`, 5000, `WICA-P06-CAP`, CONFIRMED | ADVISORY, corporate 3500, cash 1500 |
| 25 | module | S37: `OS-WI-PROC`, 3200, `WICA-P06-WINDOW`, CONFIRMED | ADVISORY, corporate 0 |
| 26 | OmniSyn Screen 2 | accident records of SYN-P06 (CAP and WINDOW visible) | read only |
| 27 | module | S38: 800, `WICA-P06-DISPUTED`, Save | REFERRED ERR-31, Save not blocked |
| 28 | module | S39: `OS-WI-CONS`, 250, `WICA-P06-CHRONIC` | REFERRED ERR-32 |
| 29 | OmniSyn Screen 6 | the tasks for DISPUTED and CHRONIC: open each, record the ruling or review ("Approve") | decided |
| 30 | module | S40: `OS-WI-CONS`, 180, `WICA-P06-LATE`, CONFIRMED | ADVISORY, corporate 180 |
| 31 | OmniSyn Screen 6 | the adjuster review task for LATE, Review, "Approve" | decided |
| 32 | module | S22: P01, `OSD-2B-POLYP`, DAY_SURGERY 6200 | CLEARED |
| 33 | module | S26: P01, `OSD-3B-KNEESCOPE`, DAY_SURGERY 8750 | CLEARED |
| 34 | OmniSyn Screen 7 | "Episodes with an e-LOG" and the pending list, read only, no decision | read only |

S22 and S26 e-LOG request, approval and final bill: "Not performed (module has no such call)". Screen 7 is shown only as evidence of the seeded e-LOG history. If a task is not found for a ref, the step records "no task found" and the README says so; nothing is invented.

Group F, admin, last (`openemr-admin`; reset is destructive):

| NN | System | Action |
|---|---|---|
| 35 | admin | settings page (key empty, write only; base URL and id masked) |
| 36 | admin | Test connection |
| 37 | admin and clerk | REPLAY part 1: base URL to `http://localhost:1`, a fee-sheet Save for P01 band 1B 2200 shows "not checked" (fail open), an outbox row waits |
| 38 | admin | REPLAY part 2: restore the base URL, wait for the outbox retry (background service driven by the logged-in browser, or by the orchestrator running `library/ajax/execute_background_services.php` in the container), then record the outbox row state (orchestrator SQL, counts and state only, no key) |
| 39 | OmniSyn Screen 3 | audit list showing the delivered check, if visible; else "not visible in the UI" and the SQL record stands |
| 40 | admin | Reset demo (type `RESET DEMO`) |

REPLAY coverage text: "Partly performed: late delivery by the module outbox retry under the stored key (steps 37-39). A same-key replay is Not performed (module has no such call)." If step 39 shows nothing, say so.

Total 40 steps, 80 PNGs.

### 2.4 Capture script changes (engineer)

`capture.mjs` and `scenarios.json`: add `system`, band/OS code lists per step, `CAPTURE_GROUPS` (comma list of letters, default all, replaces `CAPTURE_ONLY`), write each step's result into `observed.json` merged by step id (a group run never drops other groups), record per step `lines: [{type, code, description, fee}]` read from the fee-sheet DOM, the OmniSyn task ref and type for back-office steps, and keep today's checks (status word, error codes where printed, masking, retry, exit 0/1/2). Add `omnisyn-web.mjs` helper (login, allow-listed navigation, task lookup by accident ref, mask the user menu only if it shows a secret; none expected). New env names: `OMNISYN_WEB_URL`, `OMNISYN_WEB_USER`, `OMNISYN_WEB_PASSWORD`.

Rejected: reusing Screen 1 or 8 for the extra steps (user rule); renumbering class P as steps 26-48 after Reset demo (reset deletes the patients, so group F must stay last); capturing the 14 class P rows with the existing "same as step N" text (loses the extra step); hard-coded fee or description strings in the README (read from the catalogue and `observed.json`).

### 2.5 README changes (engineer)

Rewrite per the step list. Update: Credentials table (`OMNISYN_SEED_DEMO=1` now also seeds the code lists, with counts taken from `data/catalogue/manifest.json`: TOSP, services, ICD10, prices; remove "the CPT4 codes"); add the three OmniSyn web variables; fresh-volume sections state that no dump is loaded by hand; add a "Which screens are used" section (Screens 2, 3, 6, 7 used; Screens 1 and 8 debug only, never used; integrations pages never captured); coverage table of all 57 rows with the new phrases (below); divergence table with all observed statuses; update capture status, PNG count and sizes from the files; "Regenerate" with `CAPTURE_GROUPS`. Coverage phrases allowed: `Captured, step N`; `Same mechanism as <id> (step N), not captured`; `Performed with the OmniSyn back-office, steps N-M`; `Partly performed, steps N-M, <what is not performed>`; `Not performed (module has no such call): <what>`; `Gap by design, step 20`. The phrase "Outside OpenEMR" is retired.

## 3. How the orchestrator drives the capture (sub-agents cannot run docker)

Stack facts to confirm first, never printed: OmniSyn project `omnisyn-local` (web, API and the integration named in OMNISYN_INTEGRATION_ID, credentials in the env file outside the repo, sourced into the shell, never echoed); OpenEMR project `omnisyn-walkthrough` at the HTTP port of that stack (admin/pass, demo users password `demo`, `OMNISYN_SEED_DEMO=1`, picker on).

State 0 (fresh), run once before capture and again whenever a non-re-runnable group must be repeated:
1. OmniSyn fresh: `down --volumes`, `up --build --detach`, `integration:create` again, key into the env file.
2. OpenEMR fresh: `down --volumes`, `up --detach` with the new key exported by bare name, `wait omnisyn-provision` exits 0.
3. Bridge: `docker network connect omnisyn-local_default <openemr container>`, `docker rm -f omnisyn-walkthrough-bridge`, then run the socat sidecar (`--network container:<openemr container>`, listen 8090 on 127.0.0.1, forward to the OmniSyn API container) again, because the OpenEMR container was recreated.
4. Seed check by SQL (counts only): CPT4 TOSP codes, HCPCS `OS-*`, ICD10 rows and prices equal `manifest.json` counts; module base URL answers (Test connection passes in group F, or one group A run).
5. Fix the host: `npm install` in `capture/`, Chromium path from `PLAYWRIGHT_CHROMIUM_PATH`.

Per group, run from `docs/omnisyn/walkthrough/capture` with env `OPENEMR_BASE_URL`, `OMNISYN_WEB_*`, admin variables for F: order A, B, C, D, E, G, F as `CAPTURE_GROUPS=<letter>`. After each group: exit code 0, merge check of `observed.json`, open a sample of the PNGs, commit nothing until the round is green. Re-runnable on the same state: A, B, D, E. Not re-runnable without State 0: C (S44 accident reference usage), G (accident reference usage, tasks decided), F (base URL, reset). If a group fails, the engineer fixes the script from the orchestrator's raw log, and the orchestrator re-creates State 0 only when the failed group is C, G or F (open question 3 offers a cheaper reset). Group F last, then `down --volumes` is left to the user's say.

Gates (docs, JS only): codespell on the folder, `npm run lint:js` if the repo config covers `capture/`, license-header check on `.mjs` files, the tester's checker, `check:lane` per role. PHP gates and DB suites do not apply (no PHP change); the orchestrator states that.

## 4. Acceptance criteria (checkable from files; the tester writes checks from these alone)

1. Every relative link and image in `docs/omnisyn/walkthrough/README.md` resolves; no PNG is referenced twice and no PNG in `screenshots/` is unreferenced.
2. The README has one heading `### Step NN: ...` per step of `capture/scenarios.json`, numbered 01 to the last step without gaps, grouped under headings A, B, C, D, E, G, F in that order with F last, and every step has `NN-<slug>-input.png` and `NN-<slug>-output.png`, both valid PNGs (magic bytes, non-zero size) at most 400 KB; the README states the real count, maximum and total.
3. Each README step names its system (`OpenEMR module`, `OpenEMR admin` or `OmniSyn back-office, Screen N`) and matches `scenarios.json` `system`. No step has system Screen 1 or Screen 8, no step slug or text drives one, and `capture/*.mjs` contains no navigation to `/provider`, `/sim` or `/integrations` (string search of the script and helper).
4. The coverage table has exactly the 57 ids of `CLERK_PARITY.md`, each once, with the class of that file, and each coverage text uses one of the phrases in 2.5. The 14 class P rows (REPLAY, S22, S26, S33, S34-S40, ERR-25, ERR-27, UNPRICED) do not say "Outside OpenEMR"; each names step numbers or "Not performed (module has no such call)" with what is not performed; every step number it cites exists and belongs to that scenario's slug.
5. `observed.json` has one record per step id, with `observedStatus` equal to the README text for that step; for every non-divergent, non-first-run-sensitive step `matchesExpectation` is true, and each recorded divergence (S33, ERR-25, UNPRICED, S44) lists the fixture value, the recorded value and the observed value in the README divergence table. Expected statuses equal `scenarios_43.json` and `evidence/clerk-parity-live-2026-12-14.json`.
6. Code descriptions: in `observed.json` every fee-sheet line record has a non-empty description; none matches `OmniSyn demo code`; for each line whose code is in `tosp.json`, `services.json` or `icd10.json` the description equals (case-insensitive, whitespace collapsed, prefix of 30 characters) that file's text; for lines with a non-null fee in the catalogue, the recorded fee equals it. No step that sends `tosp_codes` uses a band-only code (`1B` etc.); the chosen code's `short` equals `TOSP <band of scenarios.json>`.
7. The three payload classes hold: a step whose `scenarios.json` entry has `codes` uses a CPT4 TOSP code of the same band; a step without uses an `OS-*` HCPCS line from `services.json` (none empty); S33 uses ICD10 `K80.20`.
8. Back-office steps: `observed.json` records for each the OmniSyn screen number, and for Screen 6 steps the task ref, task type (one of CONFIRM_ACCIDENT, MOM_RULING, MEDICAL_OFFICER, ADJUSTER_REVIEW) and decision, or the literal `no task found`.
9. Secrets: no file under `docs/omnisyn/walkthrough/` contains the value of `OMNISYN_INTEGRATION_KEY`, `OMNISYN_INTEGRATION_ID`, `OMNISYN_BASE_URL`, `OMNISYN_WEB_PASSWORD` or `OPENEMR_ADMIN_PASSWORD` (compared in memory from the process environment, never printed), nor `eyJ`, `Bearer ` or an `x-omnisyn` header value. No `.env` file is added. The tester opens the settings and Test-connection PNGs and confirms base URL and id are masked, and that no PNG shows the integrations page or Screen 1 or Screen 8.
10. README fresh-volume text: states that `OMNISYN_SEED_DEMO=1` seeds the code lists, quotes counts equal to `manifest.json` (tosp, services, icd10, prices), contains no instruction to load an SQL dump, and keeps the OmniSyn-fresh then OpenEMR-fresh then bridge-recreate order. The credentials table lists `OMNISYN_WEB_URL`, `OMNISYN_WEB_USER`, `OMNISYN_WEB_PASSWORD` by name only.
11. `node capture.mjs` exits 2 with usage and makes no network call when `OPENEMR_BASE_URL` is unset; it exits 2 when a back-office group is requested without `OMNISYN_WEB_URL`; `CAPTURE_GROUPS=Z` exits 2.
12. `codespell` clean on the folder; license headers present on `.mjs` files; `git diff --stat` shows only the paths in section 5 and `check:lane --role engineer` exits 0.

## 5. File ownership

Engineer may edit: `docs/omnisyn/walkthrough/**` (README, `capture/capture.mjs`, `capture/omnisyn-web.mjs`, `capture/scenarios.json`, `capture/observed.json` only through the script, `capture/package*.json`). The PNGs are produced by the orchestrator's capture runs. It must not read `tests/Tests/Isolated/Modules/OmniSyn/acceptance/walkthrough/`, must not edit module files, `docs/CLERK_PARITY.md`, evidence, configs (`eslint.config.mjs`, `.license-headers.yaml`, `.github/**`), `AGENTS.md`, `CLAUDE.md`, `.claude/**`, and does not run docker.

Tester may edit: only `tests/Tests/Isolated/Modules/OmniSyn/acceptance/walkthrough/**` (`checks.mjs`, `lib.mjs`, `run-all.mjs`: update the existing checks to criteria 1 to 12, including the 57-row coverage check, the catalogue-derived description check and the Screen 1/8 string search). Scratch output goes to the scratchpad, not the repo. It does not edit `docs/**`, does not run docker, and does not read the engineer's report.

Orchestrator only: docker (`sudo -n`), State 0, the capture runs per group, PNG commits, gates, git.

Forbidden for all: `sites/**`, `public/assets/**`, `swagger/**`, `/home/ubuntu/workspace/omnisyn-poc` (read only reference), the deployed demo containers.

## 6. Invariants at risk

- No secret in the repo: criterion 9; the scripts read named variables from `process.env` and never log them; masking before every settings shot; integrations pages never opened (script allow-list).
- Synthetic data only: patients `SYN-Pxx`, demo users; the OmniSyn web login is a demo user, and the screens used show no key.
- Core/module boundary, schema, ACL, audit, strict-typing, PHPStan and compliance invariants: not touched (no PHP, SQL or compliance output). Conventional Commits `docs(omnisyn): ...` with the AI trailer, by the orchestrator.
- Lane: `docs/omnisyn/walkthrough/**` is product-class for the engineer; the tester's path is under `tests/**`; untracked scratch in the repo counts, so use the scratchpad.

## 7. Risks and open questions (the user decides)

1. The class-P plan file is missing; if it holds steps beyond this list that do not use Screen 1 or 8, send it and the planner will merge them.
2. Does the local OmniSyn web show the demo-login dropdown, and which role may decide each task type? Fallback: `OMNISYN_WEB_USER` and `OMNISYN_WEB_PASSWORD` for the demo super-user. The orchestrator confirms before group G.
3. Re-running C, G or F needs State 0 (several minutes plus the OpenEMR install). The demo super-user's "Demo data" reset page may clear OmniSyn usage more cheaply. Not used in any README step. Allowed only if the user says so.
4. Whether the fee sheet shows the catalogue fee and the full description for a newly added line: if not, criterion 6 (fee part) is dropped by a plan amendment after the first group A and B run.
5. Task creation: that S34, S38, S39, S40 each create a Screen 6 task is inferred from the OmniSyn validate response, not proven. If a task is missing, the README says "no task found" and does not invent one.
6. Outbox retry timing: the background service must run for step 38; if the logged-in browser does not trigger it in the time allowed, the orchestrator runs the service script. A true same-key replay stays "Not performed".
7. The answers for S33, ERR-25, UNPRICED, S44 on the fresh stacks may differ from the recorded run; they are recorded, not fixed. Because S35 uses no diagnosis and S33 uses `K80.20` instead of `K80.2`, those two differ from the fixture payloads by design.
8. Size: about 80 PNGs; the 400 KB limit per file is a policy choice carried over, not measured.
