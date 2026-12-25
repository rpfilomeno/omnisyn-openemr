# OmniSyn module: step-by-step test walkthrough

This walkthrough lets you reproduce, from the OpenEMR fee sheet, the clerk scenarios that the OmniSyn module supports, and shows where a person must act in the OmniSyn back-office because the module has no call for it. For every step it shows what to enter or open (an **input** screenshot) and what the system answers (an **output** screenshot). The checks were answered by a local OmniSyn stack (see "Which OmniSyn API to point at"). The scenario facts (codes, gross amount, claim type, optional fields, expected status) come from the OmniSyn fixture `scenarios_43.json`, the module's [`docs/CLERK_PARITY.md`](../../../interface/modules/custom_modules/oe-module-omnisyn/docs/CLERK_PARITY.md) and its recorded live run [`docs/evidence/clerk-parity-live-2026-12-14.json`](../../../interface/modules/custom_modules/oe-module-omnisyn/docs/evidence/clerk-parity-live-2026-12-14.json).

Everything here is synthetic: the patients are `SYN-P01` to `SYN-P16` and the logins are demo accounts. **The scenarios write rows**: each patient gets one visit (encounter) for the day, and a code added on the fee sheet is stored as a billing line when the sheet is saved. Use only a throwaway stack, never one that holds real data (see "Cleanup").

<!-- BEGIN shots-summary -->
Screenshots were captured on 2026-12-25 with the script in [`capture/`](capture/) (see "Regenerate the screenshots"). There are 303 PNG files (131 steps, an input and an output each, and 41 printout pictures taken after a Save); the largest is 396 KiB and together they are 49301 KiB (1 KiB = 1024 bytes). The dropdown pictures of "Fill a scenario from the fee sheet" are 5 more PNG files in [`screenshots-dropdown/`](screenshots-dropdown/), not counted above. The 3 start state pictures of "Start state of the OmniSyn database" are in [`screenshots-start/`](screenshots-start/), not counted above either.
<!-- END shots-summary -->

<!-- BEGIN pdf-note -->
Note: omnisyn-walkthrough.pdf is this README printed to PDF by [`capture/make-pdf.mjs`](capture/make-pdf.mjs) with headless Chromium (A4; steps 01 to 131; all 303 step screenshots, the 5 dropdown screenshots and the 3 start state screenshots embedded; 294 pages), printed on 2026-12-25 from the README of that day. The step screenshots are 262 input and output pictures and 41 printouts taken after a Save. These figures are facts of that file: print it again (see "Regenerate the PDF") after the README or the screenshots change. Every step from 05 to 67 shows the current panel: the OMNISYN SG header, the "Print patient cost estimate" button, the payer table, the "Demo scenario" dropdown and the locked toolbar of a saved sheet (captured on 2026-12-25). The links in the PDF are not clickable between files.

Note: the fee column in the screenshots and `observed.json` shows the fee the dropdown fills from the scenario's own data (see the module README, "Demo scenario dropdown"); where a scenario declares none, it shows the catalogue price.
<!-- END pdf-note -->

<!-- BEGIN line-descriptions -->The fee-sheet screenshots show the seeded text and fee of the code lines, taken from the seeded code lists (`data/catalogue/` of the module), not placeholder names. In this capture 59 lines show a description (26 CPT4, 32 HCPCS, 1 ICD10). No line shows an empty description.<!-- END line-descriptions -->

## Credentials review

Variable names only. No value is written in this folder, and the capture script reads its settings from the process environment and never prints, types or stores a secret. Before it takes a screenshot of the settings page or of an OmniSyn screen it hides the OmniSyn base URL and the integration id, and it refuses to take the screenshot if one of the secret values listed below is still visible.

| Variable | Who reads it | What it holds |
|---|---|---|
| `OMNISYN_BASE_URL`, `OMNISYN_INTEGRATION_ID`, `OMNISYN_INTEGRATION_KEY` | the stack's one-shot provisioning service (see the module README, "Provisioning from the environment") | the OmniSyn API address, integration id and integration key. They are exported in the shell that starts the stack and passed to compose by bare name. The capture script does not need them; if they are set in its environment it uses them only to refuse a screenshot that still shows one of them. |
| `OMNISYN_SEED_DEMO=1` | the stack | seeds the 16 demo patients, the demo users and the code lists (<!-- BEGIN seed-counts -->2120 TOSP procedure codes (CPT4), 23 `OS-` service lines (HCPCS), 50 ICD10 diagnoses and 41 prices (the counts of `data/catalogue/manifest.json`)<!-- END seed-counts -->), and shows the "Reset demo" section. No code list is loaded by hand. |
| `OMNISYN_DEMO_LOGIN_PICKER=1` | the stack | shows the "Demo accounts" dropdown on the login page (username only) |
| `OMNISYN_DEMO_PASSWORD` | the stack (optional) and the script (optional) | the demo password; unset means the documented default `demo` |
| `OE_PASS` | the stack (optional) | the `admin` password of the stack; unset means the documented default `pass` |
| `OPENEMR_BASE_URL` | the script (required) | the base URL of the throwaway OpenEMR stack, for example `http://localhost:3102`; unset prints usage and exits 2 before any network call |
| `OPENEMR_ADMIN_USER`, `OPENEMR_ADMIN_PASSWORD` | the script (required for groups D, K and F) | the admin login: group F is the admin group, group D uses it to create the site-local code of step 19 (Administration > Practice > Codes), and group K reads the Logs viewer for the audit rows of the printouts |
| `OMNISYN_WEB_URL` | the script (required for groups G, L, K and F) | the base URL of the OmniSyn web app of the local OmniSyn stack; unset exits 2 when group G, L, K or F is requested |
| `OMNISYN_WEB_USER` | the script (required for groups G, L, K and F) | the OmniSyn web demo user; chosen in the demo dropdown of the OmniSyn login page when it shows one. Group K opens Claims, Work Queue, Audit and the e-LOG desk, so the user needs the capabilities of all of them (the OmniSyn demo user `superuser.sg` has them); group L also gives claim decisions on Screen 4: this user gives the first decision (capability `s4.adjudicate`), while the finalise is called as `clerk.tan` (`claim.finalise`) and the second approval is given by `senior.lee` (`claim.decide.second`); the capture stops with a clear message, naming the claim's lifecycle state, when the decision form is not there |
| `OMNISYN_WEB_PASSWORD` | the script (only without the demo dropdown) | the password of that OmniSyn web user |
| `CAPTURE_GROUPS` | the script (optional) | the groups to run, for example `CAPTURE_GROUPS=B` (same as `--group B`); default all |
| `CAPTURE_OUTBOX_WAIT_S` | the script (optional) | seconds group F waits for the outbox retry in step 38 (default 90) |
| `PLAYWRIGHT_CHROMIUM_PATH` | the script (optional) | path of a Chromium binary |
| `HTTP_PORT`, `HTTPS_PORT` | compose | published ports of the stack |

Logins that exist on the stack:

| Login | Password | Used for |
|---|---|---|
| `demo_clerk` | `demo` (documented default, public) | groups A to E, H, I and J, and the module steps of group G, through the login-page dropdown |
| `demo_doctor`, `demo_billing` | `demo` | exist, not used by the capture |
| `admin` | `pass` (documented default of the compose file) | group F, the Logs viewer of group K (step 73), and the site-local code of group D |
| the OmniSyn web demo user | the demo password of the OmniSyn stack | the back-office steps (OmniSyn Screens 2, 3, 4, 6 and 7), through `OMNISYN_WEB_USER` |

The integration key is write only: the settings page never shows it, and the capture never types it. The settings screenshots hide the OmniSyn base URL and integration id.

## Which screens are used

Every action a clerk or a plugin takes is done in OpenEMR through the module (the fee-sheet panel, Save, the settings page, the outbox retry). The OmniSyn web app is used only where the module has no call for the answer, and only these screens:

| OmniSyn screen | Used in | For |
|---|---|---|
| Screen 6, Human-in-the-Loop Work Queue | steps 22, 29, 31 (answers), 77 and 130 (read only), and the start state | the answers a person gives to held claims (confirm accident, MOM ruling, medical officer, adjuster review), each on the task that the Check of its scenario created; step 77 only shows the pending task of a held claim and step 130 the queue after the four decisions, which is empty because all four tasks are decided |
| Screen 2, External Registries | step 26 | read only: the accident records of `SYN-P06` |
| Screen 7, e-LOG Payer Desk | step 34 and the start state | read only: the e-LOG desk, which is empty because the module sends no e-LOG request |
| Screen 3, Governance and Audit Trail | steps 39, 78, 131 | read only: the audit trail; step 39 shows only the skipped check, not the delivery, step 78 the validation rows of the checks of group K, step 131 the rows of the claim decisions and of the task decisions |
| Screen 4, Claims Decision Engine | steps 75, 76 (read only), 79 to 129 (group L) | steps 75 and 76 only read the claim queue and the page of one claim, to show where a check of the module is recorded, and never use the decision form of that page; the group L steps find every claim by the patient token of its bill and, for the claims that are not CLEARED, give the insurer's decision (Approve, Hold for review or Decline, with a reason) on the page of the claim |

The OmniSyn clerk screen (Screen 1) and the plugin simulator (Screen 8) are debug tools and are never used here; the OmniSyn integrations pages are never opened or captured. The capture script keeps an allow-list of OmniSyn web paths (`/login`, `/registries`, `/audit`, `/queue`, `/elog`, `/claims`); any other path makes it stop before it navigates. Steps 75 to 78 post no decision and submit no OmniSyn form; the capture counts the requests it sends and records that no decision was among them. Decisions are posted only in steps 22, 29 and 31 (Screen 6 tasks) and in the group L claim steps that carry a decision (Screen 4); all other steps send no decision. A claim decision is audit only: OmniSyn writes one audit row and changes nothing else.

OmniSyn's navigation also has a tab "Settlement Desk" (route `/settlement`, a finance screen that is not one of the numbered screens 1 to 8; OmniSyn `apps/web/src/router.tsx:215`, `apps/web/src/screens/settlement/SettlementScreen.tsx:51`). The module and this walkthrough never open it (it is not in the capture's path allow-list). The settlement (the split of the bill between corporate, subsidy, insurance, MediSave and cash) is shown on the OpenEMR result panel and on the printed estimate, on the Claims screen ("Claimable total" and "Known total" and the stored response) and in the "Split" column of the audit trail. The Provider Assurance screen has a settlement waterfall, which this walkthrough never uses. Besides the start state (see "Start state of the OmniSyn database"), the e-LOG Payer Desk is shown by step 34 only: the module sends no e-LOG request, so no check of this walkthrough creates an e-LOG record.

## Which OmniSyn API to point at

The module needs an OmniSyn API that knows its integration id. Two options:

1. **The shared demo API.** Its integration must be registered first. If the module answers `HTTP_401` (Test connection says "check the integration id and key"), the integration id is unknown or the key is wrong; someone with OmniSyn super-user access must register the integration. Scenarios also draw on shared usage rows there (S36, S44, S29 and S46 are captured on a visit dated 2026-11-27 because of them; see their step texts).
2. **A local OmniSyn stack** from <https://github.com/OmnisynSG/omnisyn-poc>. This is what the capture used, and the back-office steps need it (you need the web app of the same stack). The OmniSyn commit is not recorded by the capture script, and `observed.json` has no commit field; the commit is typed in by hand by the person running the capture. The first captures pinned OmnisynSG/omnisyn-poc main at 27c1043a20 (this is the commit the S33 notes below refer to). The capture of <!-- BEGIN capture-date-2 -->2026-12-25<!-- END capture-date-2 --> (group L with the claim lifecycle) was run on an OmniSyn stack started with `SEED_DEMO_HISTORY=off` (see "Start state of the OmniSyn database") from the main commit 7f5de8eb71f3f8770f66480a77d165c64b015fc0 (the same commit as `lifecycleProvenance` in `capture/scenarios.json`), which the person running the capture read from the clone's HEAD. The throwaway stack was deleted after the run, so this commit cannot be re-checked against the running build. Use that commit or later; older builds (before PR #27) answer S33 with `ADVISORY` ERR-21.
   - Clone it and start it with the history seed off: `SEED_DEMO_HISTORY=off sudo -n -E docker compose -p <name> up --build --detach` (ports through `API_PORT` and `WEB_PORT`; unset any `OMNISYN_INTEGRATION_*` variable first). OmniSyn's migrate step runs on every `up` and seeds demo transactions unless the variable says `off`, so give it on every `up` of the project.
   - Create the integration with the repository's CLI: `integration:create <id> "SYN-<name>"`. The name must start with `SYN-`. The key is printed once; keep it in your shell or an env file outside the repository, never in this folder.
   - The module accepts plain http only for `localhost` (otherwise https). When OpenEMR runs in Docker, `localhost` is the OpenEMR container itself, so the API must appear there. Use a bridge on the port `BRIDGE_PORT` (`BRIDGE_PORT=8090`, the port the OmniSyn API listens on inside the compose network; set it in your shell first): join the OmniSyn network with `sudo -n docker network connect <omnisyn network> <openemr container>`, then run `sudo -n docker run -d --network container:<openemr container> alpine/socat TCP-LISTEN:$BRIDGE_PORT,bind=127.0.0.1,fork TCP:<omnisyn api container>:$BRIDGE_PORT`, and set the module's base URL to `http://localhost:$BRIDGE_PORT`.
   - Provision the OpenEMR stack with that base URL, the integration id and the key (`OMNISYN_BASE_URL`, `OMNISYN_INTEGRATION_ID`, `OMNISYN_INTEGRATION_KEY`), or enter them on the settings page.

### Fresh start with a local OmniSyn stack

A fresh OmniSyn database drops the integration, so a full fresh start of both stacks goes in this order (OmniSyn fresh, then OpenEMR fresh, then the bridge again):

```bash
# 1. OmniSyn: fresh database, rebuilt
cd <omnisyn-poc clone>
sudo -n docker compose -p <name> down --volumes
SEED_DEMO_HISTORY=off sudo -n -E docker compose -p <name> up --build --detach   # no demo history: Screens 4, 6 and 7 start empty
# 2. create the integration again (the key is printed once; export it, do not write it into the repository)
#    run the repository's CLI: integration:create <id> "SYN-<name>"
# 3. OpenEMR: fresh volumes with the NEW key (provisioning never overwrites an already stored key,
#    so the OpenEMR volumes must be fresh too): follow "Every re-run (fresh volumes)" below
# 4. the bridge, because the OpenEMR container was created again
export BRIDGE_PORT=8090        # the port the OmniSyn API listens on inside the compose network
sudo -n docker network connect <omnisyn network> <openemr container>
sudo -n docker rm -f <old socat sidecar>
sudo -n docker run -d --network container:<openemr container> alpine/socat TCP-LISTEN:$BRIDGE_PORT,bind=127.0.0.1,fork TCP:<omnisyn api container>:$BRIDGE_PORT
```

The old socat sidecar belongs to the removed container's network namespace, so it is removed before the new one starts. A local stack started with `SEED_DEMO_HISTORY=off` has a database with no demo transaction history: its Claims (Screen 4), Work Queue (Screen 6) and e-LOG Payer Desk (Screen 7) are empty until the walkthrough writes rows (group S proves it). Its reference data (patients, accident records and their usage, demo users) is still there. Some statuses can differ from the 2026-12-14 shared-demo evidence, which came from another database; this README records what was observed.

Two different seeds exist and must not be mixed up. `OMNISYN_SEED_DEMO=1` belongs to OpenEMR (the module's provisioning service seeds the demo patients, users and code lists there) and stays on, while `SEED_DEMO_HISTORY` belongs to the OmniSyn side (its migrate step seeds demo claims, tasks and audit rows into the OmniSyn database) and is `off` for this walkthrough. Two warnings: a `docker compose up` of the OmniSyn project without `SEED_DEMO_HISTORY=off` seeds the history into the database you already use (discard a pair that was started without it), and never press the "Demo reset" of the OmniSyn web app on these stacks (without the history it has no baseline to reset to and answers an error). The OpenEMR image of the walkthrough stack is the one named by `x-openemr-image` in the module's `docker/docker-compose.yml`; the version is read from the running container, not copied here.

## Prerequisites and stack bring-up

Run the docker commands from the module's `docker/` directory (`interface/modules/custom_modules/oe-module-omnisyn/docker`). Docker needs `sudo -n`. Pick free ports first (`ss -ltn` shows the busy ones); the examples use `3102` (HTTP) and `3103` (HTTPS).

### Why a fresh volume for every full run

Start every full run, and every capture of groups S, H, J, I, C, G, L, K and F, on fresh volumes, with the OmniSyn database started as `SEED_DEMO_HISTORY=off sudo -n -E docker compose -p <name> up --build --detach` (no demo history, so the claims, queue and e-LOG screens are empty at the start and every row in them was written by the walkthrough; group S fails when they are not, see "Start state of the OmniSyn database"). A pair that holds anything from an earlier run, or was started without `SEED_DEMO_HISTORY=off`, is discarded, not reused:

- Each scenario writes rows. A patient gets one visit per day, and a code added on the fee sheet is stored as a billing line when the sheet is saved, so running the steps again on the same stack duplicates the lines and can change the status.
- Group H (S44, S36), group C and group G draw usage of accident references on the OmniSyn side and decide Screen 6 tasks (a decided task is gone), so repeat them only on a fresh stack. S36 and S44 use a New Encounter dated 2026-11-27 and form group H, which must be captured first, on a fresh stack, before group A: OpenEMR opens the existing visit instead of the form when the patient already has a visit today, and a visit dated 2026-11-27 is not today's, so the form still opens for the other groups afterwards. A second run adds a second draw on the same key. Groups J (S29 and S46, dated the same way, captured right after H) and I (the other scenarios of steps 41 and later) draw CDMP balances and the shared accident policy, so they need a fresh stack too.
- Group K checks `SYN-P01` three times (the Check, the check before Save and the Check on the saved sheet; one claim, because OmniSyn returns the same claim for the same content) and `SYN-P06` once, so it needs those patients without a visit today and an OmniSyn database in which S34 has not been checked in the same run as group G. It adds two claims and one OmniSyn task and never decides it; run it on its own fresh pair of stacks.
- Group S reads Screens 4, 6 and 7 before anything else and needs an OmniSyn database that no other run has written to.
- Group L gives the insurer's decisions on the claims of the groups before it (one decision per referred claim) and reads the tokens, claims and figures those groups recorded, so it runs on the pair of stacks of the full run, after G; a second run of group L on the same pair stops at the first decision row because the claim already carries its decision. Group G decides four Screen 6 tasks (the task each Check created; no other task of those accidents is pending, so the queue is empty afterwards), which a second run cannot decide again.
- Group F changes the stored base URL and ends with "Reset demo", which deletes the demo patients.
- Step 03 assumes the patient has no visit yet (otherwise OpenEMR opens the existing visit and shows no New Encounter form); the capture stops there when the form does not open.
- The seed sets ages, birth dates and so the birthday popup relative to the day it ran.

### First start

```bash
cd interface/modules/custom_modules/oe-module-omnisyn/docker
export OMNISYN_BASE_URL OMNISYN_INTEGRATION_ID OMNISYN_INTEGRATION_KEY      # values from your own source, never from this repository
export OMNISYN_SEED_DEMO=1 OMNISYN_DEMO_LOGIN_PICKER=1
sudo -n --preserve-env HTTP_PORT=3102 HTTPS_PORT=3103 docker compose -p omnisyn-walkthrough up --detach
sudo -n docker compose -p omnisyn-walkthrough wait omnisyn-provision          # exit 0 = provisioned
```

The first start installs OpenEMR and takes several minutes. Do not use `up --detach --wait` (compose reports the finished one-shot service as an error). `--preserve-env` keeps the exported variables across `sudo`; the compose file passes them to the containers by bare name. With `OMNISYN_SEED_DEMO=1` the provisioning service seeds the demo patients, the demo users and the code lists (<!-- BEGIN seed-counts-2 -->2120 TOSP procedure codes (CPT4), 23 `OS-` service lines (HCPCS), 50 ICD10 diagnoses and 41 prices (the counts of `data/catalogue/manifest.json`)<!-- END seed-counts-2 -->); there is nothing to load by hand, and the fee-sheet search finds the seeded codes at once. Then install the capture dependency once (`cd docs/omnisyn/walkthrough/capture && npm install`, the only dependency is `playwright-core`) and open `http://localhost:3102/` to follow the steps by hand: the login page shows the "Demo accounts" dropdown.

### Every re-run (fresh volumes)

```bash
cd interface/modules/custom_modules/oe-module-omnisyn/docker
sudo -n docker compose -p omnisyn-walkthrough down --volumes                  # deletes this stack's database and files
export OMNISYN_BASE_URL OMNISYN_INTEGRATION_ID OMNISYN_INTEGRATION_KEY
export OMNISYN_SEED_DEMO=1 OMNISYN_DEMO_LOGIN_PICKER=1
sudo -n --preserve-env HTTP_PORT=3102 HTTPS_PORT=3103 docker compose -p omnisyn-walkthrough up --detach
sudo -n docker compose -p omnisyn-walkthrough wait omnisyn-provision          # exit 0 = provisioned
# the OpenEMR container was created again: join it to the OmniSyn network and recreate the bridge
export BRIDGE_PORT=8090        # the port the OmniSyn API listens on inside the compose network
sudo -n docker network connect <omnisyn network> <openemr container>
sudo -n docker rm -f <old socat sidecar>
sudo -n docker run -d --network container:<openemr container> alpine/socat TCP-LISTEN:$BRIDGE_PORT,bind=127.0.0.1,fork TCP:<omnisyn api container>:$BRIDGE_PORT
```

If you use a local OmniSyn stack, do "Fresh start with a local OmniSyn stack" first: its key changes when it is reset, and provisioning never overwrites an already stored key. Again, `OMNISYN_SEED_DEMO=1` seeds the code lists on this start; no manual load follows.

Alternative: the compose file has its own token mechanism that wipes the volumes when the container is created again, see [`Resetting the volumes on deploy`](../../../interface/modules/custom_modules/oe-module-omnisyn/README.md#resetting-the-volumes-on-deploy) in the module README: `OMNISYN_RESET_VOLUMES=$(date +%s) sudo -n --preserve-env docker compose -p omnisyn-walkthrough up --detach --force-recreate`. **Demo only: changing the token irreversibly deletes the database, the sites folder and the logs of that project.** "Reset demo" on the settings page (step 40) only deletes the demo patients and their rows; it is not a fresh volume (visits of other patients, users' changes and the stored settings stay).

## Capture status of the last run

<!-- BEGIN status -->
Fee-sheet steps captured: 52. Of these 52, 52 match the fixture and 0 differ: no status differs. No OmniSyn status returned: none.

Recorded divergences reproduced: none. Recorded divergences that answered differently: none.

The "Expected (walkthrough)" column is the walkthrough's own expectation. For ERR-25 and UNPRICED it is not the OmniSyn fixture's (see their sections: the fixture says BLOCKED for ERR-25, and UNPRICED uses a site-local code, not the fixture's); for S33 and the other steps, including steps 41 and later (the scenarios added after the first 40), it equals the fixture status.

The checks were answered by a local OmniSyn stack (see "Which OmniSyn API to point at"). All observed statuses are listed under "Divergence notes".
<!-- END status -->

Note on expected error codes: after the 2026-12-19 run, the expected error codes of S03 (order only), S31, S36, S37 and S40 in `capture/scenarios.json` were revised to the codes the panel printed, because the panel now prints the engine's codes and the capture now reads them from the full panel text. The engine fixture has no error-code list for these steps. The steps 41 and later (the scenarios added after the first 40) take their expected status and error codes from the engine fixture (`expect.s` and `expect.err`, no codes where it lists none); the table "What was and was not checked" compares them with the codes printed on the panel. For S31 the earlier notes list ERR-23 and ERR-22 from the engine; the panel printed ERR-23 only, so ERR-22 is not confirmed by this capture. The per-record `expected` blocks in `capture/observed.json` show the values the run started with.

## Start state of the OmniSyn database

Group S of the capture proves that the OmniSyn database is a fresh pair with no demo history before anything is written: Screens 4, 6 and 7 are empty, so every claim, task and e-LOG row shown later was written by the walkthrough.

<!-- BEGIN start-state -->
These pictures and figures come from group S of the capture. It runs first, opens no OpenEMR visit and only reads: before the first check of the walkthrough the OmniSyn web app must show Screens 4, 6 and 7 empty. The capture stops with a PROBLEM line when they are not, because then the database is not a fresh pair started with `SEED_DEMO_HISTORY=off`. They are not among the numbered steps; the files are in [`screenshots-start/`](screenshots-start/). The reference data of OmniSyn (patients, accident records and their usage, demo users) is not empty and the walkthrough relies on it.

**Screen 4.** Screen 4, the claim queue, before the first check of the walkthrough: no claim has been checked yet.

![start-screen-4: Screen 4](screenshots-start/start-screen-4-claims-empty.png)

**Screen 6.** Screen 6, the work queue, before the first check of the walkthrough: nothing is waiting on a person, and the tiles for pending and decided tasks read 0.

![start-screen-6: Screen 6](screenshots-start/start-screen-6-queue-empty.png)

**Screen 7.** Screen 7, the e-LOG payer desk, before the first check of the walkthrough: no request is waiting for the payer and no episode has an e-LOG.

![start-screen-7: Screen 7](screenshots-start/start-screen-7-elog-empty.png)

Read by the capture (`startState` in `capture/observed.json`):

- Screen 4, Claims: 0 claim row(s); the page says "No claims have been checked yet."
- Screen 6, Work Queue: 0 pending task(s); the tile "Pending decisions" reads `0` and the tile "Decided" reads `0`; the page says "Nothing is waiting on a person."
- Screen 7, e-LOG Payer Desk: pending requests `0`, 0 episode row(s); the page says "No request is waiting for the payer." and "No episode has an e-LOG yet."
- Screen 3, Audit (recorded, not asserted): 1 row(s) on the first page of 100, of the action(s) `INTEGRATION_CREATED`; chain status "Chain intact". The row count and the actions were observed. The audit trail of a database with no demo history is not necessarily empty: OmniSyn's `integration:create` command appends an `INTEGRATION_CREATED` row to it in the same transaction as the integration (OmniSyn `packages/db/sql/migrations/028_integration_admin.sql`, lines 150-151), and the walkthrough creates an integration before group S runs. Whether the recorded row is that one is read from the recorded action(s) above; where they are not listed, the origin of the rows was not investigated beyond that source.
<!-- END start-state -->

## How the steps are paired

Every step that acts in OpenEMR (a Check or a Save on the fee sheet, a task answer, an admin action) is followed directly, or after the other OpenEMR steps of its block, by the OmniSyn step that shows its result: the claim on Screen 4, the task on Screen 6, the accident records on Screen 2, the e-LOG desk on Screen 7 or the audit trail on Screen 3. Each step has a line "Pair NN" under its system line: NN is the number of the first step of a block, and a block can hold several OpenEMR steps and their OmniSyn views; the OpenEMR side links to the OmniSyn steps that show its result, the OmniSyn side links back to the OpenEMR steps, and a step with no OmniSyn partner says "OpenEMR only" with the reason. The pairs are listed in [`capture/pairs.json`](capture/pairs.json) and checked by `node render-readme.mjs --check`.

The step numbers are capture numbers: they are the order in which the capture ran the steps, and they name the screenshots and the records in `capture/observed.json`. They do not change when the README reads in pair order, so the numbers are not ascending in the README (for example step 05 is followed by step 79, and the trail of steps 68 to 78 stands before step 35). Where a cluster of OpenEMR steps is shown in OmniSyn on one screen (Screens 2, 6 and 7), the cluster keeps its OpenEMR steps together, then the OmniSyn screen, then the claim views in the order of the fee steps; the OmniSyn decisions on the claims of S38 and S39 cite the dismissal made on Screen 6, so the Screen 6 step comes first. Two steps summarise several scenarios and stand at the end, in "OmniSyn after the whole run".

## L. The insurer in OmniSyn

This overview follows the bill to the insurer: for every fee scenario it names the claim in OmniSyn Claims (Screen 4), found by the patient token that the printed bill carries, and, where a person is needed, the insurer's decision on that claim. It is group L of the capture. The steps of group L are not collected here: each claim step stands directly after the fee step whose result it shows (see "How the steps are paired"), and the two steps that summarise the whole run stand in the section "OmniSyn after the whole run". Their step numbers continue after step 78, so, like the I, J and K sections, this group is in README order, not in run order. Group L runs after group G in the default run (it needs the claims, the printouts and the task decisions of the groups before it) and on the same fresh pair of stacks as they do; group K runs on its own pair and never shares one with L. Every scenario, token, claim and figure below comes from `capture/scenarios.json` and `capture/observed.json`.

<!-- BEGIN insurer-intro -->
This section is group L of the capture, steps 79 to 131 (53 steps). It shows what the insurer sees. The patient takes the printed bill and an ID to the insurer. The bill shows the patient token (the box "Patient token" of the cost estimate, a pseudonym that OmniSyn already knows; the name, if shown, stays on the bill and never goes to OmniSyn) and, at the top right, the estimate number ("Estimate no."), which is the claim reference of the check. The insurer types the token in the search box of OmniSyn Claims (Screen 4), with the Source filter `OPENEMR`. **The token narrows the list to the claims of that patient; it does not by itself identify one claim** (in this capture the list for `SYN-P01` holds 15 claims, and the claim of step 79 is row 14 of them), so the insurer picks the claim by the estimate number printed on the bill, which is the claim reference of the row. In this capture 41 printouts were photographed (the pictures of "Printout after Save" in the fee steps); every one carries the estimate number, and on every one it equals the claim reference of the Check of that step, which is the claim the insurer step opens. For a scenario without a printout (a BLOCKED or UNPRICED answer has no Print button, and the dated visits cannot be saved a second time) the token and the claim reference of its result panel are used instead, and the step says so and gives the reason.

**What the insurer does is OmniSyn's claim lifecycle, and the capture follows it.** A claim that the module sends is only CHECKED: nothing has happened to it since the check. The clinic finalises it (the capability `claim.finalise`): OmniSyn then stamps it, proposes an outcome (pay, adjust or reject) and routes it. **A claim that cannot be finalised stays CHECKED** (6 claims: BLOCKED and UNPRICED checks, which the server refuses to finalise until the input is fixed and checked again). Of the 45 claims that can be finalised, **39 go straight through**: OmniSyn instructs settlement itself, no assessor sees them, and the proposed outcome (PAY or ADJUST, with the corrections) is in the recorded events. **6 are referred to an assessor**, because the check status is REFERRED, the total is above the straight-through limit of the claim type, no limit is defined for the claim type, a human task is still open on the accident, or the proposed outcome is REJECT. Only these get a first decision in the web app: Approve (2 claims), Hold for review (1) and Decline (3), each with a reason (a reason is required). A decline, and an approval above the second-approval limit of the claim type, need **a second approval by a different person**: 5 claims get one (Confirm). Where the claims end: 41 in SETTLEMENT_INSTRUCTED, 3 REJECTED (a confirmed decline), 1 left AWAITING_ASSESSOR (the held claim) and 6 CHECKED. The capture stops there: it does not confirm any payment (that is the finance desk, outside this walkthrough). The expectation of each claim, with its basis, is in `capture/scenarios.json` (`lifecycle`, `claimDecision`, `secondApproval`). **Those expectations were taken from, or confirmed on, a live run (of OmniSyn, captured on 2026-12-25; the OmniSyn main commit `7f5de8eb71f3f8770f66480a77d165c64b015fc0` was typed in by hand from the clone's HEAD by the person running the capture, neither the capture script nor `observed.json` records it, and the stack was deleted, so it cannot be re-checked), not derived independently of the product:** most rows were taken from the run, and the rows whose basis says "rule-based expectation, confirmed on a live OmniSyn run" were worked out from the rules first and then confirmed by it; the capture's comparison therefore shows that the run is repeatable and that OmniSyn did what the table says, not that the table was worked out from OmniSyn's rules beforehand. **The claim references of the group K records come from a different stack than those of the other groups** (group K was captured on its own pair of stacks), so the same claim reference in group K and in group L need not be the same claim. The route is only known to OmniSyn after the finalise, so the capture asserts it against the answer and reports a PROBLEM when it differs.

**Three signed-in users, and why the finalise is not clicked.** The finaliser is the demo clerk (`OMNISYN_WEB_FINALISE_USER`, default `clerk.tan`), finalising needs the capability `claim.finalise` (held by `clerk.tan`), the first decision is given by `OMNISYN_WEB_USER` (a super-user in the demo, `superuser.sg`, who holds `s4.adjudicate`) and the second approval by a senior assessor (`OMNISYN_WEB_SECOND_USER`, default `senior.lee`, who holds `claim.decide.second`); the three must differ, because OmniSyn refuses a second approval from the person who made the first decision. **Screen 4 (the claim page) has no finalise control.** The only Finalise button of the OmniSyn web app is on its check page (Screen 1), which this walkthrough never used: it shows a check made on that page, and a claim sent by the OpenEMR module cannot be finalised there. The capture therefore sends the same finalise request that button sends (`POST /api/claims/<claim>/finalise`, an empty body, the finaliser's session), says so, and takes no picture of a finalise control. When the page of a claim shows no decision form, it is because of the state of the claim (for a CHECKED claim OmniSyn writes the reason, for example that it is CHECKED, not AWAITING_ASSESSOR), not because of the role. **Sessions are re-established.** OmniSyn signs a demo user out after the idle time of the role (the clinic clerk after five minutes without use of the web pages; calls the capture sends to the API do not count as use), so the capture signs the same user in again when it meets a signed-out session and records it per step (`reLogins`); a sign-in is not a write to a claim and is not counted as one.

**A lifecycle action is not a change of the check.** OmniSyn records sealed audit rows (`CLAIM_FINALISED`, `ADJUDICATION_<decision>`, `SECOND_APPROVAL_CONFIRMED`) and lifecycle events; the stored claim and its status, the accident, the tasks, the usage and the later checks do not change. The capture asserts that the stored status and the accident status are the same before and after each step, that the claim page shows the events and the state in its "Lifecycle" card, and counts the requests it sends: one finalise per finalised claim, one first decision per referred claim, one second approval where asked, no other write. Approve is not offered while the accident of the claim is UNCONFIRMED or DISPUTED, so the claim decisions come after the task decisions of steps 22, 29 and 31, which confirm or dismiss those accidents; the tasks decided in those steps leave no task pending on those accidents, so a claim on one of them is referred only for the other reasons (the check status, the limit of the claim type, or a proposed rejection).

**Where decisions are posted.** Decisions are posted only in steps 22, 29 and 31 (Screen 6 tasks) and in the group L claim steps that carry a decision (Screen 4); all other steps send no decision. A claim takes one first decision here, and OmniSyn would accept a second one on a held claim, so the capture refuses to give it. Neither the task decisions, nor the finalise, nor the claim decisions can be repeated on the same OmniSyn stack (a claim is finalised once), so each full run needs a fresh pair of stacks; a second run of group L stops before it posts anything, because the claims are no longer CHECKED.
<!-- END insurer-intro -->

Every claim as the insurer sees it (generated from `capture/observed.json`; the status column is the API status of the stored claim, the OmniSyn screen shows its own display label for it):

<!-- BEGIN insurer-claims -->
| Step | Scenario | Token on the bill, and where it was read | Claim | OmniSyn status | Finalised by | Route | Decision | Second approval | End state |
|---|---|---|---|---|---|---|---|---|---|
| 79 | S01 | `SYN-P01`, printout of step 05 | `CLM-5` | CLEARED | `clerk.tan` | `STRAIGHT_THROUGH` | none (paid by OmniSyn) | none | `SETTLEMENT_INSTRUCTED` |
| 80 | S02 | `SYN-P01`, result panel of step 06 (no printout) | `CLM-6` | BLOCKED | not finalisable | none | none | none | `CHECKED` |
| 81 | S03 | `SYN-P01`, printout of step 07 | `CLM-7` | ADVISORY | `clerk.tan` | `STRAIGHT_THROUGH` | none (paid by OmniSyn) | none | `SETTLEMENT_INSTRUCTED` |
| 82 | S18 | `SYN-P06`, printout of step 08 | `CLM-8` | STATUTORY_OVERRIDE | `clerk.tan` | `STRAIGHT_THROUGH` | none (paid by OmniSyn) | none | `SETTLEMENT_INSTRUCTED` |
| 83 | S08 | `SYN-P09`, result panel of step 09 (no printout) | `CLM-34` | BLOCKED | not finalisable | none | none | none | `CHECKED` |
| 84 | ERR-15 | `SYN-P04`, result panel of step 10 (no printout) | `CLM-35` | BLOCKED | not finalisable | none | none | none | `CHECKED` |
| 85 | ERR-18 | `SYN-P01`, result panel of step 11 (no printout) | `CLM-36` | BLOCKED | not finalisable | none | none | none | `CHECKED` |
| 86 | S10 | `SYN-P03`, printout of step 12 | `CLM-37` | ADVISORY | `clerk.tan` | `STRAIGHT_THROUGH` | none (paid by OmniSyn) | none | `SETTLEMENT_INSTRUCTED` |
| 87 | S12 | `SYN-P05`, printout of step 13 | `CLM-38` | CLEARED | `clerk.tan` | `STRAIGHT_THROUGH` | none (paid by OmniSyn) | none | `SETTLEMENT_INSTRUCTED` |
| 88 | S25 | `SYN-P03`, printout of step 14 | `CLM-39` | ADVISORY | `clerk.tan` | `STRAIGHT_THROUGH` | none (paid by OmniSyn) | none | `SETTLEMENT_INSTRUCTED` |
| 89 | S31 | `SYN-P14`, printout of step 15 | `CLM-40` | ADVISORY | `clerk.tan` | `STRAIGHT_THROUGH` | none (paid by OmniSyn) | none | `SETTLEMENT_INSTRUCTED` |
| 90 | S44 | `SYN-P01`, result panel of step 16 (no printout) | `CLM-1` | CLEARED | `clerk.tan` | `STRAIGHT_THROUGH` | none (paid by OmniSyn) | none | `SETTLEMENT_INSTRUCTED` |
| 91 | S33 | `SYN-P15`, printout of step 17 | `CLM-41` | CLEARED | `clerk.tan` | `STRAIGHT_THROUGH` | none (paid by OmniSyn) | none | `SETTLEMENT_INSTRUCTED` |
| 92 | ERR-25 | `SYN-P14`, printout of step 18 | `CLM-42` | REFERRED | `clerk.tan` | `REFERRED` | Decline: Walkthrough: another payer has paid in full (ERR-25), declined (synthetic data) (`AUD-20261226-000102`) | `senior.lee`: `CONFIRMED` (`AUD-20261226-000103`) | `REJECTED` |
| 93 | UNPRICED | `SYN-P01`, result panel of step 19 (no printout) | `CLM-43` | UNPRICED | not finalisable | none | none | none | `CHECKED` |
| 94 | S34 | `SYN-P06`, result panel of step 21 (no printout) | `CLM-44` | BLOCKED | not finalisable | none | none | none | `CHECKED` |
| 95 | S35 | `SYN-P06`, printout of step 23 | `CLM-45` | CLEARED | `clerk.tan` | `STRAIGHT_THROUGH` | none (paid by OmniSyn) | none | `SETTLEMENT_INSTRUCTED` |
| 96 | S36 | `SYN-P06`, result panel of step 24 (no printout) | `CLM-2` | ADVISORY | `clerk.tan` | `STRAIGHT_THROUGH` | none (paid by OmniSyn) | none | `SETTLEMENT_INSTRUCTED` |
| 97 | S37 | `SYN-P06`, printout of step 25 | `CLM-46` | ADVISORY | `clerk.tan` | `STRAIGHT_THROUGH` | none (paid by OmniSyn) | none | `SETTLEMENT_INSTRUCTED` |
| 98 | S38 | `SYN-P06`, printout of step 27 | `CLM-47` | REFERRED | `clerk.tan` | `REFERRED` | Decline: Walkthrough: the accident was dismissed on Screen 6, so the work-injury claim is not payable (synthetic data) (`AUD-20261226-000115`) | `senior.lee`: `CONFIRMED` (`AUD-20261226-000116`) | `REJECTED` |
| 99 | S39 | `SYN-P06`, printout of step 28 | `CLM-48` | REFERRED | `clerk.tan` | `REFERRED` | Decline: Walkthrough: the accident was dismissed on Screen 6, so the work-injury claim is not payable (synthetic data) (`AUD-20261226-000119`) | `senior.lee`: `CONFIRMED` (`AUD-20261226-000120`) | `REJECTED` |
| 100 | S40 | `SYN-P06`, printout of step 30 | `CLM-49` | ADVISORY | `clerk.tan` | `STRAIGHT_THROUGH` | none (paid by OmniSyn) | none | `SETTLEMENT_INSTRUCTED` |
| 101 | S22 | `SYN-P01`, printout of step 32 | `CLM-50` | CLEARED | `clerk.tan` | `STRAIGHT_THROUGH` | none (paid by OmniSyn) | none | `SETTLEMENT_INSTRUCTED` |
| 102 | S26 | `SYN-P01`, printout of step 33 | `CLM-51` | CLEARED | `clerk.tan` | `STRAIGHT_THROUGH` | none (paid by OmniSyn) | none | `SETTLEMENT_INSTRUCTED` |
| 103 | S04 | `SYN-P01`, printout of step 41 | `CLM-9` | CLEARED | `clerk.tan` | `STRAIGHT_THROUGH` | none (paid by OmniSyn) | none | `SETTLEMENT_INSTRUCTED` |
| 104 | S05 | `SYN-P01`, printout of step 42 | `CLM-10` | CLEARED | `clerk.tan` | `STRAIGHT_THROUGH` | none (paid by OmniSyn) | none | `SETTLEMENT_INSTRUCTED` |
| 105 | S06 | `SYN-P01`, printout of step 43 | `CLM-11` | CLEARED | `clerk.tan` | `STRAIGHT_THROUGH` | none (paid by OmniSyn) | none | `SETTLEMENT_INSTRUCTED` |
| 106 | S07 | `SYN-P01`, printout of step 44 | `CLM-12` | ADVISORY | `clerk.tan` | `STRAIGHT_THROUGH` | none (paid by OmniSyn) | none | `SETTLEMENT_INSTRUCTED` |
| 107 | S11 | `SYN-P03`, printout of step 45 | `CLM-13` | ADVISORY | `clerk.tan` | `STRAIGHT_THROUGH` | none (paid by OmniSyn) | none | `SETTLEMENT_INSTRUCTED` |
| 108 | S09 | `SYN-P03`, printout of step 46 | `CLM-14` | CLEARED | `clerk.tan` | `STRAIGHT_THROUGH` | none (paid by OmniSyn) | none | `SETTLEMENT_INSTRUCTED` |
| 109 | S13 | `SYN-P02`, printout of step 47 | `CLM-15` | ADVISORY | `clerk.tan` | `STRAIGHT_THROUGH` | none (paid by OmniSyn) | none | `SETTLEMENT_INSTRUCTED` |
| 110 | S14 | `SYN-P04`, printout of step 48 | `CLM-16` | CLEARED | `clerk.tan` | `STRAIGHT_THROUGH` | none (paid by OmniSyn) | none | `SETTLEMENT_INSTRUCTED` |
| 111 | S15 | `SYN-P04`, printout of step 49 | `CLM-17` | ADVISORY | `clerk.tan` | `STRAIGHT_THROUGH` | none (paid by OmniSyn) | none | `SETTLEMENT_INSTRUCTED` |
| 112 | S16 | `SYN-P07`, printout of step 50 | `CLM-18` | ADVISORY | `clerk.tan` | `STRAIGHT_THROUGH` | none (paid by OmniSyn) | none | `SETTLEMENT_INSTRUCTED` |
| 113 | S17 | `SYN-P08`, printout of step 51 | `CLM-19` | ADVISORY | `clerk.tan` | `STRAIGHT_THROUGH` | none (paid by OmniSyn) | none | `SETTLEMENT_INSTRUCTED` |
| 114 | S19 | `SYN-P01`, printout of step 52 | `CLM-20` | CLEARED | `clerk.tan` | `STRAIGHT_THROUGH` | none (paid by OmniSyn) | none | `SETTLEMENT_INSTRUCTED` |
| 115 | S20 | `SYN-P01`, printout of step 53 | `CLM-21` | ADVISORY | `clerk.tan` | `STRAIGHT_THROUGH` | none (paid by OmniSyn) | none | `SETTLEMENT_INSTRUCTED` |
| 116 | S21 | `SYN-P03`, printout of step 54 | `CLM-22` | ADVISORY | `clerk.tan` | `STRAIGHT_THROUGH` | none (paid by OmniSyn) | none | `SETTLEMENT_INSTRUCTED` |
| 117 | S23 | `SYN-P12`, printout of step 55 | `CLM-23` | CLEARED | `clerk.tan` | `REFERRED` | Approve: Walkthrough: the large work injury claim is approved after review of the employer bill (synthetic data) (`AUD-20261226-000174`) | `senior.lee`: `CONFIRMED` (`AUD-20261226-000175`) | `SETTLEMENT_INSTRUCTED` |
| 118 | S24 | `SYN-P11`, printout of step 56 | `CLM-24` | ADVISORY | `clerk.tan` | `STRAIGHT_THROUGH` | none (paid by OmniSyn) | none | `SETTLEMENT_INSTRUCTED` |
| 119 | S27 | `SYN-P07`, printout of step 57 | `CLM-25` | CLEARED | `clerk.tan` | `STRAIGHT_THROUGH` | none (paid by OmniSyn) | none | `SETTLEMENT_INSTRUCTED` |
| 120 | S28 | `SYN-P03`, printout of step 58 | `CLM-26` | ADVISORY | `clerk.tan` | `STRAIGHT_THROUGH` | none (paid by OmniSyn) | none | `SETTLEMENT_INSTRUCTED` |
| 121 | S29 | `SYN-P05`, result panel of step 59 (no printout) | `CLM-3` | ADVISORY | `clerk.tan` | `STRAIGHT_THROUGH` | none (paid by OmniSyn) | none | `SETTLEMENT_INSTRUCTED` |
| 122 | S30 | `SYN-P13`, printout of step 60 | `CLM-27` | ADVISORY | `clerk.tan` | `REFERRED` | Approve: Walkthrough: band 5B day surgery, the advisory is for information only (synthetic data) (`AUD-20261226-000191`) | `senior.lee`: `CONFIRMED` (`AUD-20261226-000192`) | `SETTLEMENT_INSTRUCTED` |
| 123 | S32 | `SYN-P14`, printout of step 61 | `CLM-28` | CLEARED | `clerk.tan` | `STRAIGHT_THROUGH` | none (paid by OmniSyn) | none | `SETTLEMENT_INSTRUCTED` |
| 124 | S42 | `SYN-P10`, printout of step 62 | `CLM-29` | ADVISORY | `clerk.tan` | `STRAIGHT_THROUGH` | none (paid by OmniSyn) | none | `SETTLEMENT_INSTRUCTED` |
| 125 | S43 | `SYN-P16`, printout of step 63 | `CLM-30` | CLEARED | `clerk.tan` | `STRAIGHT_THROUGH` | none (paid by OmniSyn) | none | `SETTLEMENT_INSTRUCTED` |
| 126 | S45 | `SYN-P01`, printout of step 64 | `CLM-31` | ADVISORY | `clerk.tan` | `REFERRED` | Hold for review: Walkthrough: the sub-limit is exhausted (ERR-37), held for review (synthetic data) (`AUD-20261226-000205`) | none | `AWAITING_ASSESSOR` |
| 127 | S46 | `SYN-P05`, result panel of step 65 (no printout) | `CLM-4` | CLEARED | `clerk.tan` | `STRAIGHT_THROUGH` | none (paid by OmniSyn) | none | `SETTLEMENT_INSTRUCTED` |
| 128 | S47 | `SYN-P05`, printout of step 66 | `CLM-32` | ADVISORY | `clerk.tan` | `STRAIGHT_THROUGH` | none (paid by OmniSyn) | none | `SETTLEMENT_INSTRUCTED` |
| 129 | S48 | `SYN-P05`, printout of step 67 | `CLM-33` | ADVISORY | `clerk.tan` | `STRAIGHT_THROUGH` | none (paid by OmniSyn) | none | `SETTLEMENT_INSTRUCTED` |
<!-- END insurer-claims -->

## A. Setup

Log in as the clerk, find a demo patient, open the visit and open the Fee Sheet. These four steps are shown once, with `SYN-P01`; every later step starts the same way with its own patient.

<!-- BEGIN step:login-picker -->
<a id="step-01"></a>
### Step 01: Log in as demo_clerk

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 01, OpenEMR only.** These steps set up the OpenEMR session and the fee sheet; the module sends nothing to OmniSyn in them.

Open the login page. Choose `demo_clerk` in the "Demo accounts" dropdown (it fills the user name), type the demo password and press Login. The OpenEMR main screen opens.

Observed in the capture of 2026-12-25: the step completed.

![input](screenshots/01-login-picker-input.png)

![output](screenshots/01-login-picker-output.png)
<!-- END step:login-picker -->

<!-- BEGIN step:patient-search -->
<a id="step-02"></a>
### Step 02: Find the patient

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 01, OpenEMR only.** These steps set up the OpenEMR session and the fee sheet; the module sends nothing to OmniSyn in them.

Type the patient token (`SYN-P01`) in the search box at the top and press Enter. The patient finder lists the patient `Synthetic P01`; click it to open the dashboard. (Patient ids equal the `Pxx` number on a fresh seed, but they change after "Reset demo"; always search by the `SYN-Pxx` token.)

Observed in the capture of 2026-12-25: the step completed.

![input](screenshots/02-patient-search-input.png)

![output](screenshots/02-patient-search-output.png)
<!-- END step:patient-search -->

<!-- BEGIN step:new-encounter -->
<a id="step-03"></a>
### Step 03: Open a visit (New Encounter)

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 01, OpenEMR only.** These steps set up the OpenEMR session and the fee sheet; the module sends nothing to OmniSyn in them.

Press the `+` (New Encounter) button next to "Select Encounter". Choose the visit category "Office Visit", type a reason and press Save. A patient has one visit per day: if one already exists, OpenEMR opens it instead of showing the form. The capture stops here when the form does not open, because it then runs on a stack that is not fresh.

Observed in the capture of 2026-12-25: the step completed.

![input](screenshots/03-new-encounter-input.png)

![output](screenshots/03-new-encounter-output.png)
<!-- END step:new-encounter -->

<!-- BEGIN step:fee-sheet-toolbar -->
<a id="step-04"></a>
### Step 04: Open the Fee Sheet and see the OmniSyn toolbar

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 01, OpenEMR only.** These steps set up the OpenEMR session and the fee sheet; the module sends nothing to OmniSyn in them.

In the visit, open the "Administrative" menu and choose "Fee Sheet". Below the code section the fee sheet now carries the OmniSyn toolbar: the **Check with OmniSyn** button, the claim type, care setting and gross SGD inputs, and the collapsed "More OmniSyn fields" part. The OmniSyn answer appears under the toolbar. If the toolbar does not appear, the logged-in user has no mapped OmniSyn role or the module is off (see the module README).

Every scenario below needs a rendering provider before a code search or a Save: pick one under "Select Providers" (the capture uses "Doctor, Demo"). On a demo stack the toolbar also carries the **Demo scenario** dropdown, which adds the lines of a scenario and fills the toolbar for you (see "Fill a scenario from the fee sheet" in group B; the capture uses it for every step it lists). The way underneath is the code search, which is also the way for a step the dropdown does not list: add a code line by choosing the code type (`CPT4` for a TOSP procedure, `HCPCS` for an `OS-` service line, `ICD10` for a diagnosis), typing the code in "Search for Additional Codes", pressing Search and choosing the code in the result list. The fee sheet then shows the code with its description and fee from the seeded code lists.

Observed in the capture of 2026-12-25: the step completed.

![input](screenshots/04-fee-sheet-toolbar-input.png)

![output](screenshots/04-fee-sheet-toolbar-output.png)
<!-- END step:fee-sheet-toolbar -->

## B. Core statuses

The statuses every clerk meets first. Patient and codes are given at each step.

Notes for all steps of groups B to D and G:

- **Birthday popup.** The seeded patients have today's date as birthday, so a "Happy Birthday" popup covers the dashboard, and the `+` New Encounter button, when you first open a patient. Close it before you continue (steps 02 and 03).
- **Badge text.** The answer panel starts with a badge in the OpenEMR theme's colours. A `CLEARED` answer without advisories or corrections shows the success badge "OmniSyn: OK"; `UNPRICED` shows the warning badge "NOT PRICED"; every other status shows the info badge "OmniSyn: <STATUS>" (a `CLEARED` answer that carries advisories or corrections included). Error codes follow as small bordered badges, and a `BLOCKED` answer adds the red "OmniSyn blocked this claim" box with a **Go back** button.
- **Code lines.** A step's codes are added by the "Demo scenario" dropdown (every step that the dropdown lists; see "Fill a scenario from the fee sheet") or, by hand, through "Search for Additional Codes" (the steps the dropdown does not list). A `CPT4` line is a seeded TOSP code of the band the scenario needs (the module sends the band); an `OS-` line is a seeded service line that only shows a description, and the gross always comes from the panel. The line table under each fee-sheet step lists the description and fee the fee sheet showed.
- **Leftover lines.** A code added on the fee sheet is only on the page until you Save; once saved it stays. If you run a step again on the same visit, the earlier saved line is still there: tick its Delete box and press Save to remove it, or (preferred) start from fresh volumes (see "Every re-run (fresh volumes)"). The "Demo scenario" dropdown deals with leftovers itself: it removes the unsaved lines of an earlier scenario from the page at once and ticks the saved ones for deletion (see below).
- **Rendering provider.** Save needs a rendering provider and the check does not. The page reloads after a code search and the dropdown can show "-- Please Select --" again, so select it again when you press Save.

### Fill a scenario from the fee sheet

On a stack started with `OMNISYN_SEED_DEMO=1`, the fee sheet of a synthetic patient (`SYN-P01` to `SYN-P16`) has a "Demo scenario" dropdown in the OmniSyn toolbar. It lists the scenarios of that patient for every workbook scenario except S41 (<!-- BEGIN dropdown-listed -->47 of the 48, plus the presets ERR-15, ERR-18, ERR-25 and UNPRICED<!-- END dropdown-listed -->; S41 sends a name and an NRIC, which the module refuses by design). Together that is <!-- BEGIN dropdown-total -->51<!-- END dropdown-total --> entries, and <!-- BEGIN dropdown-with-steps -->51<!-- END dropdown-with-steps --> of them have a step with screenshots in this walkthrough (the capture fills those steps through the dropdown; steps 41 to 67 are the ones added after the first 40, and the coverage table below gives the step of each scenario). Choose one and confirm: the page reloads with the scenario's code lines added by the fee sheet's own code search (so descriptions and fees are the seeded ones), and the toolbar is filled with its claim type, care setting, gross SGD, "More OmniSyn fields" and oncology line items. Press **Check with OmniSyn** (or Save) to see the answer. Notes:

- **Lines added by the choice are not stored yet.** The reload only shows them on the page; they become billing lines when you press Save.
- **Lines of an earlier scenario: unsaved ones are removed, saved ones are marked.** Every billing line that is not one of the scenario's codes is dealt with when you confirm. A line that exists only on the page (not saved yet, for example the lines an earlier choice added) is removed from the page at once, with its inputs, so nothing of it is posted; this also happens when the choice needs no reload. A line that is already saved gets its Delete box ticked and is struck through until you press Save: Save then deletes the ticked ones, and unticking a Delete box keeps that line (the confirm text says so; nothing is deleted before Save). A line that is one of the scenario's codes is unticked. The check ignores lines marked for deletion, so it judges exactly the scenario's lines, whatever scenarios you chose before on the same visit. Lines already billed have no Delete box and are not touched.
- **The page is locked while it reloads.** Right after you confirm, the Check button, the Save buttons and the dropdown are disabled and the status area reads "Adding scenario lines...". After the reload the status area is empty and the toolbar is filled: press Check then. A check that was still running when you chose a scenario is dropped, so an old answer never shows over the new scenario. If the reload has not arrived after about 30 seconds (a failed or very slow submit), the toolbar is enabled again so it never stays stuck; a reload that finishes later still fills the scenario. Whenever an attempt ends without a reload (the lock timer, the cleanup timer, a page restored from the browser's back-forward cache, a failed submit), the dropdown goes back to the placeholder, so the same scenario can be chosen again.
- S18 leaves the claim type empty because setting it changes the answer (ADVISORY instead of STATUTORY_OVERRIDE); every other scenario fills all three. S05 (band 3A, inpatient) fills the claim type `DAY_SURGERY` with the care setting `INPATIENT` as a stand-in: the engine fixture has no claim type for it, and the recorded live run of 2026-12-14 answered CLEARED with this value (step 42 shows what the capture of this walkthrough observed).
- Gross is the fixture's gross, not the sum of the code lines (for example S45: 11000 against one 9000 line), because the expected answer depends on it. S11 is the exception: 135 + 285 = 420.
- **Fees of nine codes (demo list prices).** Since the fee overlay (`data/catalogue/fee_overlay.json`), the nine TOSP codes that scenarios add and that the dump left without a fee carry a fee: SA710B=2200.00, SA702B=1600.00, SA706B=1200.00, SA701B=3600.00, SA704B=210.00, SA705B=5500.00, SA711B=4000.00, SA702R=3800.00, SA804B=22000.00 (demo list prices, applied on every provisioning where the code has no fee and no standard price; a fee set by an admin is kept). The capture of <!-- BEGIN capture-date -->2026-12-25<!-- END capture-date --> ran on a stack provisioned with the overlay, so its "Fee shown" columns show these fees (the line tables of the steps that add these codes show them). The fee is not sent to OmniSyn, so no status depends on it.
- A code line that is already on the fee sheet is not added twice. When every code is already there the page does not reload: the Delete boxes and the toolbar are updated in place.
- Choosing the empty entry clears the toolbar inputs only.
- It does not set the visit date. S36, S44, S29 and S46 carry the date the visit must have (2026-11-27, the rule as-of date of OmniSyn, `RULE_YEAR_AS_OF`, under which the usage draws of those accidents are kept): the capture sets it on the New Encounter form (S44 and S36 in group H, S29 and S46 in group J). The module's scenario data says that S46 answers ADVISORY when it is undated and is meant for the dated visit after S29; the capture runs it only dated. S45 and S48 are run on an undated visit (the engine fixture status is the expectation), and S35 follows the back-office answer of its predecessor step (step 22).
- Order and usage: a patient has one visit a day and OmniSyn keeps usage between checks. Test one patient's scenarios in one visit, in id order, except that S11 comes before S09, S10 and S25 (CDMP balances); the shared accident policy (S19, S20, S44 to S48) can also make an answer depend on the order. Start from fresh stacks to repeat a run. The capture runs the groups in the order H, J, A, B, I, C, D, E, G, F, so for one patient it departs from id order in these places: `SYN-P01` (S44 first, because its visit is dated; S45 before S22 and S26), `SYN-P03` (S21 and S28 before S10 and S25), `SYN-P05` (S12 after S29, S46, S47 and S48) and `SYN-P14` (S32 before S31). The exception named above is kept: S11, then S09, before S10 and S25.
- The recorded live run of 2026-12-14 (`docs/evidence/clerk-parity-live-2026-12-14.json` of the module) answered a status other than the engine fixture's for: <!-- BEGIN live-differences -->S11 (CLEARED), S14 (ADVISORY), S17 (CLEARED), S19 (ADVISORY), S23 (BLOCKED), S29 (CLEARED), S43 (BLOCKED), S46 (ADVISORY)<!-- END live-differences -->. That is history of an earlier run on the shared demo API, shown in the "Recorded live" column of "Divergence notes"; the steps of this walkthrough expect the fixture status and report what this capture observed.
- The answer to compare with is the engine fixture's status, not the workbook text: for some rows the two differ (see the table below).
- The site-local code of the UNPRICED scenario is created by an admin, so that scenario is listed only once the code exists.
- Real patients and stacks without the demo seed do not show the dropdown.
- **The dropdown is offered on a new sheet only.** Choosing a scenario adds its code lines, which are not stored in the billing table until Save, so the sheet is still a new sheet after the choice. On a saved sheet the toolbar shows no dropdown: the claim type and the care setting are refilled from the last Check and locked, and Gross is read only at the sum of the saved fees. Steps 05 to 67 follow that rule in the current capture (each starts on a new sheet and fills it from the dropdown); step 68 shows the choice on a new sheet, step 70 the print before Save (total only), step 71 the saved sheet after Save and step 72 the print with the items after Save (see section K).
- If no rendering provider is chosen, the dropdown selects "Doctor, Demo" when the fee sheet lists that name; otherwise select it as above.

#### The dropdown in screenshots

<!-- BEGIN dropdown-demo -->
These pictures show the dropdown itself. They were taken in group A on the visit of `SYN-P01`, right after step 04, and no check was pressed, so they draw no OmniSyn usage. They are not among the 262 step screenshots; the files are in [`screenshots-dropdown/`](screenshots-dropdown/).

**D1.** The fee sheet toolbar with the dropdown closed: the placeholder "Demo scenario" is shown, the toolbar inputs are empty and no code line is on the sheet.

![D1: placeholder](screenshots-dropdown/D1-placeholder-closed.png)

**D2.** The list of scenarios. A headless browser cannot photograph the native pop-up of a dropdown, so for this picture the capture expands the select in place (it sets the select's size to the number of rows shown); the page and the entries are the real ones, nothing is edited in the image. The list scrolls for the rest.

![D2: open-list](screenshots-dropdown/D2-open-list.png)

**D3.** After choosing S01 and confirming: the scenario's code line is on the fee sheet, the toolbar is filled with its claim type, care setting and gross SGD, and the dropdown is back on the placeholder.

![D3: choose](screenshots-dropdown/D3-s01-chosen.png)

**D4.** After then choosing S03 (two lines): the unsaved line of S01 is gone from the page (it is removed, not struck through), and only S03's two lines and toolbar values are shown.

![D4: choose](screenshots-dropdown/D4-s03-replaces-s01.png)

Read back from the page: before the choice the code lines were CPT4 SA710B; after it CPT4 SA706B, CPT4 SA701B. The line of S01 is no longer on the page.

**D5.** Right after the confirm, while the lines are being added: the dropdown and the buttons are locked and the status area reads "Adding scenario lines...". The state lasts a moment, so the capture slows the form submit down by about four seconds to photograph it, and grows the window to the height of the page first, so that the toolbar and the status area are both inside the picture (the capture checks that the busy text lies inside the visible area and records it); nothing else is changed.

![D5: busy](screenshots-dropdown/D5-busy.png)

Measured on the page right before the picture: the busy text is inside the visible area, and so is the toolbar (yes) and the status area (yes).

The browser asks for a confirmation after each choice (a native dialog, which a screenshot cannot show). Its text in this capture: "Add the code lines of this scenario to the fee sheet and fill the OmniSyn fields? Saved lines that are not part of this scenario are marked for deletion and are removed when you press Save. Nothing is deleted before that."

The list has 14 scenarios (the options of the module's `data/demo_scenarios.json`).

53 steps with a fill: 51 through the dropdown (S01, S02, S03, S18, S08, ERR-15, ERR-18, S10, S12, S25, S31, S44, S33, ERR-25, UNPRICED, S34, S35, S36, S37, S38, S39, S40, S22, S26, S04, S05, S06, S07, S11, S09, S13, S14, S15, S16, S17, S19, S20, S21, S23, S24, S27, S28, S29, S30, S32, S42, S43, S45, S46, S47, S48), 2 by hand (replay-late-1: a failure-injection step that the dropdown does not list; S41: the gap step: it is not in the dropdown by design, and the capture only sets the claim type and opens "More OmniSyn fields" by hand). For all 51 dropdown steps the page read back after the fill equals the scenario of `capture/scenarios.json` (claim type, care setting, gross, "More OmniSyn fields", oncology rows and code lines).

The dropdown is offered on a new fee sheet only. Choosing a scenario adds its lines to the page, but they are not stored until Save, so the sheet is still new after the choice; every step from 05 to 67 follows this rule in the current capture. Step 68 shows the choice on a new sheet, step 70 the print before Save (total only), step 71 the sheet after Save (claim type and care setting from the last Check, locked, Gross read only, no dropdown) and step 72 the print with the items after Save.

Styling, read from the page by the capture (`styling` in `capture/observed.json`): the Check button has the classes `btn btn-primary btn-sm omnisyn-check-button`; the dropdown `form-control form-control-sm omnisyn-demo-scenario`; the status badge of replay-late-1 `badge badge-warning` (OmniSyn: not checked). These are the Bootstrap classes of the OpenEMR theme.
<!-- END dropdown-demo -->

### Workbook v12 versus the engine fixture

The dropdown checks the status of the engine fixture, not the free text of the workbook (OmniSyn_Master_Data_v12.xlsx, sheet "Scenarios"). For five rows the two differ: the workbook text describes a correction, an interception or a gate, while the engine fixture and the recorded live run of 2026-12-14 return CLEARED. The steps that capture them (S04, S05, S06 and S27 in steps 41, 42, 43 and 57, S22 in step 32) report what OmniSyn answered in this capture.

| Scenario | Workbook text | Engine fixture and live run |
|---|---|---|
| S04 | CORRECTED | CLEARED |
| S05 | Intercepted (Setting Alert) | CLEARED |
| S06 | Settlement Gate | CLEARED |
| S22 | Intercepted (e-LOG Delta Gate) | CLEARED |
| S27 | Claim Covered, e-LOG Declined (Pre-Check #7) | CLEARED |

The workbook text of these rows was not verified by the run: the module has no e-LOG or settlement-gate call, so only the fee-sheet check is tested. S41 is not in the dropdown, because the module never sends identity fields. UNPRICED is listed only once an admin has made the site-local code `SITE-LOCAL-1`.

<!-- BEGIN step:S01 -->
<a id="step-05"></a>
### Step 05: S01: cleared with no corrections

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 05, OpenEMR side.** Result in OmniSyn: [step 79](#step-79) (Screen 4).

Patient `SYN-P01`. Chosen in the Demo scenario dropdown: "S01: cleared with no corrections". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: CPT4 `SA710B` (TOSP band 1B), a TOSP procedure. Panel: Claim type `DAY_SURGERY`, Care setting `DAY_SURGERY`, Gross SGD `2200`. Press **Check with OmniSyn**.

Expected (class R): `CLEARED`.

Observed in the capture of 2026-12-25: `CLEARED`.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| CPT4 | `SA710B` | [1B] BREAST, VARIOUS LESIONS, TRUCUT BIOPSY, ULTRASOUND GUIDED OR STEREOTACTIC (SINGLE) | 2200 |

The bill (the printout) shows the patient token `SYN-P01` in the box "Patient token"; the insurer finds the claim by it (step 79).

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 79.

![input](screenshots/05-s01-cleared-input.png)

![output](screenshots/05-s01-cleared-output.png)

**Printout after Save.** The same scenario was saved on a fresh visit, the visit was reopened (saved-sheet toolbar), Check was pressed again and then "Print patient cost estimate": the printout lists 1 saved fee sheet item(s), its total `S$2200` equals the Bill of the panel (Yes), and no total-only confirm box appeared. The picture is the HTML of the module's print answer re-rendered in a browser page, because the real printout goes to the printer dialog.

![printout](screenshots/05-s01-cleared-printout.png)
<!-- END step:S01 -->

<!-- BEGIN step:claim-s01 -->
<a id="step-79"></a>
### Step 79: S01: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), straight through, settlement instructed by OmniSyn

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 05, OmniSyn side.** Shows the result of [step 05](#step-05) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S01 (step 05). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the printout of step 05 (the bill); the token narrows the list to the claims of the patient, and the claim of S01 is picked among them by the estimate number printed on the bill (the claim reference of the row). The claim is CLEARED and, by the limit of its claim type and the open tasks, expected to go straight through: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use); OmniSyn proposes an outcome, routes the claim without an assessor and instructs settlement itself. No decision is given. **Output:** the page of the claim in the state SETTLEMENT_INSTRUCTED, framed on the "Lifecycle" card (events FINALISED, PROPOSED and SETTLEMENT_INSTRUCTED, the last one by the system) with the settlement instruction below it. The stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P01`, read from the printout of step 05 (the bill). The claim `CLM-5` (reference from the result panel) is row 14 of 15 on the page (15 claims matched).
- The claim page shows member `SYN-P01`, type `DAY_SURGERY`, source `OPENEMR`, status `CLEARED` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 2200 and known total 2200. The panel of step 05 showed status `CLEARED`, settlement total 2200 and Bill 2200; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `CLEARED`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `PAY` and routed it `STRAIGHT_THROUGH`: "Clean claim within the straight-through limit: no assessor needed". The stamp is `AUD-20261226-000073`. OmniSyn instructed settlement itself: template `SI-01`, instructed amount 2200.
- The claim page ends in the state `SETTLEMENT_INSTRUCTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), SETTLEMENT_INSTRUCTED (omnisyn, SYSTEM). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `CLEARED` before and `CLEARED` after; the accident status was `none` before and `none` after.
- Requests sent by this step: finalise 1, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/79-omnisyn-claim-s01-cleared-input.png)

![output](screenshots/79-omnisyn-claim-s01-cleared-output.png)
<!-- END step:claim-s01 -->

<!-- BEGIN step:S02 -->
<a id="step-06"></a>
### Step 06: S02: screening colonoscopy under the age gate (ERR-03)

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 06, OpenEMR side.** Result in OmniSyn: [step 80](#step-80) (Screen 4).

Patient `SYN-P01`. Chosen in the Demo scenario dropdown: "S02: screening colonoscopy under the age gate (ERR-03)". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: CPT4 `SA702B` (TOSP band 2C), a TOSP procedure. Panel: Claim type `DAY_SURGERY`, Care setting `DAY_SURGERY`, Gross SGD `1600`. "More OmniSyn fields": Screening = `Yes`. Press **Save** (the check runs first).

Expected (class R): `BLOCKED`, error codes ERR-03. Save is blocked and the page stays.

Save is blocked and the page stays: the dialog appears; "Go back" closes the dialog.

Observed in the capture of 2026-12-25: `BLOCKED`, error codes ERR-03; Save was blocked (not submitted).

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| CPT4 | `SA702B` | [2C] BREAST, DUCTAL LESIONS, MICRODOCHECTOMY (UNILATERAL) | 1600 |

This step has no printout, so the insurer view (step 80) uses the patient token `SYN-P01` of the result panel.

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 80.

![input](screenshots/06-s02-screening-blocked-input.png)

![output](screenshots/06-s02-screening-blocked-output.png)

**Printout after Save.** Not captured for this step: the panel of the BLOCKED answer offers no Print button.
<!-- END step:S02 -->

<!-- BEGIN step:claim-s02 -->
<a id="step-80"></a>
### Step 80: S02: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), not finalisable, stays CHECKED

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 06, OmniSyn side.** Shows the result of [step 06](#step-06) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S02 (step 06). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the result panel of step 06 (that step has no printout, see below); the token narrows the list to the claims of the patient, and the claim of S02 is picked among them by the claim reference of the result panel (that step has no printout). S02 is BLOCKED: OmniSyn refuses to finalise a check with that status until the input is fixed and checked again, so the claim stays CHECKED, the page offers no decision form (a note gives OmniSyn's reason) and nothing is posted for it. **Output:** the page of the claim, framed on the "Lifecycle" card, which says that nothing has happened to the claim since the check.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P01`, read from the result panel of step 06 (that step has no printout, see below): the panel of the BLOCKED answer offers no Print button. The claim `CLM-6` (reference from the result panel) is row 13 of 15 on the page (15 claims matched).
- The claim page shows member `SYN-P01`, type `DAY_SURGERY`, source `OPENEMR`, status `BLOCKED` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 1600 and known total 1600. The panel of step 06 showed status `BLOCKED`, settlement total 1600 and Bill 1600; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `BLOCKED`.
- No decision was recorded on the claim before this step: yes.
- Finalise: not offered. Before this step the claim was `CHECKED` and OmniSyn disabled FINALISE with the reason "a BLOCKED check cannot be finalised: fix the input and check again". Nothing was finalised or decided; the claim page shows the state `CHECKED` and the note "the claim is CHECKED, not AWAITING_ASSESSOR".
- The claim page ends in the state `CHECKED`; recorded events: none. The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `BLOCKED` before and `BLOCKED` after; the accident status was `none` before and `none` after.
- Requests sent by this step: finalise 0, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/80-omnisyn-claim-s02-screening-blocked-input.png)

![output](screenshots/80-omnisyn-claim-s02-screening-blocked-output.png)
<!-- END step:claim-s02 -->

<!-- BEGIN step:S03 -->
<a id="step-07"></a>
### Step 07: S03: unbundling pair, two corrections

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 07, OpenEMR side.** Result in OmniSyn: [step 81](#step-81) (Screen 4).

Patient `SYN-P01`. Chosen in the Demo scenario dropdown: "S03: unbundling pair, two corrections". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet lines: CPT4 `SA706B` (TOSP band 2C), a TOSP procedure; CPT4 `SA701B` (TOSP band 3A), a TOSP procedure. Panel: Claim type `DAY_SURGERY`, Care setting `DAY_SURGERY`, Gross SGD `4800`. Press **Check with OmniSyn**.

Expected (class R): `ADVISORY`, error codes ERR-17, ERR-01.

The two CPT4 lines are different TOSP codes of the bands `2C` and `3A`, so the module sends two bands.

Observed in the capture of 2026-12-25: `ADVISORY`, error codes ERR-17, ERR-01.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| CPT4 | `SA706B` | [2C] BREAST, LUMPS, IMAGING GUIDED VACUUM ASSISTED BIOPSY, > 1 LESIONS | 1200 |
| CPT4 | `SA701B` | [3A] BREAST, DUCTAL LESIONS, MICRODOCHECTOMY (BILATERAL) | 3600 |

The bill (the printout) shows the patient token `SYN-P01` in the box "Patient token"; the insurer finds the claim by it (step 81).

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 81.

![input](screenshots/07-s03-unbundling-advisory-input.png)

![output](screenshots/07-s03-unbundling-advisory-output.png)

**Printout after Save.** The same scenario was saved on a fresh visit, the visit was reopened (saved-sheet toolbar), Check was pressed again and then "Print patient cost estimate": the printout lists 2 saved fee sheet item(s), its total `S$4800` equals the Bill of the panel (Yes), and no total-only confirm box appeared. The picture is the HTML of the module's print answer re-rendered in a browser page, because the real printout goes to the printer dialog.

![printout](screenshots/07-s03-unbundling-advisory-printout.png)
<!-- END step:S03 -->

<!-- BEGIN step:claim-s03 -->
<a id="step-81"></a>
### Step 81: S03: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), straight through, settlement instructed by OmniSyn

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 07, OmniSyn side.** Shows the result of [step 07](#step-07) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S03 (step 07). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the printout of step 07 (the bill); the token narrows the list to the claims of the patient, and the claim of S03 is picked among them by the estimate number printed on the bill (the claim reference of the row). The claim is ADVISORY and, by the limit of its claim type and the open tasks, expected to go straight through: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use); OmniSyn proposes an outcome, routes the claim without an assessor and instructs settlement itself. No decision is given. **Output:** the page of the claim in the state SETTLEMENT_INSTRUCTED, framed on the "Lifecycle" card (events FINALISED, PROPOSED and SETTLEMENT_INSTRUCTED, the last one by the system) with the settlement instruction below it. The stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P01`, read from the printout of step 07 (the bill). The claim `CLM-7` (reference from the result panel) is row 12 of 15 on the page (15 claims matched).
- The claim page shows member `SYN-P01`, type `DAY_SURGERY`, source `OPENEMR`, status `ADVISORY` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 4800 and known total 4800. The panel of step 07 showed status `ADVISORY`, settlement total 4800 and Bill 4800; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `ADVISORY`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `ADJUST` and routed it `STRAIGHT_THROUGH`: "Clean claim within the straight-through limit: no assessor needed". The stamp is `AUD-20261226-000076`. OmniSyn instructed settlement itself: template `SI-01`, instructed amount 4800.
- The claim page ends in the state `SETTLEMENT_INSTRUCTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), SETTLEMENT_INSTRUCTED (omnisyn, SYSTEM). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `ADVISORY` before and `ADVISORY` after; the accident status was `none` before and `none` after.
- Requests sent by this step: finalise 1, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/81-omnisyn-claim-s03-unbundling-advisory-input.png)

![output](screenshots/81-omnisyn-claim-s03-unbundling-advisory-output.png)
<!-- END step:claim-s03 -->

<!-- BEGIN step:S18 -->
<a id="step-08"></a>
### Step 08: S18: statutory override (claim type stays empty on purpose)

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 08, OpenEMR side.** Result in OmniSyn: [step 82](#step-82) (Screen 4).

Patient `SYN-P06`. Chosen in the Demo scenario dropdown: "S18: statutory override (claim type stays empty on purpose)". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: CPT4 `SA702R` (TOSP band 5A), a TOSP procedure. Panel: Care setting `DAY_SURGERY`, Gross SGD `3800`. Press **Check with OmniSyn**.

Expected (class R): `STATUTORY_OVERRIDE`, error codes ERR-09.

The claim type is left empty on purpose: OmniSyn derives STATUTORY_OVERRIDE only when no claim type is sent (with `DAY_SURGERY` the answer is ADVISORY).

Observed in the capture of 2026-12-25: `STATUTORY_OVERRIDE`, error codes ERR-09.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| CPT4 | `SA702R` | [5A] RADIOTHERAPY, INTERSTITIAL BRACHYTHERAPY (WITHOUT OPEN SURGERY): PROSTATE | 3800 |

The bill (the printout) shows the patient token `SYN-P06` in the box "Patient token"; the insurer finds the claim by it (step 82).

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 82.

![input](screenshots/08-s18-statutory-override-input.png)

![output](screenshots/08-s18-statutory-override-output.png)

**Printout after Save.** The same scenario was saved on a fresh visit, the visit was reopened (saved-sheet toolbar), Check was pressed again and then "Print patient cost estimate": the printout lists 1 saved fee sheet item(s), its total `S$3800` equals the Bill of the panel (Yes), and no total-only confirm box appeared. The picture is the HTML of the module's print answer re-rendered in a browser page, because the real printout goes to the printer dialog.

![printout](screenshots/08-s18-statutory-override-printout.png)
<!-- END step:S18 -->

<!-- BEGIN step:claim-s18 -->
<a id="step-82"></a>
### Step 82: S18: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), straight through, settlement instructed by OmniSyn

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 08, OmniSyn side.** Shows the result of [step 08](#step-08) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S18 (step 08). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the printout of step 08 (the bill); the token narrows the list to the claims of the patient, and the claim of S18 is picked among them by the estimate number printed on the bill (the claim reference of the row). The claim is STATUTORY_OVERRIDE and, by the limit of its claim type and the open tasks, expected to go straight through: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use); OmniSyn proposes an outcome, routes the claim without an assessor and instructs settlement itself. No decision is given. **Output:** the page of the claim in the state SETTLEMENT_INSTRUCTED, framed on the "Lifecycle" card (events FINALISED, PROPOSED and SETTLEMENT_INSTRUCTED, the last one by the system) with the settlement instruction below it. The stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P06`, read from the printout of step 08 (the bill). The claim `CLM-8` (reference from the result panel) is row 7 of 8 on the page (8 claims matched).
- The claim page shows member `SYN-P06`, type `null`, source `OPENEMR`, status `STATUTORY_OVERRIDE` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 3800 and known total 3800. The panel of step 08 showed status `STATUTORY_OVERRIDE`, settlement total 3800 and Bill 3800; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `STATUTORY_OVERRIDE`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `ADJUST` and routed it `STRAIGHT_THROUGH`: "Clean claim within the straight-through limit: no assessor needed". The stamp is `AUD-20261226-000079`. OmniSyn instructed settlement itself: template `SI-05`, instructed amount 3800.
- The claim page ends in the state `SETTLEMENT_INSTRUCTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), SETTLEMENT_INSTRUCTED (omnisyn, SYSTEM). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `STATUTORY_OVERRIDE` before and `STATUTORY_OVERRIDE` after; the accident status was `none` before and `none` after.
- Requests sent by this step: finalise 1, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/82-omnisyn-claim-s18-statutory-override-input.png)

![output](screenshots/82-omnisyn-claim-s18-statutory-override-output.png)
<!-- END step:claim-s18 -->

## C. Clerk fields

Scenarios that need the optional "More OmniSyn fields" (a claim type first shows the group that belongs to it).

<!-- BEGIN step:S08 -->
<a id="step-09"></a>
### Step 09: S08 and ERR-14: minor without a guardian

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 09, OpenEMR side.** Result in OmniSyn: [step 83](#step-83) (Screen 4).

Patient `SYN-P09`. Chosen in the Demo scenario dropdown: "S08 and ERR-14: minor without a guardian". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: CPT4 `SA711B` (TOSP band 3B), a TOSP procedure. Panel: Claim type `DAY_SURGERY`, Care setting `DAY_SURGERY`, Gross SGD `6200`. Press **Check with OmniSyn**.

Expected (class R): `BLOCKED`, error codes ERR-14.

Observed in the capture of 2026-12-25: `BLOCKED`, error codes ERR-14.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| CPT4 | `SA711B` | [3B] BREAST, VARIOUS LESIONS, WIRE LOCALISATION, EXCISION (MULTIPLE) | 6200 |

This step has no printout, so the insurer view (step 83) uses the patient token `SYN-P09` of the result panel.

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 83.

![input](screenshots/09-s08-minor-no-guardian-input.png)

![output](screenshots/09-s08-minor-no-guardian-output.png)

**Printout after Save.** Not captured for this step: the panel of the BLOCKED answer offers no Print button.
<!-- END step:S08 -->

<!-- BEGIN step:claim-s08 -->
<a id="step-83"></a>
### Step 83: S08: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), not finalisable, stays CHECKED

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 09, OmniSyn side.** Shows the result of [step 09](#step-09) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S08 (step 09). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the result panel of step 09 (that step has no printout, see below); the token narrows the list to the claims of the patient, and the claim of S08 is picked among them by the claim reference of the result panel (that step has no printout). S08 is BLOCKED: OmniSyn refuses to finalise a check with that status until the input is fixed and checked again, so the claim stays CHECKED, the page offers no decision form (a note gives OmniSyn's reason) and nothing is posted for it. **Output:** the page of the claim, framed on the "Lifecycle" card, which says that nothing has happened to the claim since the check.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P09`, read from the result panel of step 09 (that step has no printout, see below): the panel of the BLOCKED answer offers no Print button. The claim `CLM-34` (reference from the result panel) is row 1 of 1 on the page (1 claims matched).
- The claim page shows member `SYN-P09`, type `DAY_SURGERY`, source `OPENEMR`, status `BLOCKED` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 6200 and known total 6200. The panel of step 09 showed status `BLOCKED`, settlement total 6200 and Bill 6200; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `BLOCKED`.
- No decision was recorded on the claim before this step: yes.
- Finalise: not offered. Before this step the claim was `CHECKED` and OmniSyn disabled FINALISE with the reason "a BLOCKED check cannot be finalised: fix the input and check again". Nothing was finalised or decided; the claim page shows the state `CHECKED` and the note "the claim is CHECKED, not AWAITING_ASSESSOR".
- The claim page ends in the state `CHECKED`; recorded events: none. The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `BLOCKED` before and `BLOCKED` after; the accident status was `none` before and `none` after.
- Requests sent by this step: finalise 0, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/83-omnisyn-claim-s08-minor-no-guardian-input.png)

![output](screenshots/83-omnisyn-claim-s08-minor-no-guardian-output.png)
<!-- END step:claim-s08 -->

<!-- BEGIN step:ERR-15 -->
<a id="step-10"></a>
### Step 10: ERR-15: named doctor

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 10, OpenEMR side.** Result in OmniSyn: [step 84](#step-84) (Screen 4).

Patient `SYN-P04`. Chosen in the Demo scenario dropdown: "ERR-15: named doctor". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: CPT4 `SA704B` (TOSP band 2B), a TOSP procedure. Panel: Claim type `DAY_SURGERY`, Care setting `DAY_SURGERY`, Gross SGD `210`. "More OmniSyn fields": Named doctor = `Yes`. Press **Check with OmniSyn**.

Expected (class R): `BLOCKED`, error codes ERR-15.

Observed in the capture of 2026-12-25: `BLOCKED`, error codes ERR-15.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| CPT4 | `SA704B` | [2B] BREAST, LUMPS, IMAGING GUIDED VACUUM ASSISTED BIOPSY, SINGLE LESION | 210 |

This step has no printout, so the insurer view (step 84) uses the patient token `SYN-P04` of the result panel.

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 84.

![input](screenshots/10-err15-named-doctor-input.png)

![output](screenshots/10-err15-named-doctor-output.png)

**Printout after Save.** Not captured for this step: the panel of the BLOCKED answer offers no Print button.
<!-- END step:ERR-15 -->

<!-- BEGIN step:claim-err-15 -->
<a id="step-84"></a>
### Step 84: ERR-15: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), not finalisable, stays CHECKED

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 10, OmniSyn side.** Shows the result of [step 10](#step-10) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of ERR-15 (step 10). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the result panel of step 10 (that step has no printout, see below); the token narrows the list to the claims of the patient, and the claim of ERR-15 is picked among them by the claim reference of the result panel (that step has no printout). ERR-15 is BLOCKED: OmniSyn refuses to finalise a check with that status until the input is fixed and checked again, so the claim stays CHECKED, the page offers no decision form (a note gives OmniSyn's reason) and nothing is posted for it. **Output:** the page of the claim, framed on the "Lifecycle" card, which says that nothing has happened to the claim since the check.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P04`, read from the result panel of step 10 (that step has no printout, see below): the panel of the BLOCKED answer offers no Print button. The claim `CLM-35` (reference from the result panel) is row 1 of 3 on the page (3 claims matched).
- The claim page shows member `SYN-P04`, type `DAY_SURGERY`, source `OPENEMR`, status `BLOCKED` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 210 and known total 210. The panel of step 10 showed status `BLOCKED`, settlement total 210 and Bill 210; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `BLOCKED`.
- No decision was recorded on the claim before this step: yes.
- Finalise: not offered. Before this step the claim was `CHECKED` and OmniSyn disabled FINALISE with the reason "a BLOCKED check cannot be finalised: fix the input and check again". Nothing was finalised or decided; the claim page shows the state `CHECKED` and the note "the claim is CHECKED, not AWAITING_ASSESSOR".
- The claim page ends in the state `CHECKED`; recorded events: none. The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `BLOCKED` before and `BLOCKED` after; the accident status was `none` before and `none` after.
- Requests sent by this step: finalise 0, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/84-omnisyn-claim-err15-named-doctor-input.png)

![output](screenshots/84-omnisyn-claim-err15-named-doctor-output.png)
<!-- END step:claim-err-15 -->

<!-- BEGIN step:ERR-18 -->
<a id="step-11"></a>
### Step 11: ERR-18: approved e-LOG amount

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 11, OpenEMR side.** Result in OmniSyn: [step 85](#step-85) (Screen 4).

Patient `SYN-P01`. Chosen in the Demo scenario dropdown: "ERR-18: approved e-LOG amount". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: CPT4 `OSD-2B-POLYP` (TOSP band 2B), a TOSP procedure. Panel: Claim type `DAY_SURGERY`, Care setting `DAY_SURGERY`, Gross SGD `6200`. "More OmniSyn fields": Approved e-LOG SGD = `4800`. Press **Check with OmniSyn**.

Expected (class R): `BLOCKED`, error codes ERR-18.

Observed in the capture of 2026-12-25: `BLOCKED`, error codes ERR-18.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| CPT4 | `OSD-2B-POLYP` | [2B] COLON, COLONOSCOPY WITH POLYPECTOMY - OMNISYN DEMO CODE (WORKBOOK BAND 2B) | 6200 |

This step has no printout, so the insurer view (step 85) uses the patient token `SYN-P01` of the result panel.

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 85.

![input](screenshots/11-err18-approved-log-input.png)

![output](screenshots/11-err18-approved-log-output.png)

**Printout after Save.** Not captured for this step: the panel of the BLOCKED answer offers no Print button.
<!-- END step:ERR-18 -->

<!-- BEGIN step:claim-err-18 -->
<a id="step-85"></a>
### Step 85: ERR-18: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), not finalisable, stays CHECKED

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 11, OmniSyn side.** Shows the result of [step 11](#step-11) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of ERR-18 (step 11). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the result panel of step 11 (that step has no printout, see below); the token narrows the list to the claims of the patient, and the claim of ERR-18 is picked among them by the claim reference of the result panel (that step has no printout). ERR-18 is BLOCKED: OmniSyn refuses to finalise a check with that status until the input is fixed and checked again, so the claim stays CHECKED, the page offers no decision form (a note gives OmniSyn's reason) and nothing is posted for it. **Output:** the page of the claim, framed on the "Lifecycle" card, which says that nothing has happened to the claim since the check.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P01`, read from the result panel of step 11 (that step has no printout, see below): the panel of the BLOCKED answer offers no Print button. The claim `CLM-36` (reference from the result panel) is row 4 of 15 on the page (15 claims matched).
- The claim page shows member `SYN-P01`, type `DAY_SURGERY`, source `OPENEMR`, status `BLOCKED` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 6200 and known total 6200. The panel of step 11 showed status `BLOCKED`, settlement total 6200 and Bill 6200; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `BLOCKED`.
- No decision was recorded on the claim before this step: yes.
- Finalise: not offered. Before this step the claim was `CHECKED` and OmniSyn disabled FINALISE with the reason "a BLOCKED check cannot be finalised: fix the input and check again". Nothing was finalised or decided; the claim page shows the state `CHECKED` and the note "the claim is CHECKED, not AWAITING_ASSESSOR".
- The claim page ends in the state `CHECKED`; recorded events: none. The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `BLOCKED` before and `BLOCKED` after; the accident status was `none` before and `none` after.
- Requests sent by this step: finalise 0, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/85-omnisyn-claim-err18-approved-log-input.png)

![output](screenshots/85-omnisyn-claim-err18-approved-log-output.png)
<!-- END step:claim-err-18 -->

<!-- BEGIN step:S10 -->
<a id="step-12"></a>
### Step 12: S10: CDMP scheme, single chronicity, not the enrolled clinic

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 12, OpenEMR side.** Result in OmniSyn: [step 86](#step-86) (Screen 4).

Patient `SYN-P03`. Chosen in the Demo scenario dropdown: "S10: CDMP scheme, single chronicity, not the enrolled clinic". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: HCPCS `OS-CDMP-SG`, an OmniSyn service line. Panel: Claim type `CDMP`, Care setting `OUTPATIENT`, Gross SGD `110`. "More OmniSyn fields": Scheme = `CDMP`, CDMP chronicity = `SINGLE`, Enrolled clinic = `No`. Press **Check with OmniSyn**.

Expected (class R): `ADVISORY`, error codes ERR-12.

Observed in the capture of 2026-12-25: `ADVISORY`, error codes ERR-12.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| HCPCS | `OS-CDMP-SG` | Chronic disease consultation - single condition (CDMP) | 110 |

The bill (the printout) shows the patient token `SYN-P03` in the box "Patient token"; the insurer finds the claim by it (step 86).

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 86.

![input](screenshots/12-s10-cdmp-input.png)

![output](screenshots/12-s10-cdmp-output.png)

**Printout after Save.** The same scenario was saved on a fresh visit, the visit was reopened (saved-sheet toolbar), Check was pressed again and then "Print patient cost estimate": the printout lists 1 saved fee sheet item(s), its total `S$110` equals the Bill of the panel (Yes), and no total-only confirm box appeared. The picture is the HTML of the module's print answer re-rendered in a browser page, because the real printout goes to the printer dialog.

![printout](screenshots/12-s10-cdmp-printout.png)
<!-- END step:S10 -->

<!-- BEGIN step:claim-s10 -->
<a id="step-86"></a>
### Step 86: S10: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), straight through, settlement instructed by OmniSyn

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 12, OmniSyn side.** Shows the result of [step 12](#step-12) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S10 (step 12). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the printout of step 12 (the bill); the token narrows the list to the claims of the patient, and the claim of S10 is picked among them by the estimate number printed on the bill (the claim reference of the row). The claim is ADVISORY and, by the limit of its claim type and the open tasks, expected to go straight through: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use); OmniSyn proposes an outcome, routes the claim without an assessor and instructs settlement itself. No decision is given. **Output:** the page of the claim in the state SETTLEMENT_INSTRUCTED, framed on the "Lifecycle" card (events FINALISED, PROPOSED and SETTLEMENT_INSTRUCTED, the last one by the system) with the settlement instruction below it. The stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P03`, read from the printout of step 12 (the bill). The claim `CLM-37` (reference from the result panel) is row 2 of 6 on the page (6 claims matched).
- The claim page shows member `SYN-P03`, type `CDMP`, source `OPENEMR`, status `ADVISORY` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 110 and known total 110. The panel of step 12 showed status `ADVISORY`, settlement total 110 and Bill 110; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `ADVISORY`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `ADJUST` and routed it `STRAIGHT_THROUGH`: "Clean claim within the straight-through limit: no assessor needed". The stamp is `AUD-20261226-000082`. OmniSyn instructed settlement itself: template `SI-03`, instructed amount 0.
- The claim page ends in the state `SETTLEMENT_INSTRUCTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), SETTLEMENT_INSTRUCTED (omnisyn, SYSTEM). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `ADVISORY` before and `ADVISORY` after; the accident status was `none` before and `none` after.
- Requests sent by this step: finalise 1, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/86-omnisyn-claim-s10-cdmp-input.png)

![output](screenshots/86-omnisyn-claim-s10-cdmp-output.png)
<!-- END step:claim-s10 -->

<!-- BEGIN step:S12 -->
<a id="step-13"></a>
### Step 13: S12: specialist outpatient with a polyclinic referral

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 13, OpenEMR side.** Result in OmniSyn: [step 87](#step-87) (Screen 4).

Patient `SYN-P05`. Chosen in the Demo scenario dropdown: "S12: specialist outpatient with a polyclinic referral". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: HCPCS `OS-SCAN-MRI`, an OmniSyn service line. Panel: Claim type `SOC_OUTPATIENT`, Care setting `OUTPATIENT`, Gross SGD `580`. "More OmniSyn fields": Referral source = `POLYCLINIC`, Service = `SCAN`. Press **Check with OmniSyn**.

Expected (class R): `CLEARED`.

The `OS-SCAN-MRI` line only shows the service on the fee sheet; the module sends no `tosp_codes` for an `OS-` line, and the gross comes from the panel.

Observed in the capture of 2026-12-25: `CLEARED`.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| HCPCS | `OS-SCAN-MRI` | Outpatient MRI - MediSave outpatient scan bucket | 580 |

The bill (the printout) shows the patient token `SYN-P05` in the box "Patient token"; the insurer finds the claim by it (step 87).

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 87.

![input](screenshots/13-s12-referral-input.png)

![output](screenshots/13-s12-referral-output.png)

**Printout after Save.** The same scenario was saved on a fresh visit, the visit was reopened (saved-sheet toolbar), Check was pressed again and then "Print patient cost estimate": the printout lists 1 saved fee sheet item(s), its total `S$580` equals the Bill of the panel (Yes), and no total-only confirm box appeared. The picture is the HTML of the module's print answer re-rendered in a browser page, because the real printout goes to the printer dialog.

![printout](screenshots/13-s12-referral-printout.png)
<!-- END step:S12 -->

<!-- BEGIN step:claim-s12 -->
<a id="step-87"></a>
### Step 87: S12: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), straight through, settlement instructed by OmniSyn

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 13, OmniSyn side.** Shows the result of [step 13](#step-13) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S12 (step 13). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the printout of step 13 (the bill); the token narrows the list to the claims of the patient, and the claim of S12 is picked among them by the estimate number printed on the bill (the claim reference of the row). The claim is CLEARED and, by the limit of its claim type and the open tasks, expected to go straight through: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use); OmniSyn proposes an outcome, routes the claim without an assessor and instructs settlement itself. No decision is given. **Output:** the page of the claim in the state SETTLEMENT_INSTRUCTED, framed on the "Lifecycle" card (events FINALISED, PROPOSED and SETTLEMENT_INSTRUCTED, the last one by the system) with the settlement instruction below it. The stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P05`, read from the printout of step 13 (the bill). The claim `CLM-38` (reference from the result panel) is row 1 of 5 on the page (5 claims matched).
- The claim page shows member `SYN-P05`, type `SOC_OUTPATIENT`, source `OPENEMR`, status `CLEARED` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 580 and known total 580. The panel of step 13 showed status `CLEARED`, settlement total 580 and Bill 580; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `CLEARED`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `PAY` and routed it `STRAIGHT_THROUGH`: "Clean claim within the straight-through limit: no assessor needed". The stamp is `AUD-20261226-000085`. OmniSyn instructed settlement itself: template `SI-02`, instructed amount 0.
- The claim page ends in the state `SETTLEMENT_INSTRUCTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), SETTLEMENT_INSTRUCTED (omnisyn, SYSTEM). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `CLEARED` before and `CLEARED` after; the accident status was `none` before and `none` after.
- Requests sent by this step: finalise 1, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/87-omnisyn-claim-s12-referral-input.png)

![output](screenshots/87-omnisyn-claim-s12-referral-output.png)
<!-- END step:claim-s12 -->

<!-- BEGIN step:S25 -->
<a id="step-14"></a>
### Step 14: S25: pre-existing exclusion

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 14, OpenEMR side.** Result in OmniSyn: [step 88](#step-88) (Screen 4).

Patient `SYN-P03`. Chosen in the Demo scenario dropdown: "S25: pre-existing exclusion". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: CPT4 `SA705B` (TOSP band 4A), a TOSP procedure. Panel: Claim type `DAY_SURGERY`, Care setting `DAY_SURGERY`, Gross SGD `5200`. "More OmniSyn fields": Pre-existing exclusion = `Yes`. Press **Check with OmniSyn**.

Expected (class R): `ADVISORY`, error codes ERR-08.

Observed in the capture of 2026-12-25: `ADVISORY`, error codes ERR-08.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| CPT4 | `SA705B` | [4A] BREAST, LUMP (REMOVAL) WITH PARENCHYMAL FLAP CLOSURE (UNILATERAL) | 5200 |

The bill (the printout) shows the patient token `SYN-P03` in the box "Patient token"; the insurer finds the claim by it (step 88).

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 88.

![input](screenshots/14-s25-exclusion-input.png)

![output](screenshots/14-s25-exclusion-output.png)

**Printout after Save.** The same scenario was saved on a fresh visit, the visit was reopened (saved-sheet toolbar), Check was pressed again and then "Print patient cost estimate": the printout lists 1 saved fee sheet item(s), its total `S$5200` equals the Bill of the panel (Yes), and no total-only confirm box appeared. The picture is the HTML of the module's print answer re-rendered in a browser page, because the real printout goes to the printer dialog.

![printout](screenshots/14-s25-exclusion-printout.png)
<!-- END step:S25 -->

<!-- BEGIN step:claim-s25 -->
<a id="step-88"></a>
### Step 88: S25: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), straight through, settlement instructed by OmniSyn

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 14, OmniSyn side.** Shows the result of [step 14](#step-14) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S25 (step 14). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the printout of step 14 (the bill); the token narrows the list to the claims of the patient, and the claim of S25 is picked among them by the estimate number printed on the bill (the claim reference of the row). The claim is ADVISORY and, by the limit of its claim type and the open tasks, expected to go straight through: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use); OmniSyn proposes an outcome, routes the claim without an assessor and instructs settlement itself. No decision is given. **Output:** the page of the claim in the state SETTLEMENT_INSTRUCTED, framed on the "Lifecycle" card (events FINALISED, PROPOSED and SETTLEMENT_INSTRUCTED, the last one by the system) with the settlement instruction below it. The stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P03`, read from the printout of step 14 (the bill). The claim `CLM-39` (reference from the result panel) is row 1 of 6 on the page (6 claims matched).
- The claim page shows member `SYN-P03`, type `DAY_SURGERY`, source `OPENEMR`, status `ADVISORY` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 5200 and known total 5200. The panel of step 14 showed status `ADVISORY`, settlement total 5200 and Bill 5200; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `ADVISORY`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `ADJUST` and routed it `STRAIGHT_THROUGH`: "Clean claim within the straight-through limit: no assessor needed". The stamp is `AUD-20261226-000088`. OmniSyn instructed settlement itself: template `SI-01`, instructed amount 0.
- The claim page ends in the state `SETTLEMENT_INSTRUCTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), SETTLEMENT_INSTRUCTED (omnisyn, SYSTEM). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `ADVISORY` before and `ADVISORY` after; the accident status was `none` before and `none` after.
- Requests sent by this step: finalise 1, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/88-omnisyn-claim-s25-exclusion-input.png)

![output](screenshots/88-omnisyn-claim-s25-exclusion-output.png)
<!-- END step:claim-s25 -->

<!-- BEGIN step:S31 -->
<a id="step-15"></a>
### Step 15: S31: oncology with three line items

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 15, OpenEMR side.** Result in OmniSyn: [step 89](#step-89) (Screen 4).

Patient `SYN-P14`. Chosen in the Demo scenario dropdown: "S31: oncology with three line items". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet lines: HCPCS `OS-ONC-PEMB`, an OmniSyn service line; HCPCS `OS-ONC-PALB`, an OmniSyn service line; HCPCS `OS-ONC-SVC`, an OmniSyn service line. Panel: Claim type `ONCOLOGY`, Care setting `OUTPATIENT`, Gross SGD `3500`. "Oncology line items", one row each: CDL_DRUG 2000, CDL_DRUG 800, SERVICE 700. Press **Check with OmniSyn**.

Expected (class R): `ADVISORY`, error codes ERR-23.

The three fee-sheet lines show the oncology services; the amounts the module sends are the three rows of the panel's "Oncology line items".

The advisory text of this step is incomplete on purpose of the module: the drug name and cancer type are never sent (see the R-row limits in `CLERK_PARITY.md`), so OmniSyn cannot name the drug.

Observed in the capture of 2026-12-25: `ADVISORY`, error codes ERR-23.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| HCPCS | `OS-ONC-PEMB` | Pembrolizumab - Cancer Drug List drug line | 2000 |
| HCPCS | `OS-ONC-PALB` | Palbociclib - Cancer Drug List drug line | 800 |
| HCPCS | `OS-ONC-SVC` | Cancer services (drug administration, consult, monitoring) | 700 |

The bill (the printout) shows the patient token `SYN-P14` in the box "Patient token"; the insurer finds the claim by it (step 89).

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 89.

![input](screenshots/15-s31-oncology-lines-input.png)

![output](screenshots/15-s31-oncology-lines-output.png)

**Printout after Save.** The same scenario was saved on a fresh visit, the visit was reopened (saved-sheet toolbar), Check was pressed again and then "Print patient cost estimate": the printout lists 3 saved fee sheet item(s), its total `S$3500` equals the Bill of the panel (Yes), and no total-only confirm box appeared. The picture is the HTML of the module's print answer re-rendered in a browser page, because the real printout goes to the printer dialog.

![printout](screenshots/15-s31-oncology-lines-printout.png)
<!-- END step:S31 -->

<!-- BEGIN step:claim-s31 -->
<a id="step-89"></a>
### Step 89: S31: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), straight through, settlement instructed by OmniSyn

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 15, OmniSyn side.** Shows the result of [step 15](#step-15) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S31 (step 15). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the printout of step 15 (the bill); the token narrows the list to the claims of the patient, and the claim of S31 is picked among them by the estimate number printed on the bill (the claim reference of the row). The claim is ADVISORY and, by the limit of its claim type and the open tasks, expected to go straight through: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use); OmniSyn proposes an outcome, routes the claim without an assessor and instructs settlement itself. No decision is given. **Output:** the page of the claim in the state SETTLEMENT_INSTRUCTED, framed on the "Lifecycle" card (events FINALISED, PROPOSED and SETTLEMENT_INSTRUCTED, the last one by the system) with the settlement instruction below it. The stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P14`, read from the printout of step 15 (the bill). The claim `CLM-40` (reference from the result panel) is row 2 of 3 on the page (3 claims matched).
- The claim page shows member `SYN-P14`, type `ONCOLOGY`, source `OPENEMR`, status `ADVISORY` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 3500 and known total 3500. The panel of step 15 showed status `ADVISORY`, settlement total 3500 and Bill 3500; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `ADVISORY`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `ADJUST` and routed it `STRAIGHT_THROUGH`: "Clean claim within the straight-through limit: no assessor needed". The stamp is `AUD-20261226-000091`. OmniSyn instructed settlement itself: template `SI-09`, instructed amount 3425.
- The claim page ends in the state `SETTLEMENT_INSTRUCTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), SETTLEMENT_INSTRUCTED (omnisyn, SYSTEM). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `ADVISORY` before and `ADVISORY` after; the accident status was `none` before and `none` after.
- Requests sent by this step: finalise 1, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/89-omnisyn-claim-s31-oncology-lines-input.png)

![output](screenshots/89-omnisyn-claim-s31-oncology-lines-output.png)
<!-- END step:claim-s31 -->

<!-- BEGIN step:S44 -->
<a id="step-16"></a>
### Step 16: S44: personal accident with an accident reference

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 16, OpenEMR side.** Result in OmniSyn: [step 90](#step-90) (Screen 4).

Patient `SYN-P01`. Visit date (Date of Service on the New Encounter form): `2026-11-27`. Chosen in the Demo scenario dropdown: "S44: personal accident with an accident reference (visit must be dated 2026-11-27)". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: HCPCS `OS-ACC-CONS`, an OmniSyn service line. Panel: Claim type `PERSONAL_ACCIDENT`, Care setting `OUTPATIENT`, Gross SGD `1350`. "More OmniSyn fields": Accident flag = `NON_WORKPLACE`, Days since accident = `1`, Accident reference = `PA-ACC-P01-S44`, Service type = `CONSULT`. Press **Check with OmniSyn**.

Expected (class R): `CLEARED`.

The visit is dated 2026-11-27: set the Date of Service field on the New Encounter form to that date before you press Save (the capture does this). Why: the module sends the date of the encounter as `service_date`, OmniSyn's rule as-of date is 2026-11-27 (`RULE_YEAR_AS_OF`, whose default is set in the OmniSyn compose file), and OmniSyn keeps the scenario's usage draw under that date, keyed by patient, accident reference, service date and gross amount (reference data of the accident, which is there with no demo transaction history too). On a visit dated another day the same draw counts as earlier usage: S44 would answer ADVISORY with ERR-37 (values verified on 2026-12-15 through the debug simulator). This is not a fault of the module or of OmniSyn; the date decides which draws are "earlier".

Dates: here the visit date and OmniSyn's rule as-of date (claim date 2026-11-27, `RULE_AS_OF=2026-11-27` in the observed text) are the same day because the visit is dated 2026-11-27; per the 2026-12-15 simulator probe, this is the reason S44 shows no difference (an inference consistent with the probe values, not shown by this capture).

Observed in the capture of 2026-12-25: `CLEARED`; visit dated 2026-11-27.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| HCPCS | `OS-ACC-CONS` | Accident consultation (A&E / GP / specialist) | 1350 |

This step has no printout, so the insurer view (step 90) uses the patient token `SYN-P01` of the result panel.

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 90.

![input](screenshots/16-s44-accident-reference-input.png)

![output](screenshots/16-s44-accident-reference-output.png)

**Printout after Save.** Not captured for this step: the step uses a dated visit (a second save and reopen would need a second visit on that date).
<!-- END step:S44 -->

<!-- BEGIN step:claim-s44 -->
<a id="step-90"></a>
### Step 90: S44: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), straight through, settlement instructed by OmniSyn

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 16, OmniSyn side.** Shows the result of [step 16](#step-16) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S44 (step 16). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the result panel of step 16 (that step has no printout, see below); the token narrows the list to the claims of the patient, and the claim of S44 is picked among them by the claim reference of the result panel (that step has no printout). The claim is CLEARED and, by the limit of its claim type and the open tasks, expected to go straight through: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use); OmniSyn proposes an outcome, routes the claim without an assessor and instructs settlement itself. No decision is given. **Output:** the page of the claim in the state SETTLEMENT_INSTRUCTED, framed on the "Lifecycle" card (events FINALISED, PROPOSED and SETTLEMENT_INSTRUCTED, the last one by the system) with the settlement instruction below it. The stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P01`, read from the result panel of step 16 (that step has no printout, see below): the step uses a dated visit (a second save and reopen would need a second visit on that date). The claim `CLM-1` (reference from the result panel) is row 15 of 15 on the page (15 claims matched).
- The claim page shows member `SYN-P01`, type `PERSONAL_ACCIDENT`, source `OPENEMR`, status `CLEARED` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 1350 and known total 1350. The panel of step 16 showed status `CLEARED`, settlement total 1350 and Bill 1350; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `CLEARED`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `PAY` and routed it `STRAIGHT_THROUGH`: "Clean claim within the straight-through limit: no assessor needed". The stamp is `AUD-20261226-000094`. OmniSyn instructed settlement itself: template `SI-06`, instructed amount 1350.
- The claim page ends in the state `SETTLEMENT_INSTRUCTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), SETTLEMENT_INSTRUCTED (omnisyn, SYSTEM). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `CLEARED` before and `CLEARED` after; the accident status was `none` before and `none` after.
- Requests sent by this step: finalise 1, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/90-omnisyn-claim-s44-accident-reference-input.png)

![output](screenshots/90-omnisyn-claim-s44-accident-reference-output.png)
<!-- END step:claim-s44 -->

## D. Edge statuses

This group has no open divergence. S33 (a bare diagnosis code) matches the fixture: it was first observed to match on OmniSyn main at 27c1043a20 (typed in by hand, not recorded by the script), and observed again later (see the group L provenance line for the commit of the latest capture); before OmniSyn PR #27 the live API answered `ADVISORY` ERR-21 for it (history, see "Divergence notes"). The other two steps of this group are edge statuses that the module handles as designed: ERR-25 (REFERRED, Save not blocked) and UNPRICED (a site-local code with no published cap). Group D needs the admin login, because step 19 first creates the site-local code.

<!-- BEGIN step:S33 -->
<a id="step-17"></a>
### Step 17: S33: pre and post admission (bare diagnosis code)

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 17, OpenEMR side.** Result in OmniSyn: [step 91](#step-91) (Screen 4).

Patient `SYN-P15`. Chosen in the Demo scenario dropdown: "S33: pre and post admission (bare diagnosis code)". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet lines: ICD10 `K80.20`, a diagnosis; HCPCS `OS-POSTOP`, an OmniSyn service line. Panel: Claim type `PRE_POST`, Care setting `OUTPATIENT`, Gross SGD `640`. "More OmniSyn fields": Admission reference = `OMN-EP-ADM-2026-001`. Press **Check with OmniSyn**.

Expected (class P): `CLEARED`.

The fixture payload says `K80.2 gallstones`; the seeded ICD10 list has only `K80.20`, so the fee sheet uses `K80.20` and the module sends the bare code. The payload differs from the fixture by design, and the check now answers as the fixture expects: `CLEARED`.

History, see "Divergence notes": before OmniSyn PR #27 (2026-12-15) the engine compared the diagnosis by exact string and answered `ADVISORY` with ERR-21 for a bare code. That answer is history: S33 was first observed CLEARED on OmniSyn main at 27c1043a20 (the commit that carried PR #27) and was observed again on the capture whose commit is named in the group L provenance line (a descendant of 27c1043a20; typed in by hand, not recorded by the script). It matches the fixture. The module (code-only diagnosis) was not changed. Upstream issue: OmnisynSG/omnisyn-poc#26 (https://github.com/OmnisynSG/omnisyn-poc/issues/26), fixed by PR #27 (https://github.com/OmnisynSG/omnisyn-poc/pull/27).

The panel prints the message, not an error code; here it shows no advisory, so the status word `CLEARED` is the evidence.

Observed in the capture of 2026-12-25: `CLEARED`.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| ICD10 | `K80.20` | Calculus of gallbladder without cholecystitis without obstruction | not shown |
| HCPCS | `OS-POSTOP` | Post-hospitalisation follow-up consultation with imaging | 640 |

The bill (the printout) shows the patient token `SYN-P15` in the box "Patient token"; the insurer finds the claim by it (step 91).

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 91.

![input](screenshots/17-s33-diagnosis-code-match-input.png)

![output](screenshots/17-s33-diagnosis-code-match-output.png)

**Printout after Save.** The same scenario was saved on a fresh visit, the visit was reopened (saved-sheet toolbar), Check was pressed again and then "Print patient cost estimate": the printout lists 1 saved fee sheet item(s), its total `S$640` equals the Bill of the panel (Yes), and no total-only confirm box appeared. The picture is the HTML of the module's print answer re-rendered in a browser page, because the real printout goes to the printer dialog.

![printout](screenshots/17-s33-diagnosis-code-match-printout.png)
<!-- END step:S33 -->

<!-- BEGIN step:claim-s33 -->
<a id="step-91"></a>
### Step 91: S33: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), straight through, settlement instructed by OmniSyn

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 17, OmniSyn side.** Shows the result of [step 17](#step-17) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S33 (step 17). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the printout of step 17 (the bill); the token narrows the list to the claims of the patient, and the claim of S33 is picked among them by the estimate number printed on the bill (the claim reference of the row). The claim is CLEARED and, by the limit of its claim type and the open tasks, expected to go straight through: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use); OmniSyn proposes an outcome, routes the claim without an assessor and instructs settlement itself. No decision is given. **Output:** the page of the claim in the state SETTLEMENT_INSTRUCTED, framed on the "Lifecycle" card (events FINALISED, PROPOSED and SETTLEMENT_INSTRUCTED, the last one by the system) with the settlement instruction below it. The stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P15`, read from the printout of step 17 (the bill). The claim `CLM-41` (reference from the result panel) is row 1 of 1 on the page (1 claims matched).
- The claim page shows member `SYN-P15`, type `PRE_POST`, source `OPENEMR`, status `CLEARED` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 640 and known total 640. The panel of step 17 showed status `CLEARED`, settlement total 640 and Bill 640; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `CLEARED`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `PAY` and routed it `STRAIGHT_THROUGH`: "Clean claim within the straight-through limit: no assessor needed". The stamp is `AUD-20261226-000097`. OmniSyn instructed settlement itself: template `SI-11`, instructed amount 608.
- The claim page ends in the state `SETTLEMENT_INSTRUCTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), SETTLEMENT_INSTRUCTED (omnisyn, SYSTEM). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `CLEARED` before and `CLEARED` after; the accident status was `none` before and `none` after.
- Requests sent by this step: finalise 1, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/91-omnisyn-claim-s33-diagnosis-code-match-input.png)

![output](screenshots/91-omnisyn-claim-s33-diagnosis-code-match-output.png)
<!-- END step:claim-s33 -->

<!-- BEGIN step:ERR-25 -->
<a id="step-18"></a>
### Step 18: ERR-25: other payer paid in full

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 18, OpenEMR side.** Result in OmniSyn: [step 92](#step-92) (Screen 4).

Patient `SYN-P14`. Chosen in the Demo scenario dropdown: "ERR-25: other payer paid in full". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: HCPCS `OS-SPEC-CI`, an OmniSyn service line. Panel: Claim type `COB`, Care setting `OUTPATIENT`, Gross SGD `5200`. "More OmniSyn fields": Service class = `SPECIALIST`, Other payer paid SGD = `5200`. Press **Save** (the check runs first).

Expected (class P): `REFERRED`, error codes ERR-25. Save is not blocked.

In the capture of 2026-12-25 the panel printed the code ("OmniSyn codes: ERR-25") together with the message, so the status word, the code and the message text are all observed.

Press **Save**: the check runs first. The REFERRED badge appears and Save is not blocked. The output screenshot shows the badge after pressing Save, because the capture script holds the page in place (it cancels the form submit and records that the Save was submitted).

The OmniSyn engine returns `REFERRED` with ERR-25 on purpose when the other payer paid at least the gross amount (OmniSyn `packages/engine/src/cob.ts`, `status: "REFERRED"`); this is its designed behaviour. The fixture grade `BLOCKED` is out of date and the module follows the engine. The module blocks a Save only for `BLOCKED` (the module README, "Blocks the Save only when the returned `status` is exactly `BLOCKED`"; `ResultPresenter.php`), so the Save is not blocked here by design, although the error text says "Do not submit".

The engine returns ERR-25; the panel prints the code (OmniSyn codes: ERR-25) and its message ("Another payer has already settled this bill in full ..."). The capture fails if that message is not in the panel text. The status word REFERRED is the evidence here.

Dates: the "Open Encounter" date in the screenshots is the visit date (today, the day of the capture). The claim date on the panel, 2026-11-27, is not the visit date: the observed panel text shows `RULE_AS_OF=2026-11-27` and claim date 2026-11-27, which is OmniSyn's rule as-of date (a fixed demo date). The module sends only the encounter date as `service_date` (`docs/MAPPING.md`); the panel's claim date followed OmniSyn's as-of date in every observed record, so for undated steps the two dates differ and do not signal a fault.

Observed in the capture of 2026-12-25: `REFERRED`, error codes ERR-25; the Save button was pressed and the submit was not blocked.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| HCPCS | `OS-SPEC-CI` | Specialist consultation with imaging | 5200 |

The bill (the printout) shows the patient token `SYN-P14` in the box "Patient token"; the insurer finds the claim by it (step 92).

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 92.

![input](screenshots/18-err25-cob-referred-input.png)

![output](screenshots/18-err25-cob-referred-output.png)

**Printout after Save.** The same scenario was saved on a fresh visit, the visit was reopened (saved-sheet toolbar), Check was pressed again and then "Print patient cost estimate": the saved fee sheet lines (together `5200.00`) do not add up to the Bill of the panel (`0.00`), so the module asked first (the confirm box was accepted) and printed the total only, without items; the printout total `S$0` equals the Bill of the panel (Yes). The picture is the HTML of the module's print answer re-rendered in a browser page, because the real printout goes to the printer dialog. This printout is a weak illustration: the answer carries no bill (the panel Bill is 0.00), so the module withheld the saved items and the picture shows `S$0`; the saved fee lines are listed in the table above.

![printout](screenshots/18-err25-cob-referred-printout.png)
<!-- END step:ERR-25 -->

<!-- BEGIN step:claim-err-25 -->
<a id="step-92"></a>
### Step 92: ERR-25: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), referred, Decline and a second approval

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 18, OmniSyn side.** Shows the result of [step 18](#step-18) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of ERR-25 (step 18). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the printout of step 18 (the bill); the token narrows the list to the claims of the patient, and the claim of ERR-25 is picked among them by the estimate number printed on the bill (the claim reference of the row). The claim is REFERRED: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use) and OmniSyn refers it to an assessor. The assessor gives the first decision **Decline**, with the reason "Walkthrough: another payer has paid in full (ERR-25), declined (synthetic data)". A decision of this kind needs a second approval by a different person, so the claim waits in AWAITING_SECOND_APPROVAL until a senior assessor opens the Second approval card (it names the first decider) and presses Confirm, with the reason "Walkthrough: the senior assessor confirms the decline of ERR-25, the reason given by the first assessor stands (synthetic data)". **Output:** the page of the claim, in the session of the second approver, in the state REJECTED. The picture is framed on the "Lifecycle" card: the state chip and the recorded events with the user, the role, the time and the audit reference; the stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P14`, read from the printout of step 18 (the bill). The claim `CLM-42` (reference from the result panel) is row 1 of 3 on the page (3 claims matched).
- The claim page shows member `SYN-P14`, type `COB`, source `OPENEMR`, status `REFERRED` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 0 and known total 0. The panel of step 18 showed status `REFERRED`, settlement total 0 and Bill 0; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `REFERRED`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `REJECT` and routed it `REFERRED`: "Referred to an assessor: the check referred the claim to a person; OmniSyn proposes to reject the claim". The stamp is `AUD-20261226-000100`.
- First decision by `superuser.sg`: **Decline** (`DECLINED`) with the reason "Walkthrough: another payer has paid in full (ERR-25), declined (synthetic data)". OmniSyn recorded it as `AUD-20261226-000102` and the claim page shows: "DECLINED by superuser.sg at 2026-12-25T16:02:53.568Z: Walkthrough: another payer has paid in full (ERR-25), declined (synthetic data) (AUD-20261226-000102)" The claim was then `AWAITING_SECOND_APPROVAL`; OmniSyn says a second approval is needed: yes.
- Second approval by `senior.lee` (the first decider was `superuser.sg`): `CONFIRMED` with the reason "Walkthrough: the senior assessor confirms the decline of ERR-25, the reason given by the first assessor stands (synthetic data)", recorded as `AUD-20261226-000103`; the claim is then `REJECTED`.
- The claim page ends in the state `REJECTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), FIRST_DECISION (superuser.sg, SUPER_USER), SECOND_APPROVAL (senior.lee, SENIOR_ASSESSOR). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `REFERRED` before and `REFERRED` after; the accident status was `none` before and `none` after.
- Requests sent by this step: finalise 1, first decision 1, second approval 1; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/92-omnisyn-claim-err25-cob-referred-input.png)

![output](screenshots/92-omnisyn-claim-err25-cob-referred-output.png)
<!-- END step:claim-err-25 -->

<!-- BEGIN step:UNPRICED -->
<a id="step-19"></a>
### Step 19: UNPRICED: a site-local code with no published cap

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 19, OpenEMR side.** Result in OmniSyn: [step 93](#step-93) (Screen 4).

**Preparation as admin (not screenshotted, not a numbered step).** The band `7C` and every other MOH TOSP band is priced in OmniSyn, so a TOSP code can never give UNPRICED. UNPRICED with ERR-05 appears only for a code that the module sends and that has no published cap. This step therefore uses a site-local code that is deliberately not an MOH code. The capture creates it first, logged in as `admin`, unless it exists. **What happened in the committed run:** `capture/observed.json` records the code as `created`: the capture created `SITE-LOCAL-1` itself as admin in this run (fee 4800). The creation is not screenshotted. A re-run on the same stack finds the code existing and records `existing`. To see the code: Administration > Practice > Codes, filter on type CPT4, code `SITE-LOCAL-1`, fee 4800 in the standard price level. The creation steps are: Administration > Practice > Codes, Type `CPT4`, Code `SITE-LOCAL-1`, Description `Site-local procedure (not in the MOH TOSP list)`, Active checked, the Standard price level fee set to the gross of this step, then "Add as New". The short text stays empty. Because the code has no `TOSP <band>` short text, the module sends the code itself unchanged in `tosp_codes` (see `docs/MAPPING.md`).

Patient `SYN-P01`. Chosen in the Demo scenario dropdown: "UNPRICED: a site-local code with no published cap". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: CPT4 `SITE-LOCAL-1`, a site-local code that is not an MOH TOSP code (no band). Panel: Claim type `DAY_SURGERY`, Care setting `DAY_SURGERY`, Gross SGD `4800`. Press **Check with OmniSyn**.

Expected (class P): `UNPRICED`, error codes ERR-05.

In the capture of 2026-12-25 the panel printed the code ("OmniSyn codes: ERR-05") together with the message, so the status word, the code and the message text are all observed.

The `SITE-LOCAL-1` line shows the description and fee that the admin typed, not a catalogue entry. Save is not blocked for UNPRICED (the module README: only `BLOCKED` blocks); this step presses Check only.

The panel banner reads "NOT PRICED" and its message "no published TOSP cap for SITE-LOCAL-1 ... Missing codes: SITE-LOCAL-1". The panel does not print the code ERR-05; the engine returns it, and the status word plus the message are the evidence.

Dates: the "Open Encounter" date in the screenshots is the visit date (today, the day of the capture). The claim date on the panel, 2026-11-27, is not the visit date: the observed panel text shows `RULE_AS_OF=2026-11-27` and claim date 2026-11-27, which is OmniSyn's rule as-of date (a fixed demo date), not the visit date. The two dates differ for every undated step.

Observed in the capture of 2026-12-25: `UNPRICED`, error codes ERR-05.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| CPT4 | `SITE-LOCAL-1` | Site-local procedure (not in the MOH TOSP list) | 4800 |

This step has no printout, so the insurer view (step 93) uses the patient token `SYN-P01` of the result panel.

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 93.

![input](screenshots/19-unpriced-site-local-input.png)

![output](screenshots/19-unpriced-site-local-output.png)

**Printout after Save.** Not captured for this step: the panel of the UNPRICED answer offers no Print button.
<!-- END step:UNPRICED -->

<!-- BEGIN step:claim-unpriced -->
<a id="step-93"></a>
### Step 93: UNPRICED: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), not finalisable, stays CHECKED

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 19, OmniSyn side.** Shows the result of [step 19](#step-19) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of UNPRICED (step 19). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the result panel of step 19 (that step has no printout, see below); the token narrows the list to the claims of the patient, and the claim of UNPRICED is picked among them by the claim reference of the result panel (that step has no printout). UNPRICED is UNPRICED: OmniSyn refuses to finalise a check with that status until the input is fixed and checked again, so the claim stays CHECKED, the page offers no decision form (a note gives OmniSyn's reason) and nothing is posted for it. **Output:** the page of the claim, framed on the "Lifecycle" card, which says that nothing has happened to the claim since the check.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P01`, read from the result panel of step 19 (that step has no printout, see below): the panel of the UNPRICED answer offers no Print button. The claim `CLM-43` (reference from the result panel) is row 3 of 15 on the page (15 claims matched).
- The claim page shows member `SYN-P01`, type `DAY_SURGERY`, source `OPENEMR`, status `UNPRICED` (the API status; the OmniSyn screen shows its own display label for a status), claimable total not assessed and known total 4800. The panel of step 19 showed status `UNPRICED`, settlement total not assessed and Bill not assessed; (with no Bill, the known total is the sum of the known amounts of the panel's payer rows, 4800) the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `UNPRICED`.
- No decision was recorded on the claim before this step: yes.
- Finalise: not offered. Before this step the claim was `CHECKED` and OmniSyn disabled FINALISE with the reason "a UNPRICED check with no assessed total cannot be finalised: fix the input and check again". Nothing was finalised or decided; the claim page shows the state `CHECKED` and the note "the claim is CHECKED, not AWAITING_ASSESSOR".
- The claim page ends in the state `CHECKED`; recorded events: none. The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `UNPRICED` before and `UNPRICED` after; the accident status was `none` before and `none` after.
- Requests sent by this step: finalise 0, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/93-omnisyn-claim-unpriced-site-local-input.png)

![output](screenshots/93-omnisyn-claim-unpriced-site-local-output.png)
<!-- END step:claim-unpriced -->

## E. Gap by design

A scenario the fee sheet cannot reproduce by design.

<!-- BEGIN step:S41 -->
<a id="step-20"></a>
### Step 20: S41 and ERR-28: no identity field exists

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 20, OpenEMR only.** The fee sheet has no identity field for this scenario, so no claim exists in OmniSyn to show.

Gap by design. S41 and ERR-28 send a patient name and an NRIC to OmniSyn and expect the engine to refuse them. The module cannot send them: `BodyAllowList` and the PHI guard make identity in a payload impossible from OpenEMR, and no panel input exists for them. The input screenshot shows the fee sheet of `SYN-P06` with the toolbar; the output screenshot shows the panel with the claim type `SOC_OUTPATIENT`, which opens the most groups (general, specialist outpatient, accident): there is no name or NRIC field. Nothing is sent, so no status exists. The recorded result of the raw payload, outside the module, is HTTP 422 with ERR-28 and PHI_REFUSED (see `CLERK_PARITY.md`, "Live evidence"). Not run from the fee sheet.

Observed in the capture of 2026-12-25: identity inputs found in the panel: 0 (of 25 panel inputs).

![input](screenshots/20-s41-no-identity-fields-input.png)

![output](screenshots/20-s41-no-identity-fields-output.png)
<!-- END step:S41 -->

## G. Class P extras

The 14 partial (class P) rows of `CLERK_PARITY.md` need, besides the fee-sheet check, an answer that only OmniSyn can take. The module steps run on the fee sheet of `SYN-P06` (or `SYN-P01`); the back-office steps run in the OmniSyn web app (Screens 6, 2 and 7). A held claim creates a task in the human work queue; the task is found by its accident reference, and its type is recorded, not assumed. If a task is not found, the step says "no task found" and nothing is invented. The e-LOG request, approval and final bill of S22 and S26 are **Not performed (module has no such call)**, and so is a same-key replay (see step 38).

<!-- BEGIN step:S34 -->
<a id="step-21"></a>
### Step 21: S34 and ERR-27: work injury, accident not confirmed

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 21, OpenEMR side.** Result in OmniSyn: [step 22](#step-22) (Screen 6) and [step 94](#step-94) (Screen 4).

Patient `SYN-P06`. Chosen in the Demo scenario dropdown: "S34 and ERR-27: work injury, accident not confirmed". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: HCPCS `OS-WI-CONS`, an OmniSyn service line. Panel: Claim type `WORK_INJURY`, Care setting `OUTPATIENT`, Gross SGD `450`. "More OmniSyn fields": Accident reference = `WICA-P06-WRIST`, Accident status = `UNCONFIRMED`. Press **Check with OmniSyn**.

Expected (class P): `BLOCKED`, error codes ERR-27.

The BLOCKED answer holds the claim and should create a pending task in OmniSyn (step 22 answers it).

Observed in the capture of 2026-12-25: `BLOCKED`, error codes ERR-27.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| HCPCS | `OS-WI-CONS` | Work-injury consultation (incl. dressing) | 450 |

This step has no printout, so the insurer view (step 94) uses the patient token `SYN-P06` of the result panel.

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 94.

![input](screenshots/21-s34-work-injury-unconfirmed-input.png)

![output](screenshots/21-s34-work-injury-unconfirmed-output.png)

**Printout after Save.** Not captured for this step: the panel of the BLOCKED answer offers no Print button.
<!-- END step:S34 -->

<!-- BEGIN step:S34-answer -->
<a id="step-22"></a>
### Step 22: S34: answer the confirm-accident task (OmniSyn Screen 6)

**System:** OmniSyn back-office, Screen 6 (Human-in-the-Loop Work Queue).

**Pair 21, OmniSyn side.** Shows the result of [step 21](#step-21) (OpenEMR).

In the OmniSyn web app (back-office), open Screen 6, the human work queue. The task to answer is the one that the Check of S34 (step 21) created: the capture opens the page of that claim on Screen 4, reads the task reference from it, selects that task in the queue (the capture asserts that it is the only pending task of that accident: no other task of the accident is pending), writes a reason and presses "Yes - work accident". The module has no call for this answer; a person gives it in OmniSyn. Why this answer: step 23 (S35) is a confirmed work injury and resends the accident as CONFIRMED, so S34's accident is a work accident. The accident becomes CONFIRMED (the capture reads it back from the claim page). The input screenshot shows the task with the reason typed; the output screenshot shows the queue afterwards.

Observed in the capture of 2026-12-25:

- S34, accident `WICA-P06-WRIST`: the task of the Check of S34, `HITL-20261225-0001` (type `CONFIRM_ACCIDENT`), found through its claim `CLM-44` (detail.hitl_task_ref of the claim); answered "Yes - work accident" with the reason "Walkthrough: the accident is a work accident (synthetic data)"; recorded `APPROVED`. The claim page shows the task as `APPROVED`; the accident was `UNCONFIRMED` and is now `CONFIRMED`; no other task of the accident was pending.
- Decision requests sent by this step: 1; other writes: 0.

![input](screenshots/22-s34-confirm-accident-answer-input.png)

![output](screenshots/22-s34-confirm-accident-answer-output.png)
<!-- END step:S34-answer -->

<!-- BEGIN step:claim-s34 -->
<a id="step-94"></a>
### Step 94: S34: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), not finalisable, stays CHECKED

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 21, OmniSyn side.** Shows the result of [step 21](#step-21) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S34 (step 21). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the result panel of step 21 (that step has no printout, see below); the token narrows the list to the claims of the patient, and the claim of S34 is picked among them by the claim reference of the result panel (that step has no printout). S34 is BLOCKED: OmniSyn refuses to finalise a check with that status until the input is fixed and checked again, so the claim stays CHECKED, the page offers no decision form (a note gives OmniSyn's reason) and nothing is posted for it. **Output:** the page of the claim, framed on the "Lifecycle" card, which says that nothing has happened to the claim since the check.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P06`, read from the result panel of step 21 (that step has no printout, see below): the panel of the BLOCKED answer offers no Print button. The claim `CLM-44` (reference from the result panel) is row 6 of 8 on the page (8 claims matched).
- The claim page shows member `SYN-P06`, type `WORK_INJURY`, source `OPENEMR`, status `BLOCKED` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 0 and known total 0. The panel of step 21 showed status `BLOCKED`, settlement total 0 and Bill 0; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `BLOCKED`.
- No decision was recorded on the claim before this step: yes.
- Finalise: not offered. Before this step the claim was `CHECKED` and OmniSyn disabled FINALISE with the reason "a BLOCKED check cannot be finalised: fix the input and check again". Nothing was finalised or decided; the claim page shows the state `CHECKED` and the note "the claim is CHECKED, not AWAITING_ASSESSOR".
- The claim page ends in the state `CHECKED`; recorded events: none. The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `BLOCKED` before and `BLOCKED` after; the accident status was `CONFIRMED` before and `CONFIRMED` after.
- Requests sent by this step: finalise 0, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/94-omnisyn-claim-s34-work-injury-unconfirmed-input.png)

![output](screenshots/94-omnisyn-claim-s34-work-injury-unconfirmed-output.png)
<!-- END step:claim-s34 -->

<!-- BEGIN step:S35 -->
<a id="step-23"></a>
### Step 23: S35: work injury confirmed, clean claim

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 23, OpenEMR side.** Result in OmniSyn: [step 95](#step-95) (Screen 4).

Patient `SYN-P06`. Chosen in the Demo scenario dropdown: "S35: work injury confirmed, clean claim (after OmniSyn Screen 6 answer)". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: HCPCS `OS-WI-CONS`, an OmniSyn service line. Panel: Claim type `WORK_INJURY`, Care setting `OUTPATIENT`, Gross SGD `450`. "More OmniSyn fields": Accident reference = `WICA-P06-WRIST`, Accident status = `CONFIRMED`, MC days = `5`, Light duty days = `7`. Press **Check with OmniSyn**.

Expected (class P): `CLEARED` (corporate 450).

No ICD10 line: the fixture's diagnosis `S52.5` has no match in the seeded ICD10 list, and `S52.501A` does not fit the diagnosis pattern the module sends (a letter after the dot), so it would never be sent. The payload therefore has no `primary_diagnosis`.

The confirm-accident answer of step 22 turned this accident into CONFIRMED.

Observed in the capture of 2026-12-25: `CLEARED`; corporate 450, cash 0.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| HCPCS | `OS-WI-CONS` | Work-injury consultation (incl. dressing) | 450 |

The bill (the printout) shows the patient token `SYN-P06` in the box "Patient token"; the insurer finds the claim by it (step 95).

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 95.

![input](screenshots/23-s35-work-injury-confirmed-input.png)

![output](screenshots/23-s35-work-injury-confirmed-output.png)

**Printout after Save.** The same scenario was saved on a fresh visit, the visit was reopened (saved-sheet toolbar), Check was pressed again and then "Print patient cost estimate": the printout lists 1 saved fee sheet item(s), its total `S$450` equals the Bill of the panel (Yes), and no total-only confirm box appeared. The picture is the HTML of the module's print answer re-rendered in a browser page, because the real printout goes to the printer dialog.

![printout](screenshots/23-s35-work-injury-confirmed-printout.png)
<!-- END step:S35 -->

<!-- BEGIN step:claim-s35 -->
<a id="step-95"></a>
### Step 95: S35: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), straight through, settlement instructed by OmniSyn

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 23, OmniSyn side.** Shows the result of [step 23](#step-23) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S35 (step 23). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the printout of step 23 (the bill); the token narrows the list to the claims of the patient, and the claim of S35 is picked among them by the estimate number printed on the bill (the claim reference of the row). The claim is CLEARED and, by the limit of its claim type and the open tasks, expected to go straight through: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use); OmniSyn proposes an outcome, routes the claim without an assessor and instructs settlement itself. No decision is given. **Output:** the page of the claim in the state SETTLEMENT_INSTRUCTED, framed on the "Lifecycle" card (events FINALISED, PROPOSED and SETTLEMENT_INSTRUCTED, the last one by the system) with the settlement instruction below it. The stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P06`, read from the printout of step 23 (the bill). The claim `CLM-45` (reference from the result panel) is row 5 of 8 on the page (8 claims matched).
- The claim page shows member `SYN-P06`, type `WORK_INJURY`, source `OPENEMR`, status `CLEARED` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 450 and known total 450. The panel of step 23 showed status `CLEARED`, settlement total 450 and Bill 450; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `CLEARED`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `PAY` and routed it `STRAIGHT_THROUGH`: "Clean claim within the straight-through limit: no assessor needed". The stamp is `AUD-20261226-000104`. OmniSyn instructed settlement itself: template `SI-12`, instructed amount 450.
- The claim page ends in the state `SETTLEMENT_INSTRUCTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), SETTLEMENT_INSTRUCTED (omnisyn, SYSTEM). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `CLEARED` before and `CLEARED` after; the accident status was `CONFIRMED` before and `CONFIRMED` after.
- Requests sent by this step: finalise 1, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/95-omnisyn-claim-s35-work-injury-confirmed-input.png)

![output](screenshots/95-omnisyn-claim-s35-work-injury-confirmed-output.png)
<!-- END step:claim-s35 -->

<!-- BEGIN step:S36 -->
<a id="step-24"></a>
### Step 24: S36: work injury over the remaining cap

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 24, OpenEMR side.** Result in OmniSyn: [step 26](#step-26) (Screen 2) and [step 96](#step-96) (Screen 4).

Patient `SYN-P06`. Visit date (Date of Service on the New Encounter form): `2026-11-27`. Chosen in the Demo scenario dropdown: "S36: work injury over the remaining cap (visit must be dated 2026-11-27)". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: HCPCS `OS-WI-PROC`, an OmniSyn service line. Panel: Claim type `WORK_INJURY`, Care setting `OUTPATIENT`, Gross SGD `5000`. "More OmniSyn fields": Accident reference = `WICA-P06-CAP`, Accident status = `CONFIRMED`. Press **Check with OmniSyn**.

Expected (class P): `ADVISORY`, error codes ERR-29 (corporate 3500, cash 1500).

The `OS-WI-PROC` line only shows the description; the gross comes from the panel.

The visit is dated 2026-11-27: set the Date of Service field on the New Encounter form to that date before you press Save (the capture does this). Why: the module sends the date of the encounter as `service_date`, OmniSyn's rule as-of date is 2026-11-27 (`RULE_YEAR_AS_OF`, whose default is set in the OmniSyn compose file), and OmniSyn keeps the scenario's usage draw under that date, keyed by patient, accident reference, service date and gross amount (reference data of the accident, which is there with no demo transaction history too). On a visit dated another day the same draw counts as earlier usage: S36 would give corporate 0, insurance 3150 and cash 1850 (values verified on 2026-12-15 through the debug simulator). This is not a fault of the module or of OmniSyn; the date decides which draws are "earlier".

Dates: here the visit date and OmniSyn's rule as-of date (claim date 2026-11-27, `RULE_AS_OF=2026-11-27` in the observed text) are the same day because the visit is dated 2026-11-27; per the 2026-12-15 simulator probe, this is the reason S36 shows no difference (an inference consistent with the probe values, not shown by this capture).

Observed in the capture of 2026-12-25: `ADVISORY`, error codes ERR-29; corporate 3500, cash 1500; visit dated 2026-11-27.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| HCPCS | `OS-WI-PROC` | Work-injury follow-up procedure (fixation / implant removal), billed as a service | 5000 |

This step has no printout, so the insurer view (step 96) uses the patient token `SYN-P06` of the result panel.

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 96.

![input](screenshots/24-s36-cap-spill-input.png)

![output](screenshots/24-s36-cap-spill-output.png)

**Printout after Save.** Not captured for this step: the step uses a dated visit (a second save and reopen would need a second visit on that date).
<!-- END step:S36 -->

<!-- BEGIN step:S37 -->
<a id="step-25"></a>
### Step 25: S37: work injury after the statutory window

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 24, OpenEMR side.** Result in OmniSyn: [step 26](#step-26) (Screen 2) and [step 97](#step-97) (Screen 4).

Patient `SYN-P06`. Chosen in the Demo scenario dropdown: "S37: work injury after the statutory window". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: HCPCS `OS-WI-PROC`, an OmniSyn service line. Panel: Claim type `WORK_INJURY`, Care setting `OUTPATIENT`, Gross SGD `3200`. "More OmniSyn fields": Accident reference = `WICA-P06-WINDOW`, Accident status = `CONFIRMED`. Press **Check with OmniSyn**.

Expected (class P): `ADVISORY`, error codes ERR-30 (corporate 0).

Observed in the capture of 2026-12-25: `ADVISORY`, error codes ERR-30; corporate 0, cash 1670.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| HCPCS | `OS-WI-PROC` | Work-injury follow-up procedure (fixation / implant removal), billed as a service | 3200 |

The bill (the printout) shows the patient token `SYN-P06` in the box "Patient token"; the insurer finds the claim by it (step 97).

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 97.

![input](screenshots/25-s37-window-expired-input.png)

![output](screenshots/25-s37-window-expired-output.png)

**Printout after Save.** The same scenario was saved on a fresh visit, the visit was reopened (saved-sheet toolbar), Check was pressed again and then "Print patient cost estimate": the printout lists 1 saved fee sheet item(s), its total `S$3200` equals the Bill of the panel (Yes), and no total-only confirm box appeared. The picture is the HTML of the module's print answer re-rendered in a browser page, because the real printout goes to the printer dialog.

![printout](screenshots/25-s37-window-expired-printout.png)
<!-- END step:S37 -->

<!-- BEGIN step:S36-registry -->
<a id="step-26"></a>
### Step 26: S36 and S37: the accident records of SYN-P06 (OmniSyn Screen 2)

**System:** OmniSyn back-office, Screen 2 (External Registries).

**Pair 24, OmniSyn side.** Shows the result of [step 24](#step-24) and [step 25](#step-25) (OpenEMR).

In the OmniSyn web app (back-office), open Screen 2, External Registries, and choose `SYN-P06`. The card "Accident records" lists the accidents of the patient with status, cap, amount drawn and days elapsed. The output screenshot is scrolled to that card, but its crop does not show the records `WICA-P06-CAP` and `WICA-P06-WINDOW` (the accidents of steps 24 and 25); the records the page lists, with their counts, are in the text transcription below, which was read from the page, not in the picture. Read only: nothing is changed.

Observed in the capture of 2026-12-25:

- Accident `WICA-P06-WRIST`: status CONFIRMED, cap S$53,000.00, drawn S$450.00, days 0 of 365.
- Accident `WICA-P06-DISPUTED`: status DISPUTED, cap S$53,000.00, drawn S$0.00, days 9 of 365.
- Accident `WICA-P06-CHRONIC`: status CONFIRMED, cap S$53,000.00, drawn S$0.00, days 17 of 365.
- Accident `WICA-P06-LATE`: status CONFIRMED, cap S$53,000.00, drawn S$0.00, days 25 of 365.
- Accident `WICA-P06-CAP`: status CONFIRMED, cap S$53,000.00, drawn S$53,000.00, days 191 of 365.
- Accident `WICA-P06-WINDOW`: status CONFIRMED, cap S$53,000.00, drawn S$20,000.00, days 370 of 365.

![input](screenshots/26-accident-records-registry-input.png)

![output](screenshots/26-accident-records-registry-output.png)
<!-- END step:S36-registry -->

<!-- BEGIN step:claim-s36 -->
<a id="step-96"></a>
### Step 96: S36: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), straight through, settlement instructed by OmniSyn

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 24, OmniSyn side.** Shows the result of [step 24](#step-24) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S36 (step 24). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the result panel of step 24 (that step has no printout, see below); the token narrows the list to the claims of the patient, and the claim of S36 is picked among them by the claim reference of the result panel (that step has no printout). The claim is ADVISORY and, by the limit of its claim type and the open tasks, expected to go straight through: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use); OmniSyn proposes an outcome, routes the claim without an assessor and instructs settlement itself. No decision is given. **Output:** the page of the claim in the state SETTLEMENT_INSTRUCTED, framed on the "Lifecycle" card (events FINALISED, PROPOSED and SETTLEMENT_INSTRUCTED, the last one by the system) with the settlement instruction below it. The stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P06`, read from the result panel of step 24 (that step has no printout, see below): the step uses a dated visit (a second save and reopen would need a second visit on that date). The claim `CLM-2` (reference from the result panel) is row 8 of 8 on the page (8 claims matched).
- The claim page shows member `SYN-P06`, type `WORK_INJURY`, source `OPENEMR`, status `ADVISORY` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 5000 and known total 5000. The panel of step 24 showed status `ADVISORY`, settlement total 5000 and Bill 5000; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `ADVISORY`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `ADJUST` and routed it `STRAIGHT_THROUGH`: "Clean claim within the straight-through limit: no assessor needed". The stamp is `AUD-20261226-000107`. OmniSyn instructed settlement itself: template `SI-12`, instructed amount 3500.
- The claim page ends in the state `SETTLEMENT_INSTRUCTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), SETTLEMENT_INSTRUCTED (omnisyn, SYSTEM). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `ADVISORY` before and `ADVISORY` after; the accident status was `CONFIRMED` before and `CONFIRMED` after.
- Requests sent by this step: finalise 1, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/96-omnisyn-claim-s36-cap-spill-input.png)

![output](screenshots/96-omnisyn-claim-s36-cap-spill-output.png)
<!-- END step:claim-s36 -->

<!-- BEGIN step:claim-s37 -->
<a id="step-97"></a>
### Step 97: S37: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), straight through, settlement instructed by OmniSyn

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 24, OmniSyn side.** Shows the result of [step 25](#step-25) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S37 (step 25). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the printout of step 25 (the bill); the token narrows the list to the claims of the patient, and the claim of S37 is picked among them by the estimate number printed on the bill (the claim reference of the row). The claim is ADVISORY and, by the limit of its claim type and the open tasks, expected to go straight through: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use); OmniSyn proposes an outcome, routes the claim without an assessor and instructs settlement itself. No decision is given. **Output:** the page of the claim in the state SETTLEMENT_INSTRUCTED, framed on the "Lifecycle" card (events FINALISED, PROPOSED and SETTLEMENT_INSTRUCTED, the last one by the system) with the settlement instruction below it. The stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P06`, read from the printout of step 25 (the bill). The claim `CLM-46` (reference from the result panel) is row 4 of 8 on the page (8 claims matched).
- The claim page shows member `SYN-P06`, type `WORK_INJURY`, source `OPENEMR`, status `ADVISORY` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 3200 and known total 3200. The panel of step 25 showed status `ADVISORY`, settlement total 3200 and Bill 3200; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `ADVISORY`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `ADJUST` and routed it `STRAIGHT_THROUGH`: "Clean claim within the straight-through limit: no assessor needed". The stamp is `AUD-20261226-000110`. OmniSyn instructed settlement itself: template `SI-14`, instructed amount 1530.
- The claim page ends in the state `SETTLEMENT_INSTRUCTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), SETTLEMENT_INSTRUCTED (omnisyn, SYSTEM). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `ADVISORY` before and `ADVISORY` after; the accident status was `CONFIRMED` before and `CONFIRMED` after.
- Requests sent by this step: finalise 1, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/97-omnisyn-claim-s37-window-expired-input.png)

![output](screenshots/97-omnisyn-claim-s37-window-expired-output.png)
<!-- END step:claim-s37 -->

<!-- BEGIN step:S38 -->
<a id="step-27"></a>
### Step 27: S38: disputed work injury, Save is not blocked

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 27, OpenEMR side.** Result in OmniSyn: [step 29](#step-29) (Screen 6) and [step 98](#step-98) (Screen 4).

Patient `SYN-P06`. Chosen in the Demo scenario dropdown: "S38: disputed work injury, Save is not blocked". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: HCPCS `OS-WI-XR`, an OmniSyn service line. Panel: Claim type `WORK_INJURY`, Care setting `OUTPATIENT`, Gross SGD `800`. "More OmniSyn fields": Accident reference = `WICA-P06-DISPUTED`. Press **Save** (the check runs first).

Expected (class P): `REFERRED`, error codes ERR-31. Save is not blocked.

Press **Save**: the check runs first. The REFERRED badge appears and Save is not blocked: the page goes on to save and leaves for the encounter Summary within a moment. The output screenshot shows the badge after pressing Save, because the capture script holds the page in place (it cancels the form submit and records that the Save was submitted).

Observed in the capture of 2026-12-25: `REFERRED`, error codes ERR-31; the Save button was pressed and the submit was not blocked.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| HCPCS | `OS-WI-XR` | Work-injury X-ray | 800 |

The bill (the printout) shows the patient token `SYN-P06` in the box "Patient token"; the insurer finds the claim by it (step 98).

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 98.

![input](screenshots/27-s38-disputed-referred-input.png)

![output](screenshots/27-s38-disputed-referred-output.png)

**Printout after Save.** The same scenario was saved on a fresh visit, the visit was reopened (saved-sheet toolbar), Check was pressed again and then "Print patient cost estimate": the saved fee sheet lines (together `800.00`) do not add up to the Bill of the panel (`0.00`), so the module asked first (the confirm box was accepted) and printed the total only, without items; the printout total `S$0` equals the Bill of the panel (Yes). The picture is the HTML of the module's print answer re-rendered in a browser page, because the real printout goes to the printer dialog. This printout is a weak illustration: the answer carries no bill (the panel Bill is 0.00), so the module withheld the saved items and the picture shows `S$0`; the saved fee lines are listed in the table above.

![printout](screenshots/27-s38-disputed-referred-printout.png)
<!-- END step:S38 -->

<!-- BEGIN step:S39 -->
<a id="step-28"></a>
### Step 28: S39: chronic degeneration, medical officer needed

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 27, OpenEMR side.** Result in OmniSyn: [step 29](#step-29) (Screen 6) and [step 99](#step-99) (Screen 4).

Patient `SYN-P06`. Chosen in the Demo scenario dropdown: "S39: chronic degeneration, medical officer needed". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: HCPCS `OS-WI-CONS`, an OmniSyn service line. Panel: Claim type `WORK_INJURY`, Care setting `OUTPATIENT`, Gross SGD `250`. "More OmniSyn fields": Accident reference = `WICA-P06-CHRONIC`. Press **Check with OmniSyn**.

Expected (class P): `REFERRED`, error codes ERR-32.

The module sends the REFERRED claim; the medical officer review is a task in OmniSyn (step 29).

Observed in the capture of 2026-12-25: `REFERRED`, error codes ERR-32.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| HCPCS | `OS-WI-CONS` | Work-injury consultation (incl. dressing) | 250 |

The bill (the printout) shows the patient token `SYN-P06` in the box "Patient token"; the insurer finds the claim by it (step 99).

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 99.

![input](screenshots/28-s39-chronic-referred-input.png)

![output](screenshots/28-s39-chronic-referred-output.png)

**Printout after Save.** The same scenario was saved on a fresh visit, the visit was reopened (saved-sheet toolbar), Check was pressed again and then "Print patient cost estimate": the saved fee sheet lines (together `250.00`) do not add up to the Bill of the panel (`0.00`), so the module asked first (the confirm box was accepted) and printed the total only, without items; the printout total `S$0` equals the Bill of the panel (Yes). The picture is the HTML of the module's print answer re-rendered in a browser page, because the real printout goes to the printer dialog. This printout is a weak illustration: the answer carries no bill (the panel Bill is 0.00), so the module withheld the saved items and the picture shows `S$0`; the saved fee lines are listed in the table above.

![printout](screenshots/28-s39-chronic-referred-printout.png)
<!-- END step:S39 -->

<!-- BEGIN step:S38-rulings -->
<a id="step-29"></a>
### Step 29: S38 and S39: the MOM ruling and the medical officer review (OmniSyn Screen 6)

**System:** OmniSyn back-office, Screen 6 (Human-in-the-Loop Work Queue).

**Pair 27, OmniSyn side.** Shows the result of [step 27](#step-27) and [step 28](#step-28) (OpenEMR).

In the OmniSyn web app (back-office), open Screen 6. The tasks to answer are the ones that the Checks of S38 (step 27, held for a MOM ruling, accident `WICA-P06-DISPUTED`) and S39 (step 28, causation to be established by a medical officer, accident `WICA-P06-CHRONIC`) created; the capture finds each through the page of its claim on Screen 4 and asserts that no other task of the same accident is pending. For each task it writes a reason and presses "Decline": the employer's dispute is upheld (the MOM ruling finds the injury not work-related) and the medical officer does not establish work causation (chronic wear and tear), so both accidents become DISMISSED, which the capture reads back from the claim page. No later step uses these two accidents. The module has no call for these rulings. The input screenshot shows the first task with its reason typed; the output screenshot shows the queue after both decisions.

Observed in the capture of 2026-12-25:

- S38, accident `WICA-P06-DISPUTED`: the task of the Check of S38, `HITL-20261225-0002` (type `MOM_RULING`), found through its claim `CLM-47` (detail.hitl_task_ref of the claim); answered "Decline" with the reason "Walkthrough: MOM ruled the injury not work-related (synthetic data)"; recorded `DECLINED`. The claim page shows the task as `DECLINED`; the accident was `DISPUTED` and is now `DISMISSED`; no other task of the accident was pending.
- S39, accident `WICA-P06-CHRONIC`: the task of the Check of S39, `HITL-20261225-0003` (type `MEDICAL_OFFICER`), found through its claim `CLM-48` (detail.hitl_task_ref of the claim); answered "Decline" with the reason "Walkthrough: work causation not established, degenerative condition (synthetic data)"; recorded `DECLINED`. The claim page shows the task as `DECLINED`; the accident was `CONFIRMED` and is now `DISMISSED`; no other task of the accident was pending.
- Decision requests sent by this step: 2; other writes: 0.

![input](screenshots/29-mom-and-medical-rulings-input.png)

![output](screenshots/29-mom-and-medical-rulings-output.png)
<!-- END step:S38-rulings -->

<!-- BEGIN step:claim-s38 -->
<a id="step-98"></a>
### Step 98: S38: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), referred, Decline and a second approval

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 27, OmniSyn side.** Shows the result of [step 27](#step-27) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S38 (step 27). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the printout of step 27 (the bill); the token narrows the list to the claims of the patient, and the claim of S38 is picked among them by the estimate number printed on the bill (the claim reference of the row). The claim is REFERRED: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use) and OmniSyn refers it to an assessor. The assessor gives the first decision **Decline**, with the reason "Walkthrough: the accident was dismissed on Screen 6, so the work-injury claim is not payable (synthetic data)". A decision of this kind needs a second approval by a different person, so the claim waits in AWAITING_SECOND_APPROVAL until a senior assessor opens the Second approval card (it names the first decider) and presses Confirm, with the reason "Walkthrough: the senior assessor confirms the decline of S38, the reason given by the first assessor stands (synthetic data)". **Output:** the page of the claim, in the session of the second approver, in the state REJECTED. The picture is framed on the "Lifecycle" card: the state chip and the recorded events with the user, the role, the time and the audit reference; the stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P06`, read from the printout of step 27 (the bill). The claim `CLM-47` (reference from the result panel) is row 3 of 8 on the page (8 claims matched).
- The claim page shows member `SYN-P06`, type `WORK_INJURY`, source `OPENEMR`, status `REFERRED` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 0 and known total 0. The panel of step 27 showed status `REFERRED`, settlement total 0 and Bill 0; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `REFERRED`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `REJECT` and routed it `REFERRED`: "Referred to an assessor: the check referred the claim to a person; OmniSyn proposes to reject the claim". The stamp is `AUD-20261226-000113`.
- First decision by `superuser.sg`: **Decline** (`DECLINED`) with the reason "Walkthrough: the accident was dismissed on Screen 6, so the work-injury claim is not payable (synthetic data)". OmniSyn recorded it as `AUD-20261226-000115` and the claim page shows: "DECLINED by superuser.sg at 2026-12-25T16:03:37.978Z: Walkthrough: the accident was dismissed on Screen 6, so the work-injury claim is not payable (synthetic data) (AUD-20261226-000115)" The claim was then `AWAITING_SECOND_APPROVAL`; OmniSyn says a second approval is needed: yes.
- Second approval by `senior.lee` (the first decider was `superuser.sg`): `CONFIRMED` with the reason "Walkthrough: the senior assessor confirms the decline of S38, the reason given by the first assessor stands (synthetic data)", recorded as `AUD-20261226-000116`; the claim is then `REJECTED`.
- The claim page ends in the state `REJECTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), FIRST_DECISION (superuser.sg, SUPER_USER), SECOND_APPROVAL (senior.lee, SENIOR_ASSESSOR). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `REFERRED` before and `REFERRED` after; the accident status was `DISMISSED` before and `DISMISSED` after.
- Requests sent by this step: finalise 1, first decision 1, second approval 1; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/98-omnisyn-claim-s38-disputed-referred-input.png)

![output](screenshots/98-omnisyn-claim-s38-disputed-referred-output.png)
<!-- END step:claim-s38 -->

<!-- BEGIN step:claim-s39 -->
<a id="step-99"></a>
### Step 99: S39: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), referred, Decline and a second approval

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 27, OmniSyn side.** Shows the result of [step 28](#step-28) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S39 (step 28). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the printout of step 28 (the bill); the token narrows the list to the claims of the patient, and the claim of S39 is picked among them by the estimate number printed on the bill (the claim reference of the row). The claim is REFERRED: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use) and OmniSyn refers it to an assessor. The assessor gives the first decision **Decline**, with the reason "Walkthrough: the accident was dismissed on Screen 6, so the work-injury claim is not payable (synthetic data)". A decision of this kind needs a second approval by a different person, so the claim waits in AWAITING_SECOND_APPROVAL until a senior assessor opens the Second approval card (it names the first decider) and presses Confirm, with the reason "Walkthrough: the senior assessor confirms the decline of S39, the reason given by the first assessor stands (synthetic data)". **Output:** the page of the claim, in the session of the second approver, in the state REJECTED. The picture is framed on the "Lifecycle" card: the state chip and the recorded events with the user, the role, the time and the audit reference; the stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P06`, read from the printout of step 28 (the bill). The claim `CLM-48` (reference from the result panel) is row 2 of 8 on the page (8 claims matched).
- The claim page shows member `SYN-P06`, type `WORK_INJURY`, source `OPENEMR`, status `REFERRED` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 0 and known total 0. The panel of step 28 showed status `REFERRED`, settlement total 0 and Bill 0; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `REFERRED`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `REJECT` and routed it `REFERRED`: "Referred to an assessor: the check referred the claim to a person; OmniSyn proposes to reject the claim". The stamp is `AUD-20261226-000117`.
- First decision by `superuser.sg`: **Decline** (`DECLINED`) with the reason "Walkthrough: the accident was dismissed on Screen 6, so the work-injury claim is not payable (synthetic data)". OmniSyn recorded it as `AUD-20261226-000119` and the claim page shows: "DECLINED by superuser.sg at 2026-12-25T16:03:47.930Z: Walkthrough: the accident was dismissed on Screen 6, so the work-injury claim is not payable (synthetic data) (AUD-20261226-000119)" The claim was then `AWAITING_SECOND_APPROVAL`; OmniSyn says a second approval is needed: yes.
- Second approval by `senior.lee` (the first decider was `superuser.sg`): `CONFIRMED` with the reason "Walkthrough: the senior assessor confirms the decline of S39, the reason given by the first assessor stands (synthetic data)", recorded as `AUD-20261226-000120`; the claim is then `REJECTED`.
- The claim page ends in the state `REJECTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), FIRST_DECISION (superuser.sg, SUPER_USER), SECOND_APPROVAL (senior.lee, SENIOR_ASSESSOR). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `REFERRED` before and `REFERRED` after; the accident status was `DISMISSED` before and `DISMISSED` after.
- Requests sent by this step: finalise 1, first decision 1, second approval 1; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/99-omnisyn-claim-s39-chronic-referred-input.png)

![output](screenshots/99-omnisyn-claim-s39-chronic-referred-output.png)
<!-- END step:claim-s39 -->

<!-- BEGIN step:S40 -->
<a id="step-30"></a>
### Step 30: S40: late presentation, priced with an adjuster check

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 30, OpenEMR side.** Result in OmniSyn: [step 31](#step-31) (Screen 6) and [step 100](#step-100) (Screen 4).

Patient `SYN-P06`. Chosen in the Demo scenario dropdown: "S40: late presentation, priced with an adjuster check". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: HCPCS `OS-WI-CONS`, an OmniSyn service line. Panel: Claim type `WORK_INJURY`, Care setting `OUTPATIENT`, Gross SGD `180`. "More OmniSyn fields": Accident reference = `WICA-P06-LATE`, Accident status = `CONFIRMED`. Press **Check with OmniSyn**.

Expected (class P): `ADVISORY`, error codes ERR-33 (corporate 180).

A late presentation does not block the claim: it is priced and an adjuster check runs alongside (step 31).

Observed in the capture of 2026-12-25: `ADVISORY`, error codes ERR-33; corporate 180, cash 0.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| HCPCS | `OS-WI-CONS` | Work-injury consultation (incl. dressing) | 180 |

The bill (the printout) shows the patient token `SYN-P06` in the box "Patient token"; the insurer finds the claim by it (step 100).

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 100.

![input](screenshots/30-s40-late-presentation-input.png)

![output](screenshots/30-s40-late-presentation-output.png)

**Printout after Save.** The same scenario was saved on a fresh visit, the visit was reopened (saved-sheet toolbar), Check was pressed again and then "Print patient cost estimate": the printout lists 1 saved fee sheet item(s), its total `S$180` equals the Bill of the panel (Yes), and no total-only confirm box appeared. The picture is the HTML of the module's print answer re-rendered in a browser page, because the real printout goes to the printer dialog.

![printout](screenshots/30-s40-late-presentation-printout.png)
<!-- END step:S40 -->

<!-- BEGIN step:S40-review -->
<a id="step-31"></a>
### Step 31: S40: the adjuster review of the late presentation (OmniSyn Screen 6)

**System:** OmniSyn back-office, Screen 6 (Human-in-the-Loop Work Queue).

**Pair 30, OmniSyn side.** Shows the result of [step 30](#step-30) (OpenEMR).

In the OmniSyn web app (back-office), open Screen 6. The task to answer is the adjuster review task that the Check of S40 (step 30, accident `WICA-P06-LATE`) created, found through the page of its claim on Screen 4 (no other task of the accident is pending). The capture opens it, writes a reason and presses "Approve" (incident report verified): a late presentation is paid in parallel, and verified is the normal result. The adjuster review never changes the accident, so it stays CONFIRMED, and the claim stays as it was priced. The module has no call for this review.

Observed in the capture of 2026-12-25:

- S40, accident `WICA-P06-LATE`: the task of the Check of S40, `HITL-20261225-0004` (type `ADJUSTER_REVIEW`), found through its claim `CLM-49` (detail.hitl_task_ref of the claim); answered "Approve" with the reason "Walkthrough: incident report verified (synthetic data)"; recorded `APPROVED`. The claim page shows the task as `APPROVED`; the accident was `CONFIRMED` and is now `CONFIRMED` (unchanged: this task never changes the accident); no other task of the accident was pending.
- Decision requests sent by this step: 1; other writes: 0.

![input](screenshots/31-adjuster-review-late-input.png)

![output](screenshots/31-adjuster-review-late-output.png)
<!-- END step:S40-review -->

<!-- BEGIN step:claim-s40 -->
<a id="step-100"></a>
### Step 100: S40: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), straight through, settlement instructed by OmniSyn

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 30, OmniSyn side.** Shows the result of [step 30](#step-30) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S40 (step 30). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the printout of step 30 (the bill); the token narrows the list to the claims of the patient, and the claim of S40 is picked among them by the estimate number printed on the bill (the claim reference of the row). The claim is ADVISORY and, by the limit of its claim type and the open tasks, expected to go straight through: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use); OmniSyn proposes an outcome, routes the claim without an assessor and instructs settlement itself. No decision is given. **Output:** the page of the claim in the state SETTLEMENT_INSTRUCTED, framed on the "Lifecycle" card (events FINALISED, PROPOSED and SETTLEMENT_INSTRUCTED, the last one by the system) with the settlement instruction below it. The stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P06`, read from the printout of step 30 (the bill). The claim `CLM-49` (reference from the result panel) is row 1 of 8 on the page (8 claims matched).
- The claim page shows member `SYN-P06`, type `WORK_INJURY`, source `OPENEMR`, status `ADVISORY` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 180 and known total 180. The panel of step 30 showed status `ADVISORY`, settlement total 180 and Bill 180; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `ADVISORY`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `ADJUST` and routed it `STRAIGHT_THROUGH`: "Clean claim within the straight-through limit: no assessor needed". The stamp is `AUD-20261226-000121`. OmniSyn instructed settlement itself: template `SI-12`, instructed amount 180.
- The claim page ends in the state `SETTLEMENT_INSTRUCTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), SETTLEMENT_INSTRUCTED (omnisyn, SYSTEM). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `ADVISORY` before and `ADVISORY` after; the accident status was `CONFIRMED` before and `CONFIRMED` after.
- Requests sent by this step: finalise 1, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/100-omnisyn-claim-s40-late-presentation-input.png)

![output](screenshots/100-omnisyn-claim-s40-late-presentation-output.png)
<!-- END step:claim-s40 -->

<!-- BEGIN step:S22 -->
<a id="step-32"></a>
### Step 32: S22: clean claim after an e-LOG variance

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 32, OpenEMR side.** Result in OmniSyn: [step 34](#step-34) (Screen 7) and [step 101](#step-101) (Screen 4).

Patient `SYN-P01`. Chosen in the Demo scenario dropdown: "S22: clean claim after an e-LOG variance". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: CPT4 `OSD-2B-POLYP` (TOSP band 2B), a TOSP procedure. Panel: Claim type `DAY_SURGERY`, Care setting `DAY_SURGERY`, Gross SGD `6200`. Press **Check with OmniSyn**.

Expected (class P): `CLEARED`.

The e-LOG request, its approval and the final bill that come before this check are Not performed (module has no such call). Only the fee-sheet check of the claim is performed here.

`OSD-2B-POLYP` is a seeded demo code of the band `2B`; its fee equals the gross.

Observed in the capture of 2026-12-25: `CLEARED`.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| CPT4 | `OSD-2B-POLYP` | [2B] COLON, COLONOSCOPY WITH POLYPECTOMY - OMNISYN DEMO CODE (WORKBOOK BAND 2B) | 6200 |

The bill (the printout) shows the patient token `SYN-P01` in the box "Patient token"; the insurer finds the claim by it (step 101).

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 101.

![input](screenshots/32-s22-clean-claim-input.png)

![output](screenshots/32-s22-clean-claim-output.png)

**Printout after Save.** The same scenario was saved on a fresh visit, the visit was reopened (saved-sheet toolbar), Check was pressed again and then "Print patient cost estimate": the printout lists 1 saved fee sheet item(s), its total `S$6200` equals the Bill of the panel (Yes), and no total-only confirm box appeared. The picture is the HTML of the module's print answer re-rendered in a browser page, because the real printout goes to the printer dialog.

![printout](screenshots/32-s22-clean-claim-printout.png)
<!-- END step:S22 -->

<!-- BEGIN step:S26 -->
<a id="step-33"></a>
### Step 33: S26: clean claim, final bill above the e-LOG approval

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 32, OpenEMR side.** Result in OmniSyn: [step 34](#step-34) (Screen 7) and [step 102](#step-102) (Screen 4).

Patient `SYN-P01`. Chosen in the Demo scenario dropdown: "S26: clean claim, final bill above the e-LOG approval". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: CPT4 `OSD-3B-KNEESCOPE` (TOSP band 3B), a TOSP procedure. Panel: Claim type `DAY_SURGERY`, Care setting `DAY_SURGERY`, Gross SGD `8750`. Press **Check with OmniSyn**.

Expected (class P): `CLEARED`.

The e-LOG request (approved 8500), its approval and the final bill are Not performed (module has no such call). Only the fee-sheet check of the final claim of 8750 is performed here.

`OSD-3B-KNEESCOPE` is a seeded demo code of the band `3B`; its fee equals the gross.

Observed in the capture of 2026-12-25: `CLEARED`.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| CPT4 | `OSD-3B-KNEESCOPE` | [3B] KNEE, ARTHROSCOPY, DIAGNOSTIC/THERAPEUTIC - OMNISYN DEMO CODE (WORKBOOK BAND 3B) | 8750 |

The bill (the printout) shows the patient token `SYN-P01` in the box "Patient token"; the insurer finds the claim by it (step 102).

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 102.

![input](screenshots/33-s26-clean-claim-input.png)

![output](screenshots/33-s26-clean-claim-output.png)

**Printout after Save.** The same scenario was saved on a fresh visit, the visit was reopened (saved-sheet toolbar), Check was pressed again and then "Print patient cost estimate": the printout lists 1 saved fee sheet item(s), its total `S$8750` equals the Bill of the panel (Yes), and no total-only confirm box appeared. The picture is the HTML of the module's print answer re-rendered in a browser page, because the real printout goes to the printer dialog.

![printout](screenshots/33-s26-clean-claim-printout.png)
<!-- END step:S26 -->

<!-- BEGIN step:S22-elog -->
<a id="step-34"></a>
### Step 34: S22 and S26: the e-LOG desk, read only (OmniSyn Screen 7)

**System:** OmniSyn back-office, Screen 7 (e-LOG Payer Desk).

**Pair 32, OmniSyn side.** Shows the result of [step 32](#step-32) and [step 33](#step-33) (OpenEMR).

In the OmniSyn web app (back-office), open Screen 7, the e-LOG payer desk. The pending requests and the list "Episodes with an e-LOG" are shown, read only, with no decision. The desk is empty: no e-LOG request was ever made on this OmniSyn stack, because the module sends none (the capture asserts that the pending requests read 0 and that the list of episodes has no row). The e-LOG request, approval and final bill of S22 and S26 are Not performed (module has no such call).

Observed in the capture of 2026-12-25:

- Pending requests: 0; rows in "Episodes with an e-LOG": 0.

![input](screenshots/34-elog-desk-evidence-input.png)

![output](screenshots/34-elog-desk-evidence-output.png)
<!-- END step:S22-elog -->

<!-- BEGIN step:claim-s22 -->
<a id="step-101"></a>
### Step 101: S22: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), straight through, settlement instructed by OmniSyn

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 32, OmniSyn side.** Shows the result of [step 32](#step-32) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S22 (step 32). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the printout of step 32 (the bill); the token narrows the list to the claims of the patient, and the claim of S22 is picked among them by the estimate number printed on the bill (the claim reference of the row). The claim is CLEARED and, by the limit of its claim type and the open tasks, expected to go straight through: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use); OmniSyn proposes an outcome, routes the claim without an assessor and instructs settlement itself. No decision is given. **Output:** the page of the claim in the state SETTLEMENT_INSTRUCTED, framed on the "Lifecycle" card (events FINALISED, PROPOSED and SETTLEMENT_INSTRUCTED, the last one by the system) with the settlement instruction below it. The stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P01`, read from the printout of step 32 (the bill). The claim `CLM-50` (reference from the result panel) is row 2 of 15 on the page (15 claims matched).
- The claim page shows member `SYN-P01`, type `DAY_SURGERY`, source `OPENEMR`, status `CLEARED` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 6200 and known total 6200. The panel of step 32 showed status `CLEARED`, settlement total 6200 and Bill 6200; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `CLEARED`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `PAY` and routed it `STRAIGHT_THROUGH`: "Clean claim within the straight-through limit: no assessor needed". The stamp is `AUD-20261226-000124`. OmniSyn instructed settlement itself: template `SI-01`, instructed amount 6140.
- The claim page ends in the state `SETTLEMENT_INSTRUCTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), SETTLEMENT_INSTRUCTED (omnisyn, SYSTEM). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `CLEARED` before and `CLEARED` after; the accident status was `none` before and `none` after.
- Requests sent by this step: finalise 1, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/101-omnisyn-claim-s22-clean-claim-input.png)

![output](screenshots/101-omnisyn-claim-s22-clean-claim-output.png)
<!-- END step:claim-s22 -->

<!-- BEGIN step:claim-s26 -->
<a id="step-102"></a>
### Step 102: S26: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), straight through, settlement instructed by OmniSyn

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 32, OmniSyn side.** Shows the result of [step 33](#step-33) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S26 (step 33). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the printout of step 33 (the bill); the token narrows the list to the claims of the patient, and the claim of S26 is picked among them by the estimate number printed on the bill (the claim reference of the row). The claim is CLEARED and, by the limit of its claim type and the open tasks, expected to go straight through: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use); OmniSyn proposes an outcome, routes the claim without an assessor and instructs settlement itself. No decision is given. **Output:** the page of the claim in the state SETTLEMENT_INSTRUCTED, framed on the "Lifecycle" card (events FINALISED, PROPOSED and SETTLEMENT_INSTRUCTED, the last one by the system) with the settlement instruction below it. The stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P01`, read from the printout of step 33 (the bill). The claim `CLM-51` (reference from the result panel) is row 1 of 15 on the page (15 claims matched).
- The claim page shows member `SYN-P01`, type `DAY_SURGERY`, source `OPENEMR`, status `CLEARED` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 8750 and known total 8750. The panel of step 33 showed status `CLEARED`, settlement total 8750 and Bill 8750; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `CLEARED`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `PAY` and routed it `STRAIGHT_THROUGH`: "Clean claim within the straight-through limit: no assessor needed". The stamp is `AUD-20261226-000127`. OmniSyn instructed settlement itself: template `SI-01`, instructed amount 8562.5.
- The claim page ends in the state `SETTLEMENT_INSTRUCTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), SETTLEMENT_INSTRUCTED (omnisyn, SYSTEM). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `CLEARED` before and `CLEARED` after; the accident status was `none` before and `none` after.
- Requests sent by this step: finalise 1, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/102-omnisyn-claim-s26-clean-claim-input.png)

![output](screenshots/102-omnisyn-claim-s26-clean-claim-output.png)
<!-- END step:claim-s26 -->

## K. Estimate and OmniSyn records

This section follows checks from the fee sheet's "Demo scenario" dropdown to the places where they are recorded: <!-- BEGIN k-range -->steps 68 to 78<!-- END k-range -->. It is group K of the capture. Its step numbers continue after step 67, and the section stands before section F because the group runs before F; like the I and J section it is in README order, not in run order. The patients are the same synthetic ones as elsewhere (`SYN-P01` and `SYN-P06`); every scenario and its expected status come from the step of the same scenario in `capture/scenarios.json`, and every figure below the pictures is read from `capture/observed.json`.

What the section shows, in the order of the steps:

1. **The dropdown on a new sheet.** The dropdown is offered on a new fee sheet only. Choosing a scenario adds its code lines to the page, but they are not stored in the billing table until the clerk presses Save, so the sheet is still new after the choice. The first steps show the list, the choice and the check on that sheet.
2. **The printed estimate, before and after saving.** "Print patient cost estimate" builds a patient printout from the stored claim and the saved fee-sheet lines. **A printout made before the fee sheet is saved is the total-only case:** the lines the dropdown added are not in the billing table yet, so the saved lines do not add up to the OmniSyn Total, and the module asks for a confirmation first (a box whose text is the button's own); once it is accepted the printout shows the total and no items. After Save and a new Check the saved lines add up, no confirmation is asked and the printout lists the items. Each printout writes one audit event in OpenEMR. OmniSyn only reads the claim for a print: nothing is written to OmniSyn. A BLOCKED or NOT PRICED claim is not printable. The real printout goes to a hidden frame and the browser's print dialog, which a screenshot cannot show; the pictures of the printouts are the same document (the `html` that the module answers) opened in a page of the same browser, with the stack's own stylesheet.
3. **The saved sheet.** Save runs a check before it saves (the check before Save). OmniSyn answers the same fee-sheet content with the same claim, so re-checking it returns the same claim reference: the Check, the check before Save and the Check on the saved sheet are one claim and one audit row, shown in the table below and on the OmniSyn screens. On a sheet that has saved lines the toolbar refills the claim type and the care setting from the last Check and locks them, shows Gross read only at the sum of the saved fees, and has no dropdown. That is why the dropdown pictures of the earlier steps, which were taken before this rule, show a different toolbar.
4. **The OmniSyn side, read only.** The Claims screen lists every check that the module sent, with the claim reference of the OpenEMR panel; the page of a held claim shows the task that is owed; the work queue shows that task; the audit trail has a row for each check. The capture selects and reads these pages and posts no decision and no form; it records how many decision requests it sent (none).

There is no screen of that name for the settlement: see "Which screens are used" for where the settlement of a check is shown. e-LOG: the module sends no e-LOG request, so none of these checks creates an e-LOG record; the capture reads the e-LOG desk's pending requests and episode rows before the first and after the last check of this group, without a picture, and the table below records that they did not change.

Where a check shows up in OmniSyn (generated from `capture/observed.json`):

<!-- BEGIN omnisyn-records -->
| Step | Check | Claim reference | Status | Settlement total / Bill | Claims (Screen 4) | Audit (Screen 3) | Work Queue (Screen 6) | e-LOG (Screen 7) |
|---|---|---|---|---|---|---|---|---|
| 69 | Check on the new sheet | `CLM-1` | `CLEARED` | 2200 / 2200 | listed, source OPENEMR, status CLEARED | VALIDATED row `AUD-20261226-000003` | 0 pending tasks for the patient | not applicable: the module sends no e-LOG request; pending requests "0" before and "0" after, episode rows 0 and 0 |
| 71 | Check before Save | `CLM-1` | `CLEARED` | 2200 / 2200 | listed, source OPENEMR, status CLEARED | VALIDATED row `AUD-20261226-000003` | 0 pending tasks for the patient | not applicable: the module sends no e-LOG request; pending requests "0" before and "0" after, episode rows 0 and 0 |
| 72 | Check on the saved sheet | `CLM-1` | `CLEARED` | 2200 / 2200 | listed, source OPENEMR, status CLEARED | VALIDATED row `AUD-20261226-000003` | 0 pending tasks for the patient | not applicable: the module sends no e-LOG request; pending requests "0" before and "0" after, episode rows 0 and 0 |
| 74 | Held claim (S34) | `CLM-2` | `BLOCKED` | 0 / 0 | listed, source OPENEMR, status BLOCKED | VALIDATED row `AUD-20261226-000005` | task `HITL-20261226-0001` (CONFIRM_ACCIDENT) pending | not applicable: the module sends no e-LOG request; pending requests "0" before and "0" after, episode rows 0 and 0 |

OmniSyn answers the same fee-sheet content with the same claim: re-checking it returns the same claim reference, so the Check, the check before Save and the Check on the saved sheet are one claim, listed once on Screen 4 and answered by one audit row, and the printouts of the trail carry that one reference.
<!-- END omnisyn-records -->

<!-- BEGIN step:trail-dropdown -->
<a id="step-68"></a>
### Step 68: Trail, 1 of 7: choose S01 in the Demo scenario dropdown of a new fee sheet

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 68, OpenEMR side.** No OmniSyn screen shows this step alone; the pair goes on with [step 75](#step-75), [step 76](#step-76), [step 77](#step-77) and [step 78](#step-78).

Patient `SYN-P01`, a new visit, the Fee Sheet with no code line yet. **Input:** the "Demo scenario" list in the OmniSyn toolbar, expanded in place (a headless browser cannot photograph the native pop-up; the page and the entries are the real ones). Choose the scenario S01 and accept the browser's confirmation. **Output:** the fee sheet after the choice: the scenario's code line is on the sheet (not stored yet) and the toolbar is filled. This is the step that shows what the dropdown does on a sheet that is still new; it is offered on a new sheet only (see "Fill a scenario from the fee sheet").

Observed in the capture of 2026-12-25:

- The "Demo scenario" dropdown is offered on the new sheet: yes; it lists 14 scenarios, S01 among them: yes. The entries are: "S01: cleared with no corrections", "S02: screening colonoscopy under the age gate (ERR-03)", "S03: unbundling pair, two corrections", "ERR-18: approved e-LOG amount", "S44: personal accident with an accident reference (visit must be dated 2026-11-27)", "S22: clean claim after an e-LOG variance", "S26: clean claim, final bill above the e-LOG approval", "S04: surgical band 4A, employer pays first", "S05: band 3A inpatient stay is clean (claim type DAY_SURGERY as a stand-in)", "S06: panel specialist, employer pays first", "S07: superficial excision ranks MSP (ERR-05)", "S19: personal accident inside the 72 hour window", "S20: personal accident after the first-treatment window (ERR-34)", "S45: personal accident, two policies, sub-limit exhausted (ERR-37)".
- Chosen: "S01: cleared with no corrections". Confirm text: "Add the code lines of this scenario to the fee sheet and fill the OmniSyn fields? Saved lines that are not part of this scenario are marked for deletion and are removed when you press Save. Nothing is deleted before that."
- Page reloaded: yes. The page read back after the fill equals the scenario of `capture/scenarios.json`: yes.
- Toolbar after the fill: claim type `DAY_SURGERY`, care setting `DAY_SURGERY`, gross `2200`. After the reload the sheet counts as saved: no; the dropdown is still offered: yes.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| CPT4 | `SA710B` | [1B] BREAST, VARIOUS LESIONS, TRUCUT BIOPSY, ULTRASOUND GUIDED OR STEREOTACTIC (SINGLE) | 2200 |

![input](screenshots/68-trail-dropdown-s01-input.png)

![output](screenshots/68-trail-dropdown-s01-output.png)
<!-- END step:trail-dropdown -->

<!-- BEGIN step:trail-check -->
<a id="step-69"></a>
### Step 69: Trail, 2 of 7: Check with OmniSyn on that sheet

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 68, OpenEMR side.** Result in OmniSyn: [step 75](#step-75) (Screen 4) and [step 78](#step-78) (Screen 3).

Same page, same visit as step 68. Press **Check with OmniSyn**. **Input:** the sheet as the dropdown left it. **Output:** the answer panel with the status, the claim reference ("Claim CLM-nnn", the reference that OmniSyn shows for this check), the Bill (the gross when MAF applies) and the settlement total, and the **Print patient cost estimate** button. The scenario and its expected status are those of the S01 step (step 05).

Observed in the capture of 2026-12-25:

- Status `CLEARED`; the scenario's expected status is `CLEARED`, matched: yes.
- The panel shows the claim reference `CLM-1`, Bill 2200, the settlement total 2200 (the same number as the Bill, or the Claimable total when MAF made the Bill the gross), and the patient token `SYN-P01`.
- The Check sent claim type `DAY_SURGERY` and care setting `DAY_SURGERY` (the values the toolbar held when the button was pressed).
- The panel offers "Print patient cost estimate": yes.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| CPT4 | `SA710B` | [1B] BREAST, VARIOUS LESIONS, TRUCUT BIOPSY, ULTRASOUND GUIDED OR STEREOTACTIC (SINGLE) | 2200 |

![input](screenshots/69-trail-check-s01-input.png)

![output](screenshots/69-trail-check-s01-output.png)
<!-- END step:trail-check -->

<!-- BEGIN step:trail-print-before-save -->
<a id="step-70"></a>
### Step 70: Trail, 3 of 7: Print patient cost estimate before saving (confirm box, total only)

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 68, OpenEMR side.** No OmniSyn screen shows this step alone; the pair goes on with [step 75](#step-75), [step 76](#step-76), [step 77](#step-77) and [step 78](#step-78).

Same page, same visit as step 69; nothing has been saved yet. Press **Print patient cost estimate**. The module asks OmniSyn again for the stored claim (nothing is written to OmniSyn) and reads the saved fee-sheet lines and the patient's name from OpenEMR. The code lines that the dropdown added are on the page but are not stored until Save, so the saved lines do not add up to the OmniSyn Total, and the browser asks first ("Print anyway?"). The capture accepts. **Input:** the answer panel with the button. **Output:** the printout, which shows the total and no item lines; the confirmation text is the button's own `data-omnisyn-print-confirm` text. A native confirmation box cannot be photographed, so its text is quoted below. In OpenEMR the printout is loaded into a hidden frame and printed with the browser's print dialog, which a screenshot cannot show; the picture here is the same document (the `html` of the module's answer), opened in a page of the same browser with the stack's own stylesheet. The name on it is the synthetic patient's.

Observed in the capture of 2026-12-25:

- The sheet counts as saved before Print: no; code lines on the page: 1; saved billing lines: 0.
- Confirm box shown: yes (confirm). Its text equals the `data-omnisyn-print-confirm` text of the button: yes. Text: "The fee sheet is not saved, or its total differs from the OmniSyn bill, so the printout will show the total only and not the fee sheet items. Print anyway?"
- The confirmation was accepted; items listed in the printout: no, item rows 0. Note under the button: "Items not listed: the saved fee sheet total differs from the OmniSyn bill. Save the fee sheet and check again."
- Printout total `S$2200` equals the panel Bill: yes; you pay today `S$0`; payer rows 2; the printout carries the patient name: yes (the synthetic name, not recorded here); print requests seen: 2 (the first, withheld, wrote no audit event).

![input](screenshots/70-trail-print-before-save-input.png)

![output](screenshots/70-trail-print-before-save-output.png)
<!-- END step:trail-print-before-save -->

<!-- BEGIN step:trail-save-reopen -->
<a id="step-71"></a>
### Step 71: Trail, 4 of 7: Save the sheet and reopen the visit (locked saved-sheet toolbar)

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 68, OpenEMR side.** Result in OmniSyn: [step 75](#step-75) (Screen 4) and [step 78](#step-78) (Screen 3).

Choose the rendering provider and press **Save**. The module checks before it saves, which is one more check of the same fee-sheet content. OmniSyn answers the same content with the same claim, so this check returns the claim reference of the Check of step 69 and adds no claim and no audit row (listed below and on the OmniSyn screens); if the panel asks for a confirmation the capture ticks it and presses Continue. The lines become billing lines. Then open the visit again and **Administrative > Fee Sheet**. **Input:** the sheet just before Save. **Output:** the reloaded fee sheet of the saved visit. On a saved sheet the module refills the claim type and care setting from the last check and locks them, shows Gross read only at the sum of the saved fees, and offers no "Demo scenario" dropdown. The values that the Check of step 69 used and the sum of the saved fees are listed below.

Observed in the capture of 2026-12-25:

- Save pressed: yes. The check before Save returned claim `CLM-1`, the same claim as step 69: yes, status `CLEARED`, Bill 2200, settlement total 2200; check requests seen 1; Continue pressed: no.
- After reopening the visit the sheet counts as saved: yes.
- Claim type `DAY_SURGERY`: disabled yes, equal to the one the Check used (`DAY_SURGERY`).
- Care setting `DAY_SURGERY`: disabled yes, equal to the one the Check used (`DAY_SURGERY`).
- Gross `2200`: read only yes; the saved fees add up to `2200`.
- The "Demo scenario" dropdown is offered: no.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| CPT4 | `SA710B` | [1B] BREAST, VARIOUS LESIONS, TRUCUT BIOPSY, ULTRASOUND GUIDED OR STEREOTACTIC (SINGLE) | 2200 |

![input](screenshots/71-trail-save-reopen-input.png)

![output](screenshots/71-trail-save-reopen-output.png)
<!-- END step:trail-save-reopen -->

<!-- BEGIN step:trail-check-print-saved -->
<a id="step-72"></a>
### Step 72: Trail, 5 of 7: Check again on the saved sheet and print (items listed)

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 68, OpenEMR side.** Result in OmniSyn: [step 75](#step-75) (Screen 4) and [step 78](#step-78) (Screen 3).

On the reopened, saved sheet press **Check with OmniSyn** again (the locked values are posted), then **Print patient cost estimate**. The saved lines now add up to the Total, so **no confirmation box appears** and the printout lists the fee-sheet items. **Input:** the answer panel of the check on the saved sheet, with the button. **Output:** the printout, made as described at step 70. The claim reference is the same as that of step 69 and of the Save: re-checking the same content returns the same claim, so the three checks are one claim.

Observed in the capture of 2026-12-25:

- Status `CLEARED`, claim reference `CLM-1` (the same as that of step 69: yes; the same as that of the Save: yes; re-checking the same content returns the same claim), Bill 2200, settlement total 2200. The locked values posted were claim type `DAY_SURGERY` and care setting `DAY_SURGERY`.
- Confirm box shown: no. Items listed in the printout: yes; note under the button: none.
- Printout total `S$2200` equals the panel Bill: yes, item rows 1, the item amounts add up to the printout total: yes; you pay today `S$0`; the printout carries the patient name: yes (the synthetic name, not recorded here).
- Item: [1B] BREAST, VARIOUS LESIONS, TRUCUT BIOPSY, ULTRASOUND GUIDED OR STEREOTACTIC (SINGLE), `S$2200`.

![input](screenshots/72-trail-check-print-saved-input.png)

![output](screenshots/72-trail-check-print-saved-output.png)
<!-- END step:trail-check-print-saved -->

<!-- BEGIN step:trail-print-audit-log -->
<a id="step-73"></a>
### Step 73: Trail, 6 of 7: the OpenEMR audit log rows of the printouts

**System:** OpenEMR admin (logged in as `admin`).

**Pair 68, OpenEMR side.** No OmniSyn screen shows this step alone; the pair goes on with [step 75](#step-75), [step 76](#step-76), [step 77](#step-77) and [step 78](#step-78).

Log in as `admin` and open **Administration > Logs** (the Logs viewer). **Input:** the filter "Name of Events" set to the print event (the viewer lists an event without its last part and matches events that start with it). Press Submit. **Output:** the rows of the event `omnisyn-estimate-print`: one row for each printout that was produced (steps 70 and 72), with the comment `claim_ref=<claim reference>`. Both printouts carry the same claim reference, because the checks they stand on are one claim, so that reference has two rows. The first, withheld request of step 70 wrote no row, and no row of the refused event exists.

Observed in the capture of 2026-12-25:

- Logs filter "Name of Events": `omnisyn-estimate`. Printouts produced by this capture: 2.
- Rows of the event `omnisyn-estimate-print`: 2; rows of the refused event: 0; rows of other events with that prefix: 0. One row per printout produced, and no row of the refused event: yes.
- Row: user `demo_clerk`, success `1`, comment `claim_ref=CLM-1`.
- Row: user `demo_clerk`, success `1`, comment `claim_ref=CLM-1`.

![input](screenshots/73-trail-print-audit-log-input.png)

![output](screenshots/73-trail-print-audit-log-output.png)
<!-- END step:trail-print-audit-log -->

<!-- BEGIN step:trail-held-s34 -->
<a id="step-74"></a>
### Step 74: Trail, 7 of 7: a held claim (S34, work injury, accident not confirmed)

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 68, OpenEMR side.** Result in OmniSyn: [step 75](#step-75) (Screen 4), [step 76](#step-76) (Screen 4), [step 77](#step-77) (Screen 6) and [step 78](#step-78) (Screen 3).

Patient `SYN-P06`, a new visit: choose the scenario S34 in the dropdown and press **Check with OmniSyn**. The answer is the held claim of S34 (work injury, accident not confirmed). **Input:** the sheet as the dropdown left it. **Output:** the answer panel. A BLOCKED claim is not printable, so no printout is made in this step. The scenario and its expected status are those of the S34 step (step 21).

Observed in the capture of 2026-12-25:

- Status `BLOCKED`; the scenario's expected status is `BLOCKED`, matched: yes.
- Claim reference `CLM-2`, Bill 0, settlement total 0, accident reference `WICA-P06-WRIST`. The Check sent claim type `WORK_INJURY` and care setting `OUTPATIENT`.
- A "Print patient cost estimate" button on the panel: no. The module refuses to print a BLOCKED or UNPRICED claim, so nothing is printed in this step.

![input](screenshots/74-trail-held-s34-input.png)

![output](screenshots/74-trail-held-s34-output.png)
<!-- END step:trail-held-s34 -->

<!-- BEGIN step:omnisyn-claims-list -->
<a id="step-75"></a>
### Step 75: The checks of the trail in the claim queue (OmniSyn Screen 4)

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 68, OmniSyn side.** Shows the result of [step 69](#step-69), [step 71](#step-71), [step 72](#step-72) and [step 74](#step-74) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue (read only: nothing is decided, no form is submitted). **Input:** the queue as it opens. **Output:** the queue filtered by Source `OPENEMR`: every distinct claim that the module sent appears here once, with the claim reference that the OpenEMR panel printed, the member token (the patient token), the status, the "Claimable total" (the panel's settlement total) and the "Known total". The three checks of the same sheet (steps 69, 71 and 72) are one claim and one row, because OmniSyn answers the same content with the same claim; the held claim of step 74 is another row. Each is compared with its panel below: the status, the claimable total (with the panel total), the member, the source, and the Known total with the Bill of the panel.

Observed in the capture of 2026-12-25:

| From steps | Claim | Member | Type | Status | Claimable total | Known total | Source | Equals the panel |
|---|---|---|---|---|---|---|---|---|
| 69, 71, 72 | `CLM-1` | SYN-P01 | DAY_SURGERY | CLEARED | 2200 | 2200 | OPENEMR | yes |
| 74 | `CLM-2` | SYN-P06 | WORK_INJURY | BLOCKED | 0 | 0 | OPENEMR | yes |

The Status column of this table gives the status the OmniSyn API answers; the OmniSyn screen shows its own display label for a status (in the screenshot a BLOCKED claim reads "FIX BEFORE SENDING"), so the words on the screen can differ from this column.

Rows on the page filtered by Source `OPENEMR`: 2 (observed); distinct claims of the trail: 2.

![input](screenshots/75-omnisyn-claims-list-input.png)

![output](screenshots/75-omnisyn-claims-list-output.png)
<!-- END step:omnisyn-claims-list -->

<!-- BEGIN step:omnisyn-claim-detail-held -->
<a id="step-76"></a>
### Step 76: The held claim of S34 on its own page (OmniSyn Screen 4, read only)

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 68, OmniSyn side.** Shows the result of [step 74](#step-74) (OpenEMR).

OmniSyn web app, Screen 4, the page of one claim (read only: the decision form of this page is never used). **Input:** the top of the page of the held claim of step 74. **Output:** the part of the page that lists the decisions still owed: a task to confirm the accident, pending, for the accident reference of the scenario. Exactly one such task is pending on the claim: the one the Check of step 74 created (the capture reports a PROBLEM otherwise; the count is listed below as observed).

Observed in the capture of 2026-12-25:

- Claim `CLM-2`, source `OPENEMR`, status `BLOCKED` (the API status; the OmniSyn screen shows its own display label for a status, for example "FIX BEFORE SENDING" for BLOCKED); accident `WICA-P06-WRIST`, status now `UNCONFIRMED`; a decision recorded on the claim: no.
- Task `HITL-20261226-0001`, type `CONFIRM_ACCIDENT`, state `PENDING`.
- Pending `CONFIRM_ACCIDENT` tasks on the held claim (observed): 1. Exactly one pending `CONFIRM_ACCIDENT` task is on the claim: the task the Check of step 74 created, `HITL-20261226-0001`.
- The task is listed under "What a human still owns" on the page: yes.

![input](screenshots/76-omnisyn-claim-detail-held-input.png)

![output](screenshots/76-omnisyn-claim-detail-held-output.png)
<!-- END step:omnisyn-claim-detail-held -->

<!-- BEGIN step:omnisyn-queue-held -->
<a id="step-77"></a>
### Step 77: The task of the held claim in the work queue (OmniSyn Screen 6, read only)

**System:** OmniSyn back-office, Screen 6 (Human-in-the-Loop Work Queue).

**Pair 68, OmniSyn side.** Shows the result of [step 74](#step-74) (OpenEMR).

OmniSyn web app, Screen 6, the work queue (read only: no decision is given here; the decisions of this walkthrough are those of group G). **Input:** the pending queue. **Output:** the task of the held claim of step 74, selected to show its evidence. Its task reference is the one the claim page shows.

Observed in the capture of 2026-12-25:

- Accident `WICA-P06-WRIST`: task `HITL-20261226-0001` (the task created by the check of step 74), type `CONFIRM_ACCIDENT`, patient `SYN-P06`, accident status `UNCONFIRMED`. It is the task of the held claim on Screen 4: yes.
- Pending tasks per patient of the trail: SYN-P01 0, SYN-P06 1.
- Decisions sent by the capture so far: 0. The task was selected to show its evidence; the decision form was not used.

![input](screenshots/77-omnisyn-queue-held-input.png)

![output](screenshots/77-omnisyn-queue-held-output.png)
<!-- END step:omnisyn-queue-held -->

<!-- BEGIN step:omnisyn-audit-validations -->
<a id="step-78"></a>
### Step 78: The validation rows of the trail in the audit trail (OmniSyn Screen 3)

**System:** OmniSyn back-office, Screen 3 (Governance and Audit Trail).

**Pair 68, OmniSyn side.** Shows the result of [step 69](#step-69), [step 71](#step-71), [step 72](#step-72) and [step 74](#step-74) (OpenEMR).

OmniSyn web app, Screen 3, the audit trail (read only). **Input:** the top of the page, with the chain status. **Output:** the audit table filtered by the action `VALIDATED`: one row for each distinct claim of the trail (three checks of the same content are one audit row, not three), with the patient token, the validation result, the actor (a check that came through an integration shows the clinic user and role; the integration id is hidden) and the "Split" column, which holds the settlement total. The same rows give the status and total that the panels showed.

Observed in the capture of 2026-12-25:

- Chain status: Chain intact.
- Rows of the Access log read: 25, of which 0 name a claim of the trail (reported, not asserted).
- e-LOG desk before the first and after the last check of the trail: pending requests "0" and "0", episode rows 0 and 0; unchanged: yes.
- Decisions or other writes sent to OmniSyn by group K: decisions 0, other writes 0.

| From steps | Claim | Patient | Action | Validation result | Split (total) | Came through an integration | Actor | Row found |
|---|---|---|---|---|---|---|---|---|
| 69, 71, 72 | `CLM-1` | SYN-P01 | VALIDATED | CLEARED | 2200 | yes | clinic user 5, acting through the OpenEMR integration (the integration id is hidden) | yes |
| 74 | `CLM-2` | SYN-P06 | VALIDATED | BLOCKED | 0 | yes | clinic user 5, acting through the OpenEMR integration (the integration id is hidden) | yes |

![input](screenshots/78-omnisyn-audit-validations-input.png)

![output](screenshots/78-omnisyn-audit-validations-output.png)
<!-- END step:omnisyn-audit-validations -->

## F. Admin (isolated stack only)

Needs the `admin` login of the throwaway stack (documented default, see "Credentials review"). Run last, because "Reset demo" deletes and re-creates the demo patients. If no admin login is available, group F is not captured: the capture script refuses to start it and says so.

<!-- BEGIN step:settings -->
<a id="step-35"></a>
### Step 35: Settings page (key field is write only)

**System:** OpenEMR admin (logged in as `admin`).

**Pair 35, OpenEMR only.** These are pages of the OpenEMR admin; no OmniSyn screen of this walkthrough shows their result.

Log in as `admin` and open the module's settings page (Administration, Modules, Manage Modules, the OmniSyn "Configure" button). The input screenshot is the top of the page, the output screenshot the bottom. The Base URL and Integration id fields are hidden in the pictures. The **Integration key** field is empty and write only: the text under it says "A key is set. Leave blank to keep it." The role mapping table, the TOSP code type (`CPT4`), the residency field and the "Reset demo" section are on the page.

Observed in the capture of 2026-12-25: the Integration key field is empty; Base URL and Integration id hidden.

![input](screenshots/35-settings-page-input.png)

![output](screenshots/35-settings-page-output.png)
<!-- END step:settings -->

<!-- BEGIN step:test-connection -->
<a id="step-36"></a>
### Step 36: Test connection

**System:** OpenEMR admin (logged in as `admin`).

**Pair 35, OpenEMR only.** These are pages of the OpenEMR admin; no OmniSyn screen of this walkthrough shows their result.

Press **Test connection** (it is enabled while the module is switched on). The page asks OmniSyn through the module and shows the result next to the button: a success text, or "Could not reach OmniSyn" with a reason code. The admin's own ACL group must map to a role (the demo role map maps `Administrators` to CLINIC_DOCTOR), otherwise no request is sent. The input screenshot shows the buttons with nothing next to Test connection; the output screenshot shows the result text.

Observed in the capture of 2026-12-25: Test connection succeeded: "Connected to OmniSyn"

![input](screenshots/36-test-connection-input.png)

![output](screenshots/36-test-connection-output.png)
<!-- END step:test-connection -->

<!-- BEGIN step:replay-late-1 -->
<a id="step-37"></a>
### Step 37: REPLAY part 1: OmniSyn unreachable, the check is skipped and queued

**System:** OpenEMR admin (logged in as `admin`).

**Pair 37, OpenEMR side.** Result in OmniSyn: [step 39](#step-39) (Screen 3).

Captured as `admin`, because changing the Base URL is admin-only setup; the fee sheet is opened in a second browser session so that the settings session stays valid. On the settings page set the Base URL to a closed local port (`http://localhost:1`, accepted because http is allowed for localhost), leave the key field empty and press Save. Then open a fee sheet for `SYN-P01`, add the CPT4 line `SA710B` (band 1B), fill the panel (care setting `DAY_SURGERY`, gross `2200`) and press **Save**. The OmniSyn check cannot reach the server: the page shows the badge "OmniSyn: not checked" with a reason, the Save goes on (fail open) and the module queues a CHECK_SKIPPED event in its outbox (the settings page counts it under "Events waiting to be recorded"). The input screenshot is the filled fee sheet, the output screenshot is the page after Save (the capture stops the page from leaving so the badge stays visible).

Expected: the badge "OmniSyn: not checked" with a reason, and the Save goes on (fail open); the module queues the skipped check.

Observed in the capture of 2026-12-25: `skipped`; the Save button was pressed and the submit was not blocked. The badge status word `skipped` stands for "not checked". The settings page showed "Events waiting to be recorded: 1" (page reloaded before the reading). Outbox rows (SQL, counts only): waiting 1, delivered 0, failed 0.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| CPT4 | `SA710B` | [1B] BREAST, VARIOUS LESIONS, TRUCUT BIOPSY, ULTRASOUND GUIDED OR STEREOTACTIC (SINGLE) | 2200 |

![input](screenshots/37-replay-late-delivery-1-input.png)

![output](screenshots/37-replay-late-delivery-1-output.png)

**Printout after Save.** Not captured for this step: OmniSyn is unreachable on purpose, so the check is skipped and queued: the panel is the "not checked" badge and offers no Print button.
<!-- END step:replay-late-1 -->

<!-- BEGIN step:replay-late-2 -->
<a id="step-38"></a>
### Step 38: REPLAY part 2: base URL restored, the queued check is delivered late

**System:** OpenEMR admin (logged in as `admin`).

**Pair 37, OpenEMR side.** Result in OmniSyn: [step 39](#step-39) (Screen 3).

Put the original Base URL back on the settings page (the input screenshot shows the saved settings, Base URL hidden). The queued event is sent later by the module's outbox retry, a background service of OpenEMR (`OmniSynOutbox`, `execute_interval` 5 minutes). The service runs only when that interval is due, so a row stays queued after its own `next_attempt_at` has passed. The capture waits 420 s, reloads the settings page (the output screenshot is taken from the reloaded page) and presses Test connection.

What the retry sends: the stored CHECK_SKIPPED event (encounter reference, reason, `occurred_at`, the same Idempotency-Key, actor and facility token). It carries no patient identity and no fee-sheet lines. A same-key replay of the original check, which resends the check itself, is Not performed (module has no such call).

Recorded in this capture (the outbox counts are SQL counts hand-recorded by `record-outbox.mjs`, not produced by the page): before the restore the outbox held 1 waiting event (step 37); after the wait it held 0 waiting and 1 delivered, 0 failed (see the observed line below). The row stays in the table, marked recorded, until Reset demo deletes it. The settings page counts only unrecorded rows, so after the delivery it reads "Events waiting to be recorded: 0". This capture does not record which trigger of the background service ran the delivery (the in-app browser poller or a cron-style call); the delivery is shown only by the counts. After the restore, the circuit breaker may keep the module quiet for its cooldown (60 s by default) after repeated failures.

Observed in the capture of 2026-12-25: after 420 s, Test connection succeeded: "Connected to OmniSyn". The settings page showed "Events waiting to be recorded: 0" (page reloaded before the reading). Outbox rows (SQL, counts only): waiting 0, delivered 1, failed 0.

![input](screenshots/38-replay-late-delivery-2-input.png)

![output](screenshots/38-replay-late-delivery-2-output.png)
<!-- END step:replay-late-2 -->

<!-- BEGIN step:replay-audit -->
<a id="step-39"></a>
### Step 39: REPLAY: the audit trail, only the skipped check (OmniSyn Screen 3)

**System:** OmniSyn back-office, Screen 3 (Governance and Audit Trail).

**Pair 37, OmniSyn side.** Shows the result of [step 37](#step-37) and [step 38](#step-38) (OpenEMR).

In the OmniSyn web app (back-office), open Screen 3, Governance and Audit Trail. The audit list and the list "Checks that did not run" (the encounters the clinic system reported as not checked) are shown, read only. The integration id printed in that list is hidden in the screenshots. This screen shows the original "not checked" entry of step 37 (reason NETWORK_ERROR); it does NOT show the late delivery. The delivery is evidenced by the settings-page count of step 38 and by the hand-recorded SQL counts, not by an OmniSyn screen. The list "Checks that did not run" shows 1 entry in this capture: `ENC-47072ad1...`, NETWORK_ERROR, occurred at 2026-12-25T16:08:17.472Z. Group F does not reset OmniSyn, so on a stack reused from an earlier group F run this list can show older entries too.

Observed in the capture of 2026-12-25:

- Chain status: Chain intact.
- "Checks that did not run" is listed with 1 entry (integration id hidden): the original "not checked" entry, not the late delivery.

![input](screenshots/39-audit-evidence-input.png)

![output](screenshots/39-audit-evidence-output.png)
<!-- END step:replay-audit -->

<!-- BEGIN step:reset-demo -->
<a id="step-40"></a>
### Step 40: Reset demo

**System:** OpenEMR admin (logged in as `admin`).

**Pair 40, OpenEMR only.** This is an action of the OpenEMR admin; no OmniSyn screen of this walkthrough shows its result.

Last step, because it deletes the demo patients with everything recorded for them (visits, billing lines) and creates them again; patient ids may change. On the settings page, scroll to "Reset demo", type the words `RESET DEMO` and press the red **Reset demo** button; confirm the browser question. The result page lists counts only. While you are logged in as a demo user the reset is refused: use `admin`. "Queued events removed N" counts every row of the module's outbox, including rows already marked recorded, so it is not a count of events still waiting. The counts in the output screenshot (in this capture: demo patients deleted 16, rows deleted 310, queued events removed 1, with 49 billing rows among them) are read from the result page and recorded in `observed.json`.

Observed in the capture of 2026-12-25: "Reset demo The demo was reset. Demo patients deleted 16 Rows deleted 310 Demo patients created 16 Demo codes added 0 Queued events removed 1 Patient sync rows removed 16 Patient token overrides removed 16 Demo users created 0 Demo users reset 3 Demo users skipped 0 Role map entries added 0 Users whose groups could not be set 0 Rows deleted per table contact 16 billing 49 clinical_rules_log 136 pat"

![input](screenshots/40-reset-demo-input.png)

![output](screenshots/40-reset-demo-output.png)
<!-- END step:reset-demo -->

## I and J. More scenarios of the dropdown

The Demo scenario dropdown lists scenarios that earlier had no step of their own; each now has one: <!-- BEGIN more-steps -->27 scenarios (steps 41 to 67)<!-- END more-steps -->. They are numbered after step 40, so the numbers and picture names of steps 01 to 40 stay as they were; this section is therefore in README order, not in run order. The capture runs the dated scenarios (S29 and S46, group J, visit dated 2026-11-27) right after group H and before group A, and the others (group I) after group B and before group C, because S11 and then S09 must come before S10 and S25 of group C (the CDMP balances of `SYN-P03`). Every step is filled through the dropdown of the patient's own fee sheet (the dropdown lists only the scenarios of that patient), then **Check with OmniSyn** is pressed; the system is the OpenEMR module, logged in as `demo_clerk`.

<!-- BEGIN step:S04 -->
<a id="step-41"></a>
### Step 41: S04: surgical band 4A, employer pays first

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 41, OpenEMR side.** Result in OmniSyn: [step 103](#step-103) (Screen 4).

Patient `SYN-P01`. Chosen in the Demo scenario dropdown: "S04: surgical band 4A, employer pays first". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: CPT4 `SA705B` (TOSP band 4A), a TOSP procedure. Panel: Claim type `DAY_SURGERY`, Care setting `DAY_SURGERY`, Gross SGD `5500`. Press **Check with OmniSyn**.

Expected (class R): `CLEARED`. Source of the expectation: engine fixture scenarios_43.json, expect.s (the same status in docs/evidence/clerk-parity-live-2026-12-14.json, expected.s); the README table "Workbook v12 versus the engine fixture" names it too.

The workbook text of S04 is "CORRECTED"; the engine fixture, and so this step, expects `CLEARED` (see "Workbook v12 versus the engine fixture").

Observed in the capture of 2026-12-25: `CLEARED`.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| CPT4 | `SA705B` | [4A] BREAST, LUMP (REMOVAL) WITH PARENCHYMAL FLAP CLOSURE (UNILATERAL) | 5500 |

The bill (the printout) shows the patient token `SYN-P01` in the box "Patient token"; the insurer finds the claim by it (step 103).

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 103.

![input](screenshots/41-s04-band-4a-employer-pays-input.png)

![output](screenshots/41-s04-band-4a-employer-pays-output.png)

**Printout after Save.** The same scenario was saved on a fresh visit, the visit was reopened (saved-sheet toolbar), Check was pressed again and then "Print patient cost estimate": the printout lists 1 saved fee sheet item(s), its total `S$5500` equals the Bill of the panel (Yes), and no total-only confirm box appeared. The picture is the HTML of the module's print answer re-rendered in a browser page, because the real printout goes to the printer dialog.

![printout](screenshots/41-s04-band-4a-employer-pays-printout.png)
<!-- END step:S04 -->

<!-- BEGIN step:claim-s04 -->
<a id="step-103"></a>
### Step 103: S04: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), straight through, settlement instructed by OmniSyn

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 41, OmniSyn side.** Shows the result of [step 41](#step-41) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S04 (step 41). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the printout of step 41 (the bill); the token narrows the list to the claims of the patient, and the claim of S04 is picked among them by the estimate number printed on the bill (the claim reference of the row). The claim is CLEARED and, by the limit of its claim type and the open tasks, expected to go straight through: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use); OmniSyn proposes an outcome, routes the claim without an assessor and instructs settlement itself. No decision is given. **Output:** the page of the claim in the state SETTLEMENT_INSTRUCTED, framed on the "Lifecycle" card (events FINALISED, PROPOSED and SETTLEMENT_INSTRUCTED, the last one by the system) with the settlement instruction below it. The stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P01`, read from the printout of step 41 (the bill). The claim `CLM-9` (reference from the result panel) is row 11 of 15 on the page (15 claims matched).
- The claim page shows member `SYN-P01`, type `DAY_SURGERY`, source `OPENEMR`, status `CLEARED` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 5500 and known total 5500. The panel of step 41 showed status `CLEARED`, settlement total 5500 and Bill 5500; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `CLEARED`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `PAY` and routed it `STRAIGHT_THROUGH`: "Clean claim within the straight-through limit: no assessor needed". The stamp is `AUD-20261226-000130`. OmniSyn instructed settlement itself: template `SI-01`, instructed amount 5475.
- The claim page ends in the state `SETTLEMENT_INSTRUCTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), SETTLEMENT_INSTRUCTED (omnisyn, SYSTEM). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `CLEARED` before and `CLEARED` after; the accident status was `none` before and `none` after.
- Requests sent by this step: finalise 1, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/103-omnisyn-claim-s04-band-4a-employer-pays-input.png)

![output](screenshots/103-omnisyn-claim-s04-band-4a-employer-pays-output.png)
<!-- END step:claim-s04 -->

<!-- BEGIN step:S05 -->
<a id="step-42"></a>
### Step 42: S05: band 3A inpatient stay is clean (claim type DAY_SURGERY as a stand-in)

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 42, OpenEMR side.** Result in OmniSyn: [step 104](#step-104) (Screen 4).

Patient `SYN-P01`. Chosen in the Demo scenario dropdown: "S05: band 3A inpatient stay is clean (claim type DAY_SURGERY as a stand-in)". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: CPT4 `SA701B` (TOSP band 3A), a TOSP procedure. Panel: Claim type `DAY_SURGERY`, Care setting `INPATIENT`, Gross SGD `6800`. Press **Check with OmniSyn**.

Expected (class R): `CLEARED`. Source of the expectation: engine fixture scenarios_43.json, expect.s (the same status in docs/evidence/clerk-parity-live-2026-12-14.json, expected.s); the README table "Workbook v12 versus the engine fixture" names it too.

The workbook text of S05 is "Intercepted (Setting Alert)"; the engine fixture expects `CLEARED`. The claim type `DAY_SURGERY` with the care setting `INPATIENT` is a stand-in: the fixture has no claim type for this scenario.

Observed in the capture of 2026-12-25: `CLEARED`.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| CPT4 | `SA701B` | [3A] BREAST, DUCTAL LESIONS, MICRODOCHECTOMY (BILATERAL) | 6800 |

The bill (the printout) shows the patient token `SYN-P01` in the box "Patient token"; the insurer finds the claim by it (step 104).

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 104.

![input](screenshots/42-s05-band-3a-inpatient-clean-input.png)

![output](screenshots/42-s05-band-3a-inpatient-clean-output.png)

**Printout after Save.** The same scenario was saved on a fresh visit, the visit was reopened (saved-sheet toolbar), Check was pressed again and then "Print patient cost estimate": the printout lists 1 saved fee sheet item(s), its total `S$6800` equals the Bill of the panel (Yes), and no total-only confirm box appeared. The picture is the HTML of the module's print answer re-rendered in a browser page, because the real printout goes to the printer dialog.

![printout](screenshots/42-s05-band-3a-inpatient-clean-printout.png)
<!-- END step:S05 -->

<!-- BEGIN step:claim-s05 -->
<a id="step-104"></a>
### Step 104: S05: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), straight through, settlement instructed by OmniSyn

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 42, OmniSyn side.** Shows the result of [step 42](#step-42) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S05 (step 42). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the printout of step 42 (the bill); the token narrows the list to the claims of the patient, and the claim of S05 is picked among them by the estimate number printed on the bill (the claim reference of the row). The claim is CLEARED and, by the limit of its claim type and the open tasks, expected to go straight through: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use); OmniSyn proposes an outcome, routes the claim without an assessor and instructs settlement itself. No decision is given. **Output:** the page of the claim in the state SETTLEMENT_INSTRUCTED, framed on the "Lifecycle" card (events FINALISED, PROPOSED and SETTLEMENT_INSTRUCTED, the last one by the system) with the settlement instruction below it. The stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P01`, read from the printout of step 42 (the bill). The claim `CLM-10` (reference from the result panel) is row 10 of 15 on the page (15 claims matched).
- The claim page shows member `SYN-P01`, type `DAY_SURGERY`, source `OPENEMR`, status `CLEARED` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 6800 and known total 6800. The panel of step 42 showed status `CLEARED`, settlement total 6800 and Bill 6800; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `CLEARED`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `PAY` and routed it `STRAIGHT_THROUGH`: "Clean claim within the straight-through limit: no assessor needed". The stamp is `AUD-20261226-000133`. OmniSyn instructed settlement itself: template `SI-01`, instructed amount 6710.
- The claim page ends in the state `SETTLEMENT_INSTRUCTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), SETTLEMENT_INSTRUCTED (omnisyn, SYSTEM). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `CLEARED` before and `CLEARED` after; the accident status was `none` before and `none` after.
- Requests sent by this step: finalise 1, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/104-omnisyn-claim-s05-band-3a-inpatient-clean-input.png)

![output](screenshots/104-omnisyn-claim-s05-band-3a-inpatient-clean-output.png)
<!-- END step:claim-s05 -->

<!-- BEGIN step:S06 -->
<a id="step-43"></a>
### Step 43: S06: panel specialist, employer pays first

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 43, OpenEMR side.** Result in OmniSyn: [step 105](#step-105) (Screen 4).

Patient `SYN-P01`. Chosen in the Demo scenario dropdown: "S06: panel specialist, employer pays first". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: CPT4 `SA705B` (TOSP band 4A), a TOSP procedure. Panel: Claim type `DAY_SURGERY`, Care setting `DAY_SURGERY`, Gross SGD `8900`. "More OmniSyn fields": Panel specialist = `Yes`. Press **Check with OmniSyn**.

Expected (class R): `CLEARED`. Source of the expectation: engine fixture scenarios_43.json, expect.s (the same status in docs/evidence/clerk-parity-live-2026-12-14.json, expected.s); the README table "Workbook v12 versus the engine fixture" names it too.

The workbook text of S06 is "Settlement Gate"; the engine fixture expects `CLEARED`.

Observed in the capture of 2026-12-25: `CLEARED`.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| CPT4 | `SA705B` | [4A] BREAST, LUMP (REMOVAL) WITH PARENCHYMAL FLAP CLOSURE (UNILATERAL) | 8900 |

The bill (the printout) shows the patient token `SYN-P01` in the box "Patient token"; the insurer finds the claim by it (step 105).

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 105.

![input](screenshots/43-s06-panel-specialist-input.png)

![output](screenshots/43-s06-panel-specialist-output.png)

**Printout after Save.** The same scenario was saved on a fresh visit, the visit was reopened (saved-sheet toolbar), Check was pressed again and then "Print patient cost estimate": the printout lists 1 saved fee sheet item(s), its total `S$8900` equals the Bill of the panel (Yes), and no total-only confirm box appeared. The picture is the HTML of the module's print answer re-rendered in a browser page, because the real printout goes to the printer dialog.

![printout](screenshots/43-s06-panel-specialist-printout.png)
<!-- END step:S06 -->

<!-- BEGIN step:claim-s06 -->
<a id="step-105"></a>
### Step 105: S06: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), straight through, settlement instructed by OmniSyn

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 43, OmniSyn side.** Shows the result of [step 43](#step-43) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S06 (step 43). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the printout of step 43 (the bill); the token narrows the list to the claims of the patient, and the claim of S06 is picked among them by the estimate number printed on the bill (the claim reference of the row). The claim is CLEARED and, by the limit of its claim type and the open tasks, expected to go straight through: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use); OmniSyn proposes an outcome, routes the claim without an assessor and instructs settlement itself. No decision is given. **Output:** the page of the claim in the state SETTLEMENT_INSTRUCTED, framed on the "Lifecycle" card (events FINALISED, PROPOSED and SETTLEMENT_INSTRUCTED, the last one by the system) with the settlement instruction below it. The stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P01`, read from the printout of step 43 (the bill). The claim `CLM-11` (reference from the result panel) is row 9 of 15 on the page (15 claims matched).
- The claim page shows member `SYN-P01`, type `DAY_SURGERY`, source `OPENEMR`, status `CLEARED` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 8900 and known total 8900. The panel of step 43 showed status `CLEARED`, settlement total 8900 and Bill 8900; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `CLEARED`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `PAY` and routed it `STRAIGHT_THROUGH`: "Clean claim within the straight-through limit: no assessor needed". The stamp is `AUD-20261226-000136`. OmniSyn instructed settlement itself: template `SI-01`, instructed amount 8705.
- The claim page ends in the state `SETTLEMENT_INSTRUCTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), SETTLEMENT_INSTRUCTED (omnisyn, SYSTEM). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `CLEARED` before and `CLEARED` after; the accident status was `none` before and `none` after.
- Requests sent by this step: finalise 1, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/105-omnisyn-claim-s06-panel-specialist-input.png)

![output](screenshots/105-omnisyn-claim-s06-panel-specialist-output.png)
<!-- END step:claim-s06 -->

<!-- BEGIN step:S07 -->
<a id="step-44"></a>
### Step 44: S07: superficial excision ranks MSP (ERR-05)

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 44, OpenEMR side.** Result in OmniSyn: [step 106](#step-106) (Screen 4).

Patient `SYN-P01`. Chosen in the Demo scenario dropdown: "S07: superficial excision ranks MSP (ERR-05)". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: CPT4 `OSD-MSP-SKIN` (TOSP band MSP), a TOSP procedure. Panel: Claim type `DAY_SURGERY`, Care setting `DAY_SURGERY`, Gross SGD `1100`. Press **Check with OmniSyn**.

Expected (class R): `ADVISORY`, error codes ERR-05. Source of the expectation: engine fixture scenarios_43.json, expect.s (the same status in docs/evidence/clerk-parity-live-2026-12-14.json, expected.s).

`OSD-MSP-SKIN` is a seeded demo code of the band `MSP`.

Observed in the capture of 2026-12-25: `ADVISORY`, error codes ERR-05.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| CPT4 | `OSD-MSP-SKIN` | [MSP] SKIN, SUPERFICIAL LUMP, SIMPLE EXCISION (MINOR SURGICAL PROCEDURE, NON-CLAIMABLE) - OMNISYN DEMO CODE | 1100 |

The bill (the printout) shows the patient token `SYN-P01` in the box "Patient token"; the insurer finds the claim by it (step 106).

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 106.

![input](screenshots/44-s07-superficial-excision-msp-input.png)

![output](screenshots/44-s07-superficial-excision-msp-output.png)

**Printout after Save.** The same scenario was saved on a fresh visit, the visit was reopened (saved-sheet toolbar), Check was pressed again and then "Print patient cost estimate": the printout lists 1 saved fee sheet item(s), its total `S$1100` equals the Bill of the panel (Yes), and no total-only confirm box appeared. The picture is the HTML of the module's print answer re-rendered in a browser page, because the real printout goes to the printer dialog.

![printout](screenshots/44-s07-superficial-excision-msp-printout.png)
<!-- END step:S07 -->

<!-- BEGIN step:claim-s07 -->
<a id="step-106"></a>
### Step 106: S07: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), straight through, settlement instructed by OmniSyn

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 44, OmniSyn side.** Shows the result of [step 44](#step-44) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S07 (step 44). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the printout of step 44 (the bill); the token narrows the list to the claims of the patient, and the claim of S07 is picked among them by the estimate number printed on the bill (the claim reference of the row). The claim is ADVISORY and, by the limit of its claim type and the open tasks, expected to go straight through: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use); OmniSyn proposes an outcome, routes the claim without an assessor and instructs settlement itself. No decision is given. **Output:** the page of the claim in the state SETTLEMENT_INSTRUCTED, framed on the "Lifecycle" card (events FINALISED, PROPOSED and SETTLEMENT_INSTRUCTED, the last one by the system) with the settlement instruction below it. The stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P01`, read from the printout of step 44 (the bill). The claim `CLM-12` (reference from the result panel) is row 8 of 15 on the page (15 claims matched).
- The claim page shows member `SYN-P01`, type `DAY_SURGERY`, source `OPENEMR`, status `ADVISORY` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 1100 and known total 1100. The panel of step 44 showed status `ADVISORY`, settlement total 1100 and Bill 1100; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `ADVISORY`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `ADJUST` and routed it `STRAIGHT_THROUGH`: "Clean claim within the straight-through limit: no assessor needed". The stamp is `AUD-20261226-000139`. OmniSyn instructed settlement itself: template `SI-01`, instructed amount 1100.
- The claim page ends in the state `SETTLEMENT_INSTRUCTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), SETTLEMENT_INSTRUCTED (omnisyn, SYSTEM). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `ADVISORY` before and `ADVISORY` after; the accident status was `none` before and `none` after.
- Requests sent by this step: finalise 1, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/106-omnisyn-claim-s07-superficial-excision-msp-input.png)

![output](screenshots/106-omnisyn-claim-s07-superficial-excision-msp-output.png)
<!-- END step:claim-s07 -->

<!-- BEGIN step:S11 -->
<a id="step-45"></a>
### Step 45: S11: CDMP complex with lab, MediSave used up

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 45, OpenEMR side.** Result in OmniSyn: [step 107](#step-107) (Screen 4).

Patient `SYN-P03`. Chosen in the Demo scenario dropdown: "S11: CDMP complex with lab, MediSave used up". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet lines: HCPCS `OS-CDMP-CX`, an OmniSyn service line; HCPCS `OS-LAB-CHR`, an OmniSyn service line. Panel: Claim type `CDMP`, Care setting `OUTPATIENT`, Gross SGD `420`. "More OmniSyn fields": Scheme = `CDMP`, CDMP chronicity = `COMPLEX`. Press **Check with OmniSyn**.

Expected (class R): `ADVISORY`. Source of the expectation: engine fixture scenarios_43.json, expect.s (the same status in docs/evidence/clerk-parity-live-2026-12-14.json, expected.s).

Captured before S09 (step 46), S10 (step 12) and S25 (step 14), on purpose: each of them draws on the CDMP balances of `SYN-P03` (see "Order and usage"). The gross 420 is the sum of the two lines (135 + 285).

The panel printed ERR-11 in this capture's observed text (see the observed line). The engine fixture lists no error code for S11 and the recorded run of 2026-12-14 lists none either (it answered `CLEARED`), so the expected codes stay empty: this is a gap of the fixture, not a difference of this capture.

Observed in the capture of 2026-12-25: `ADVISORY`, error codes ERR-11.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| HCPCS | `OS-CDMP-CX` | Chronic disease consultation - complex / multiple conditions (CDMP) | 135 |
| HCPCS | `OS-LAB-CHR` | Chronic disease monitoring labs (HbA1c, lipids, renal panel) | 285 |

The bill (the printout) shows the patient token `SYN-P03` in the box "Patient token"; the insurer finds the claim by it (step 107).

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 107.

![input](screenshots/45-s11-cdmp-complex-lab-input.png)

![output](screenshots/45-s11-cdmp-complex-lab-output.png)

**Printout after Save.** The same scenario was saved on a fresh visit, the visit was reopened (saved-sheet toolbar), Check was pressed again and then "Print patient cost estimate": the printout lists 2 saved fee sheet item(s), its total `S$420` equals the Bill of the panel (Yes), and no total-only confirm box appeared. The picture is the HTML of the module's print answer re-rendered in a browser page, because the real printout goes to the printer dialog.

![printout](screenshots/45-s11-cdmp-complex-lab-printout.png)
<!-- END step:S11 -->

<!-- BEGIN step:claim-s11 -->
<a id="step-107"></a>
### Step 107: S11: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), straight through, settlement instructed by OmniSyn

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 45, OmniSyn side.** Shows the result of [step 45](#step-45) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S11 (step 45). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the printout of step 45 (the bill); the token narrows the list to the claims of the patient, and the claim of S11 is picked among them by the estimate number printed on the bill (the claim reference of the row). The claim is ADVISORY and, by the limit of its claim type and the open tasks, expected to go straight through: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use); OmniSyn proposes an outcome, routes the claim without an assessor and instructs settlement itself. No decision is given. **Output:** the page of the claim in the state SETTLEMENT_INSTRUCTED, framed on the "Lifecycle" card (events FINALISED, PROPOSED and SETTLEMENT_INSTRUCTED, the last one by the system) with the settlement instruction below it. The stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P03`, read from the printout of step 45 (the bill). The claim `CLM-13` (reference from the result panel) is row 6 of 6 on the page (6 claims matched).
- The claim page shows member `SYN-P03`, type `CDMP`, source `OPENEMR`, status `ADVISORY` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 420 and known total 420. The panel of step 45 showed status `ADVISORY`, settlement total 420 and Bill 420; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `ADVISORY`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `ADJUST` and routed it `STRAIGHT_THROUGH`: "Clean claim within the straight-through limit: no assessor needed". The stamp is `AUD-20261226-000142`. OmniSyn instructed settlement itself: template `SI-03`, instructed amount 0.
- The claim page ends in the state `SETTLEMENT_INSTRUCTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), SETTLEMENT_INSTRUCTED (omnisyn, SYSTEM). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `ADVISORY` before and `ADVISORY` after; the accident status was `none` before and `none` after.
- Requests sent by this step: finalise 1, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/107-omnisyn-claim-s11-cdmp-complex-lab-input.png)

![output](screenshots/107-omnisyn-claim-s11-cdmp-complex-lab-output.png)
<!-- END step:claim-s11 -->

<!-- BEGIN step:S09 -->
<a id="step-46"></a>
### Step 46: S09: CDMP complex chronicity, CHAS plus MediSave

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 46, OpenEMR side.** Result in OmniSyn: [step 108](#step-108) (Screen 4).

Patient `SYN-P03`. Chosen in the Demo scenario dropdown: "S09: CDMP complex chronicity, CHAS plus MediSave". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: HCPCS `OS-CDMP-CX`, an OmniSyn service line. Panel: Claim type `CDMP`, Care setting `OUTPATIENT`, Gross SGD `135`. "More OmniSyn fields": Scheme = `CDMP`, CDMP chronicity = `COMPLEX`. Press **Check with OmniSyn**.

Expected (class R): `CLEARED`. Source of the expectation: engine fixture scenarios_43.json, expect.s (the same status in docs/evidence/clerk-parity-live-2026-12-14.json, expected.s).

Captured after S11 (step 45) on purpose, because of the CDMP balances of `SYN-P03` (see "Order and usage").

Observed in the capture of 2026-12-25: `CLEARED`.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| HCPCS | `OS-CDMP-CX` | Chronic disease consultation - complex / multiple conditions (CDMP) | 135 |

The bill (the printout) shows the patient token `SYN-P03` in the box "Patient token"; the insurer finds the claim by it (step 108).

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 108.

![input](screenshots/46-s09-cdmp-complex-chas-input.png)

![output](screenshots/46-s09-cdmp-complex-chas-output.png)

**Printout after Save.** The same scenario was saved on a fresh visit, the visit was reopened (saved-sheet toolbar), Check was pressed again and then "Print patient cost estimate": the printout lists 1 saved fee sheet item(s), its total `S$135` equals the Bill of the panel (Yes), and no total-only confirm box appeared. The picture is the HTML of the module's print answer re-rendered in a browser page, because the real printout goes to the printer dialog.

![printout](screenshots/46-s09-cdmp-complex-chas-printout.png)
<!-- END step:S09 -->

<!-- BEGIN step:claim-s09 -->
<a id="step-108"></a>
### Step 108: S09: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), straight through, settlement instructed by OmniSyn

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 46, OmniSyn side.** Shows the result of [step 46](#step-46) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S09 (step 46). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the printout of step 46 (the bill); the token narrows the list to the claims of the patient, and the claim of S09 is picked among them by the estimate number printed on the bill (the claim reference of the row). The claim is CLEARED and, by the limit of its claim type and the open tasks, expected to go straight through: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use); OmniSyn proposes an outcome, routes the claim without an assessor and instructs settlement itself. No decision is given. **Output:** the page of the claim in the state SETTLEMENT_INSTRUCTED, framed on the "Lifecycle" card (events FINALISED, PROPOSED and SETTLEMENT_INSTRUCTED, the last one by the system) with the settlement instruction below it. The stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P03`, read from the printout of step 46 (the bill). The claim `CLM-14` (reference from the result panel) is row 5 of 6 on the page (6 claims matched).
- The claim page shows member `SYN-P03`, type `CDMP`, source `OPENEMR`, status `CLEARED` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 135 and known total 135. The panel of step 46 showed status `CLEARED`, settlement total 135 and Bill 135; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `CLEARED`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `PAY` and routed it `STRAIGHT_THROUGH`: "Clean claim within the straight-through limit: no assessor needed". The stamp is `AUD-20261226-000145`. OmniSyn instructed settlement itself: template `SI-03`, instructed amount 0.
- The claim page ends in the state `SETTLEMENT_INSTRUCTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), SETTLEMENT_INSTRUCTED (omnisyn, SYSTEM). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `CLEARED` before and `CLEARED` after; the accident status was `none` before and `none` after.
- Requests sent by this step: finalise 1, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/108-omnisyn-claim-s09-cdmp-complex-chas-input.png)

![output](screenshots/108-omnisyn-claim-s09-cdmp-complex-chas-output.png)
<!-- END step:claim-s09 -->

<!-- BEGIN step:S13 -->
<a id="step-47"></a>
### Step 47: S13: plain X-ray excluded from the scan bucket (ERR-06)

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 47, OpenEMR side.** Result in OmniSyn: [step 109](#step-109) (Screen 4).

Patient `SYN-P02`. Chosen in the Demo scenario dropdown: "S13: plain X-ray excluded from the scan bucket (ERR-06)". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: HCPCS `OS-XR-PLAIN`, an OmniSyn service line. Panel: Claim type `SOC_OUTPATIENT`, Care setting `OUTPATIENT`, Gross SGD `85`. "More OmniSyn fields": Referral source = `POLYCLINIC`, Scan type = `PLAIN_XRAY`. Press **Check with OmniSyn**.

Expected (class R): `ADVISORY`, error codes ERR-06. Source of the expectation: engine fixture scenarios_43.json, expect.s (the same status in docs/evidence/clerk-parity-live-2026-12-14.json, expected.s).

`OS-XR-PLAIN` is a plain X-ray, which the scan bucket excludes (the fixture error code is ERR-06).

Observed in the capture of 2026-12-25: `ADVISORY`, error codes ERR-06.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| HCPCS | `OS-XR-PLAIN` | Plain X-ray - excluded from the outpatient scan bucket | 85 |

The bill (the printout) shows the patient token `SYN-P02` in the box "Patient token"; the insurer finds the claim by it (step 109).

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 109.

![input](screenshots/47-s13-xray-excluded-from-scan-input.png)

![output](screenshots/47-s13-xray-excluded-from-scan-output.png)

**Printout after Save.** The same scenario was saved on a fresh visit, the visit was reopened (saved-sheet toolbar), Check was pressed again and then "Print patient cost estimate": the printout lists 1 saved fee sheet item(s), its total `S$85` equals the Bill of the panel (Yes), and no total-only confirm box appeared. The picture is the HTML of the module's print answer re-rendered in a browser page, because the real printout goes to the printer dialog.

![printout](screenshots/47-s13-xray-excluded-from-scan-printout.png)
<!-- END step:S13 -->

<!-- BEGIN step:claim-s13 -->
<a id="step-109"></a>
### Step 109: S13: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), straight through, settlement instructed by OmniSyn

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 47, OmniSyn side.** Shows the result of [step 47](#step-47) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S13 (step 47). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the printout of step 47 (the bill); the token narrows the list to the claims of the patient, and the claim of S13 is picked among them by the estimate number printed on the bill (the claim reference of the row). The claim is ADVISORY and, by the limit of its claim type and the open tasks, expected to go straight through: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use); OmniSyn proposes an outcome, routes the claim without an assessor and instructs settlement itself. No decision is given. **Output:** the page of the claim in the state SETTLEMENT_INSTRUCTED, framed on the "Lifecycle" card (events FINALISED, PROPOSED and SETTLEMENT_INSTRUCTED, the last one by the system) with the settlement instruction below it. The stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P02`, read from the printout of step 47 (the bill). The claim `CLM-15` (reference from the result panel) is row 1 of 1 on the page (1 claims matched).
- The claim page shows member `SYN-P02`, type `SOC_OUTPATIENT`, source `OPENEMR`, status `ADVISORY` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 85 and known total 85. The panel of step 47 showed status `ADVISORY`, settlement total 85 and Bill 85; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `ADVISORY`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `ADJUST` and routed it `STRAIGHT_THROUGH`: "Clean claim within the straight-through limit: no assessor needed". The stamp is `AUD-20261226-000148`. OmniSyn instructed settlement itself: template `SI-02`, instructed amount 0.
- The claim page ends in the state `SETTLEMENT_INSTRUCTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), SETTLEMENT_INSTRUCTED (omnisyn, SYSTEM). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `ADVISORY` before and `ADVISORY` after; the accident status was `none` before and `none` after.
- Requests sent by this step: finalise 1, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/109-omnisyn-claim-s13-xray-excluded-from-scan-input.png)

![output](screenshots/109-omnisyn-claim-s13-xray-excluded-from-scan-output.png)
<!-- END step:claim-s13 -->

<!-- BEGIN step:S14 -->
<a id="step-48"></a>
### Step 48: S14: specialist follow-up with polyclinic referral

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 48, OpenEMR side.** Result in OmniSyn: [step 110](#step-110) (Screen 4).

Patient `SYN-P04`. Chosen in the Demo scenario dropdown: "S14: specialist follow-up with polyclinic referral". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: HCPCS `OS-SOC-FU`, an OmniSyn service line. Panel: Claim type `SOC_OUTPATIENT`, Care setting `OUTPATIENT`, Gross SGD `240`. "More OmniSyn fields": Referral source = `POLYCLINIC`. Press **Check with OmniSyn**.

Expected (class R): `CLEARED`. Source of the expectation: engine fixture scenarios_43.json, expect.s (the same status in docs/evidence/clerk-parity-live-2026-12-14.json, expected.s).

`SYN-P04` is used again by S15 (step 49) and ERR-15 (step 10).

Observed in the capture of 2026-12-25: `CLEARED`.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| HCPCS | `OS-SOC-FU` | Public SOC - follow-up consultation with medication | 240 |

The bill (the printout) shows the patient token `SYN-P04` in the box "Patient token"; the insurer finds the claim by it (step 110).

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 110.

![input](screenshots/48-s14-specialist-followup-referral-input.png)

![output](screenshots/48-s14-specialist-followup-referral-output.png)

**Printout after Save.** The same scenario was saved on a fresh visit, the visit was reopened (saved-sheet toolbar), Check was pressed again and then "Print patient cost estimate": the printout lists 1 saved fee sheet item(s), its total `S$240` equals the Bill of the panel (Yes), and no total-only confirm box appeared. The picture is the HTML of the module's print answer re-rendered in a browser page, because the real printout goes to the printer dialog.

![printout](screenshots/48-s14-specialist-followup-referral-printout.png)
<!-- END step:S14 -->

<!-- BEGIN step:claim-s14 -->
<a id="step-110"></a>
### Step 110: S14: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), straight through, settlement instructed by OmniSyn

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 48, OmniSyn side.** Shows the result of [step 48](#step-48) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S14 (step 48). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the printout of step 48 (the bill); the token narrows the list to the claims of the patient, and the claim of S14 is picked among them by the estimate number printed on the bill (the claim reference of the row). The claim is CLEARED and, by the limit of its claim type and the open tasks, expected to go straight through: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use); OmniSyn proposes an outcome, routes the claim without an assessor and instructs settlement itself. No decision is given. **Output:** the page of the claim in the state SETTLEMENT_INSTRUCTED, framed on the "Lifecycle" card (events FINALISED, PROPOSED and SETTLEMENT_INSTRUCTED, the last one by the system) with the settlement instruction below it. The stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P04`, read from the printout of step 48 (the bill). The claim `CLM-16` (reference from the result panel) is row 3 of 3 on the page (3 claims matched).
- The claim page shows member `SYN-P04`, type `SOC_OUTPATIENT`, source `OPENEMR`, status `CLEARED` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 240 and known total 240. The panel of step 48 showed status `CLEARED`, settlement total 240 and Bill 240; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `CLEARED`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `PAY` and routed it `STRAIGHT_THROUGH`: "Clean claim within the straight-through limit: no assessor needed". The stamp is `AUD-20261226-000151`. OmniSyn instructed settlement itself: template `SI-02`, instructed amount 0.
- The claim page ends in the state `SETTLEMENT_INSTRUCTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), SETTLEMENT_INSTRUCTED (omnisyn, SYSTEM). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `CLEARED` before and `CLEARED` after; the accident status was `none` before and `none` after.
- Requests sent by this step: finalise 1, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/110-omnisyn-claim-s14-specialist-followup-referral-input.png)

![output](screenshots/110-omnisyn-claim-s14-specialist-followup-referral-output.png)
<!-- END step:claim-s14 -->

<!-- BEGIN step:S15 -->
<a id="step-49"></a>
### Step 49: S15: named doctor voids the subsidy (ERR-36)

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 49, OpenEMR side.** Result in OmniSyn: [step 111](#step-111) (Screen 4).

Patient `SYN-P04`. Chosen in the Demo scenario dropdown: "S15: named doctor voids the subsidy (ERR-36)". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: HCPCS `OS-SOC-NEW`, an OmniSyn service line. Panel: Claim type `SOC_OUTPATIENT`, Care setting `OUTPATIENT`, Gross SGD `210`. "More OmniSyn fields": Referral source = `POLYCLINIC`, Named doctor = `Yes`. Press **Check with OmniSyn**.

Expected (class R): `ADVISORY`, error codes ERR-36. Source of the expectation: engine fixture scenarios_43.json, expect.s (the same status in docs/evidence/clerk-parity-live-2026-12-14.json, expected.s).

The "Named doctor" field is the one of step 10, in another scenario: the fixture expects `ADVISORY` with ERR-36 here and `BLOCKED` with ERR-15 there.

Observed in the capture of 2026-12-25: `ADVISORY`, error codes ERR-36.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| HCPCS | `OS-SOC-NEW` | Public specialist outpatient clinic (SOC) - first consultation | 210 |

The bill (the printout) shows the patient token `SYN-P04` in the box "Patient token"; the insurer finds the claim by it (step 111).

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 111.

![input](screenshots/49-s15-named-doctor-voids-subsidy-input.png)

![output](screenshots/49-s15-named-doctor-voids-subsidy-output.png)

**Printout after Save.** The same scenario was saved on a fresh visit, the visit was reopened (saved-sheet toolbar), Check was pressed again and then "Print patient cost estimate": the printout lists 1 saved fee sheet item(s), its total `S$210` equals the Bill of the panel (Yes), and no total-only confirm box appeared. The picture is the HTML of the module's print answer re-rendered in a browser page, because the real printout goes to the printer dialog.

![printout](screenshots/49-s15-named-doctor-voids-subsidy-printout.png)
<!-- END step:S15 -->

<!-- BEGIN step:claim-s15 -->
<a id="step-111"></a>
### Step 111: S15: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), straight through, settlement instructed by OmniSyn

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 49, OmniSyn side.** Shows the result of [step 49](#step-49) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S15 (step 49). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the printout of step 49 (the bill); the token narrows the list to the claims of the patient, and the claim of S15 is picked among them by the estimate number printed on the bill (the claim reference of the row). The claim is ADVISORY and, by the limit of its claim type and the open tasks, expected to go straight through: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use); OmniSyn proposes an outcome, routes the claim without an assessor and instructs settlement itself. No decision is given. **Output:** the page of the claim in the state SETTLEMENT_INSTRUCTED, framed on the "Lifecycle" card (events FINALISED, PROPOSED and SETTLEMENT_INSTRUCTED, the last one by the system) with the settlement instruction below it. The stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P04`, read from the printout of step 49 (the bill). The claim `CLM-17` (reference from the result panel) is row 2 of 3 on the page (3 claims matched).
- The claim page shows member `SYN-P04`, type `SOC_OUTPATIENT`, source `OPENEMR`, status `ADVISORY` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 210 and known total 210. The panel of step 49 showed status `ADVISORY`, settlement total 210 and Bill 210; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `ADVISORY`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `ADJUST` and routed it `STRAIGHT_THROUGH`: "Clean claim within the straight-through limit: no assessor needed". The stamp is `AUD-20261226-000154`. OmniSyn instructed settlement itself: template `SI-02`, instructed amount 0.
- The claim page ends in the state `SETTLEMENT_INSTRUCTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), SETTLEMENT_INSTRUCTED (omnisyn, SYSTEM). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `ADVISORY` before and `ADVISORY` after; the accident status was `none` before and `none` after.
- Requests sent by this step: finalise 1, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/111-omnisyn-claim-s15-named-doctor-voids-subsidy-input.png)

![output](screenshots/111-omnisyn-claim-s15-named-doctor-voids-subsidy-output.png)
<!-- END step:claim-s15 -->

<!-- BEGIN step:S16 -->
<a id="step-50"></a>
### Step 50: S16: non-CHAS private GP referral (ERR-36)

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 50, OpenEMR side.** Result in OmniSyn: [step 112](#step-112) (Screen 4).

Patient `SYN-P07`. Chosen in the Demo scenario dropdown: "S16: non-CHAS private GP referral (ERR-36)". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: HCPCS `OS-SOC-NEW`, an OmniSyn service line. Panel: Claim type `SOC_OUTPATIENT`, Care setting `OUTPATIENT`, Gross SGD `210`. "More OmniSyn fields": Referral source = `PRIVATE_GP_NON_CHAS`. Press **Check with OmniSyn**.

Expected (class R): `ADVISORY`, error codes ERR-36. Source of the expectation: engine fixture scenarios_43.json, expect.s (the same status in docs/evidence/clerk-parity-live-2026-12-14.json, expected.s).

`SYN-P07` is used again by S27 (step 57).

Observed in the capture of 2026-12-25: `ADVISORY`, error codes ERR-36.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| HCPCS | `OS-SOC-NEW` | Public specialist outpatient clinic (SOC) - first consultation | 210 |

The bill (the printout) shows the patient token `SYN-P07` in the box "Patient token"; the insurer finds the claim by it (step 112).

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 112.

![input](screenshots/50-s16-non-chas-gp-referral-input.png)

![output](screenshots/50-s16-non-chas-gp-referral-output.png)

**Printout after Save.** The same scenario was saved on a fresh visit, the visit was reopened (saved-sheet toolbar), Check was pressed again and then "Print patient cost estimate": the printout lists 1 saved fee sheet item(s), its total `S$210` equals the Bill of the panel (Yes), and no total-only confirm box appeared. The picture is the HTML of the module's print answer re-rendered in a browser page, because the real printout goes to the printer dialog.

![printout](screenshots/50-s16-non-chas-gp-referral-printout.png)
<!-- END step:S16 -->

<!-- BEGIN step:claim-s16 -->
<a id="step-112"></a>
### Step 112: S16: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), straight through, settlement instructed by OmniSyn

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 50, OmniSyn side.** Shows the result of [step 50](#step-50) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S16 (step 50). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the printout of step 50 (the bill); the token narrows the list to the claims of the patient, and the claim of S16 is picked among them by the estimate number printed on the bill (the claim reference of the row). The claim is ADVISORY and, by the limit of its claim type and the open tasks, expected to go straight through: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use); OmniSyn proposes an outcome, routes the claim without an assessor and instructs settlement itself. No decision is given. **Output:** the page of the claim in the state SETTLEMENT_INSTRUCTED, framed on the "Lifecycle" card (events FINALISED, PROPOSED and SETTLEMENT_INSTRUCTED, the last one by the system) with the settlement instruction below it. The stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P07`, read from the printout of step 50 (the bill). The claim `CLM-18` (reference from the result panel) is row 2 of 2 on the page (2 claims matched).
- The claim page shows member `SYN-P07`, type `SOC_OUTPATIENT`, source `OPENEMR`, status `ADVISORY` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 210 and known total 210. The panel of step 50 showed status `ADVISORY`, settlement total 210 and Bill 210; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `ADVISORY`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `ADJUST` and routed it `STRAIGHT_THROUGH`: "Clean claim within the straight-through limit: no assessor needed". The stamp is `AUD-20261226-000157`. OmniSyn instructed settlement itself: template `SI-02`, instructed amount 0.
- The claim page ends in the state `SETTLEMENT_INSTRUCTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), SETTLEMENT_INSTRUCTED (omnisyn, SYSTEM). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `ADVISORY` before and `ADVISORY` after; the accident status was `none` before and `none` after.
- Requests sent by this step: finalise 1, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/112-omnisyn-claim-s16-non-chas-gp-referral-input.png)

![output](screenshots/112-omnisyn-claim-s16-non-chas-gp-referral-output.png)
<!-- END step:claim-s16 -->

<!-- BEGIN step:S17 -->
<a id="step-51"></a>
### Step 51: S17: acute visit with the chronic scheme (ERR-04)

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 51, OpenEMR side.** Result in OmniSyn: [step 113](#step-113) (Screen 4).

Patient `SYN-P08`. Chosen in the Demo scenario dropdown: "S17: acute visit with the chronic scheme (ERR-04)". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: HCPCS `OS-GP-ACUTE`, an OmniSyn service line. Panel: Claim type `ACUTE_GP`, Care setting `OUTPATIENT`, Gross SGD `65`. "More OmniSyn fields": Scheme = `CDMP`. Press **Check with OmniSyn**.

Expected (class R): `ADVISORY`, error codes ERR-04. Source of the expectation: engine fixture scenarios_43.json, expect.s (the same status in docs/evidence/clerk-parity-live-2026-12-14.json, expected.s).

An acute GP visit (claim type `ACUTE_GP`) with the chronic scheme `CDMP` set in "More OmniSyn fields".

Observed in the capture of 2026-12-25: `ADVISORY`, error codes ERR-04.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| HCPCS | `OS-GP-ACUTE` | Acute GP consultation with medication | 65 |

The bill (the printout) shows the patient token `SYN-P08` in the box "Patient token"; the insurer finds the claim by it (step 113).

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 113.

![input](screenshots/51-s17-acute-visit-chronic-scheme-input.png)

![output](screenshots/51-s17-acute-visit-chronic-scheme-output.png)

**Printout after Save.** The same scenario was saved on a fresh visit, the visit was reopened (saved-sheet toolbar), Check was pressed again and then "Print patient cost estimate": the printout lists 1 saved fee sheet item(s), its total `S$65` equals the Bill of the panel (Yes), and no total-only confirm box appeared. The picture is the HTML of the module's print answer re-rendered in a browser page, because the real printout goes to the printer dialog.

![printout](screenshots/51-s17-acute-visit-chronic-scheme-printout.png)
<!-- END step:S17 -->

<!-- BEGIN step:claim-s17 -->
<a id="step-113"></a>
### Step 113: S17: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), straight through, settlement instructed by OmniSyn

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 51, OmniSyn side.** Shows the result of [step 51](#step-51) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S17 (step 51). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the printout of step 51 (the bill); the token narrows the list to the claims of the patient, and the claim of S17 is picked among them by the estimate number printed on the bill (the claim reference of the row). The claim is ADVISORY and, by the limit of its claim type and the open tasks, expected to go straight through: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use); OmniSyn proposes an outcome, routes the claim without an assessor and instructs settlement itself. No decision is given. **Output:** the page of the claim in the state SETTLEMENT_INSTRUCTED, framed on the "Lifecycle" card (events FINALISED, PROPOSED and SETTLEMENT_INSTRUCTED, the last one by the system) with the settlement instruction below it. The stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P08`, read from the printout of step 51 (the bill). The claim `CLM-19` (reference from the result panel) is row 1 of 1 on the page (1 claims matched).
- The claim page shows member `SYN-P08`, type `ACUTE_GP`, source `OPENEMR`, status `ADVISORY` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 65 and known total 65. The panel of step 51 showed status `ADVISORY`, settlement total 65 and Bill 65; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `ADVISORY`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `ADJUST` and routed it `STRAIGHT_THROUGH`: "Clean claim within the straight-through limit: no assessor needed". The stamp is `AUD-20261226-000160`. OmniSyn instructed settlement itself: template `SI-07`, instructed amount 0.
- The claim page ends in the state `SETTLEMENT_INSTRUCTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), SETTLEMENT_INSTRUCTED (omnisyn, SYSTEM). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `ADVISORY` before and `ADVISORY` after; the accident status was `none` before and `none` after.
- Requests sent by this step: finalise 1, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/113-omnisyn-claim-s17-acute-visit-chronic-scheme-input.png)

![output](screenshots/113-omnisyn-claim-s17-acute-visit-chronic-scheme-output.png)
<!-- END step:claim-s17 -->

<!-- BEGIN step:S19 -->
<a id="step-52"></a>
### Step 52: S19: personal accident inside the 72 hour window

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 52, OpenEMR side.** Result in OmniSyn: [step 114](#step-114) (Screen 4).

Patient `SYN-P01`. Chosen in the Demo scenario dropdown: "S19: personal accident inside the 72 hour window". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: HCPCS `OS-ACC-CONS`, an OmniSyn service line. Panel: Claim type `PERSONAL_ACCIDENT`, Care setting `OUTPATIENT`, Gross SGD `480`. "More OmniSyn fields": Accident flag = `NON_WORKPLACE`, Days since accident = `1`. Press **Check with OmniSyn**.

Expected (class R): `CLEARED`. Source of the expectation: engine fixture scenarios_43.json, expect.s (the same status in docs/evidence/clerk-parity-live-2026-12-14.json, expected.s).

The shared accident policy of `SYN-P01` (S19, S20 and S44 to S48 in "Order and usage") can make an answer depend on the order. S44 (step 16) is captured earlier than S19, in group H, because its visit is dated.

Observed in the capture of 2026-12-25: `CLEARED`.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| HCPCS | `OS-ACC-CONS` | Accident consultation (A&E / GP / specialist) | 480 |

The bill (the printout) shows the patient token `SYN-P01` in the box "Patient token"; the insurer finds the claim by it (step 114).

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 114.

![input](screenshots/52-s19-accident-72h-window-input.png)

![output](screenshots/52-s19-accident-72h-window-output.png)

**Printout after Save.** The same scenario was saved on a fresh visit, the visit was reopened (saved-sheet toolbar), Check was pressed again and then "Print patient cost estimate": the printout lists 1 saved fee sheet item(s), its total `S$480` equals the Bill of the panel (Yes), and no total-only confirm box appeared. The picture is the HTML of the module's print answer re-rendered in a browser page, because the real printout goes to the printer dialog.

![printout](screenshots/52-s19-accident-72h-window-printout.png)
<!-- END step:S19 -->

<!-- BEGIN step:claim-s19 -->
<a id="step-114"></a>
### Step 114: S19: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), straight through, settlement instructed by OmniSyn

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 52, OmniSyn side.** Shows the result of [step 52](#step-52) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S19 (step 52). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the printout of step 52 (the bill); the token narrows the list to the claims of the patient, and the claim of S19 is picked among them by the estimate number printed on the bill (the claim reference of the row). The claim is CLEARED and, by the limit of its claim type and the open tasks, expected to go straight through: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use); OmniSyn proposes an outcome, routes the claim without an assessor and instructs settlement itself. No decision is given. **Output:** the page of the claim in the state SETTLEMENT_INSTRUCTED, framed on the "Lifecycle" card (events FINALISED, PROPOSED and SETTLEMENT_INSTRUCTED, the last one by the system) with the settlement instruction below it. The stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P01`, read from the printout of step 52 (the bill). The claim `CLM-20` (reference from the result panel) is row 7 of 15 on the page (15 claims matched).
- The claim page shows member `SYN-P01`, type `PERSONAL_ACCIDENT`, source `OPENEMR`, status `CLEARED` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 480 and known total 480. The panel of step 52 showed status `CLEARED`, settlement total 480 and Bill 480; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `CLEARED`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `PAY` and routed it `STRAIGHT_THROUGH`: "Clean claim within the straight-through limit: no assessor needed". The stamp is `AUD-20261226-000163`. OmniSyn instructed settlement itself: template `SI-06`, instructed amount 480.
- The claim page ends in the state `SETTLEMENT_INSTRUCTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), SETTLEMENT_INSTRUCTED (omnisyn, SYSTEM). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `CLEARED` before and `CLEARED` after; the accident status was `none` before and `none` after.
- Requests sent by this step: finalise 1, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/114-omnisyn-claim-s19-accident-72h-window-input.png)

![output](screenshots/114-omnisyn-claim-s19-accident-72h-window-output.png)
<!-- END step:claim-s19 -->

<!-- BEGIN step:S20 -->
<a id="step-53"></a>
### Step 53: S20: personal accident after the first-treatment window (ERR-34)

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 53, OpenEMR side.** Result in OmniSyn: [step 115](#step-115) (Screen 4).

Patient `SYN-P01`. Chosen in the Demo scenario dropdown: "S20: personal accident after the first-treatment window (ERR-34)". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: HCPCS `OS-ACC-CONS`, an OmniSyn service line. Panel: Claim type `PERSONAL_ACCIDENT`, Care setting `OUTPATIENT`, Gross SGD `350`. "More OmniSyn fields": Accident flag = `NON_WORKPLACE`, Days since accident = `10`. Press **Check with OmniSyn**.

Expected (class R): `ADVISORY`, error codes ERR-34. Source of the expectation: engine fixture scenarios_43.json, expect.s (the same status in docs/evidence/clerk-parity-live-2026-12-14.json, expected.s).

Shares the accident policy of `SYN-P01` with S19 (step 52), S44 (step 16) and S45 (step 64).

Observed in the capture of 2026-12-25: `ADVISORY`, error codes ERR-34.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| HCPCS | `OS-ACC-CONS` | Accident consultation (A&E / GP / specialist) | 350 |

The bill (the printout) shows the patient token `SYN-P01` in the box "Patient token"; the insurer finds the claim by it (step 115).

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 115.

![input](screenshots/53-s20-accident-window-missed-input.png)

![output](screenshots/53-s20-accident-window-missed-output.png)

**Printout after Save.** The same scenario was saved on a fresh visit, the visit was reopened (saved-sheet toolbar), Check was pressed again and then "Print patient cost estimate": the printout lists 1 saved fee sheet item(s), its total `S$350` equals the Bill of the panel (Yes), and no total-only confirm box appeared. The picture is the HTML of the module's print answer re-rendered in a browser page, because the real printout goes to the printer dialog.

![printout](screenshots/53-s20-accident-window-missed-printout.png)
<!-- END step:S20 -->

<!-- BEGIN step:claim-s20 -->
<a id="step-115"></a>
### Step 115: S20: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), straight through, settlement instructed by OmniSyn

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 53, OmniSyn side.** Shows the result of [step 53](#step-53) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S20 (step 53). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the printout of step 53 (the bill); the token narrows the list to the claims of the patient, and the claim of S20 is picked among them by the estimate number printed on the bill (the claim reference of the row). The claim is ADVISORY and, by the limit of its claim type and the open tasks, expected to go straight through: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use); OmniSyn proposes an outcome, routes the claim without an assessor and instructs settlement itself. No decision is given. **Output:** the page of the claim in the state SETTLEMENT_INSTRUCTED, framed on the "Lifecycle" card (events FINALISED, PROPOSED and SETTLEMENT_INSTRUCTED, the last one by the system) with the settlement instruction below it. The stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P01`, read from the printout of step 53 (the bill). The claim `CLM-21` (reference from the result panel) is row 6 of 15 on the page (15 claims matched).
- The claim page shows member `SYN-P01`, type `PERSONAL_ACCIDENT`, source `OPENEMR`, status `ADVISORY` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 350 and known total 350. The panel of step 53 showed status `ADVISORY`, settlement total 350 and Bill 350; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `ADVISORY`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `ADJUST` and routed it `STRAIGHT_THROUGH`: "Clean claim within the straight-through limit: no assessor needed". The stamp is `AUD-20261226-000166`. OmniSyn instructed settlement itself: template `SI-06`, instructed amount 350.
- The claim page ends in the state `SETTLEMENT_INSTRUCTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), SETTLEMENT_INSTRUCTED (omnisyn, SYSTEM). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `ADVISORY` before and `ADVISORY` after; the accident status was `none` before and `none` after.
- Requests sent by this step: finalise 1, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/115-omnisyn-claim-s20-accident-window-missed-input.png)

![output](screenshots/115-omnisyn-claim-s20-accident-window-missed-output.png)
<!-- END step:claim-s20 -->

<!-- BEGIN step:S21 -->
<a id="step-54"></a>
### Step 54: S21: two scopes, tiered cap (3B and 2B)

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 54, OpenEMR side.** Result in OmniSyn: [step 116](#step-116) (Screen 4).

Patient `SYN-P03`. Chosen in the Demo scenario dropdown: "S21: two scopes, tiered cap (3B and 2B)". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet lines: CPT4 `SA711B` (TOSP band 3B), a TOSP procedure; CPT4 `OSD-2B-UMBH` (TOSP band 2B), a TOSP procedure. Panel: Claim type `DAY_SURGERY`, Care setting `DAY_SURGERY`, Gross SGD `6500`. Press **Check with OmniSyn**.

Expected (class R): `ADVISORY`, error codes ERR-17. Source of the expectation: engine fixture scenarios_43.json, expect.s (it lists no error code); the code ERR-17 is the one the recorded run of 2026-12-14 lists (err_codes in docs/evidence/clerk-parity-live-2026-12-14.json) (the same status in docs/evidence/clerk-parity-live-2026-12-14.json, expected.s).

Captured after S11 and S09 (steps 45 and 46) on the same patient, `SYN-P03`.

Observed in the capture of 2026-12-25: `ADVISORY`, error codes ERR-17.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| CPT4 | `SA711B` | [3B] BREAST, VARIOUS LESIONS, WIRE LOCALISATION, EXCISION (MULTIPLE) | 4000 |
| CPT4 | `OSD-2B-UMBH` | [2B] ABDOMINAL WALL, UMBILICAL HERNIA, REPAIR - OMNISYN DEMO CODE (WORKBOOK BAND 2B) | 2500 |

The bill (the printout) shows the patient token `SYN-P03` in the box "Patient token"; the insurer finds the claim by it (step 116).

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 116.

![input](screenshots/54-s21-two-scopes-3b-2b-input.png)

![output](screenshots/54-s21-two-scopes-3b-2b-output.png)

**Printout after Save.** The same scenario was saved on a fresh visit, the visit was reopened (saved-sheet toolbar), Check was pressed again and then "Print patient cost estimate": the printout lists 2 saved fee sheet item(s), its total `S$6500` equals the Bill of the panel (Yes), and no total-only confirm box appeared. The picture is the HTML of the module's print answer re-rendered in a browser page, because the real printout goes to the printer dialog.

![printout](screenshots/54-s21-two-scopes-3b-2b-printout.png)
<!-- END step:S21 -->

<!-- BEGIN step:claim-s21 -->
<a id="step-116"></a>
### Step 116: S21: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), straight through, settlement instructed by OmniSyn

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 54, OmniSyn side.** Shows the result of [step 54](#step-54) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S21 (step 54). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the printout of step 54 (the bill); the token narrows the list to the claims of the patient, and the claim of S21 is picked among them by the estimate number printed on the bill (the claim reference of the row). The claim is ADVISORY and, by the limit of its claim type and the open tasks, expected to go straight through: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use); OmniSyn proposes an outcome, routes the claim without an assessor and instructs settlement itself. No decision is given. **Output:** the page of the claim in the state SETTLEMENT_INSTRUCTED, framed on the "Lifecycle" card (events FINALISED, PROPOSED and SETTLEMENT_INSTRUCTED, the last one by the system) with the settlement instruction below it. The stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P03`, read from the printout of step 54 (the bill). The claim `CLM-22` (reference from the result panel) is row 4 of 6 on the page (6 claims matched).
- The claim page shows member `SYN-P03`, type `DAY_SURGERY`, source `OPENEMR`, status `ADVISORY` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 6500 and known total 6500. The panel of step 54 showed status `ADVISORY`, settlement total 6500 and Bill 6500; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `ADVISORY`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `ADJUST` and routed it `STRAIGHT_THROUGH`: "Clean claim within the straight-through limit: no assessor needed". The stamp is `AUD-20261226-000169`. OmniSyn instructed settlement itself: template `SI-01`, instructed amount 2700.
- The claim page ends in the state `SETTLEMENT_INSTRUCTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), SETTLEMENT_INSTRUCTED (omnisyn, SYSTEM). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `ADVISORY` before and `ADVISORY` after; the accident status was `none` before and `none` after.
- Requests sent by this step: finalise 1, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/116-omnisyn-claim-s21-two-scopes-3b-2b-input.png)

![output](screenshots/116-omnisyn-claim-s21-two-scopes-3b-2b-output.png)
<!-- END step:claim-s21 -->

<!-- BEGIN step:S23 -->
<a id="step-55"></a>
### Step 55: S23: work injury, domestic worker statutory split

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 55, OpenEMR side.** Result in OmniSyn: [step 117](#step-117) (Screen 4).

Patient `SYN-P12`. Chosen in the Demo scenario dropdown: "S23: work injury, domestic worker statutory split". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: CPT4 `SA711B` (TOSP band 3B), a TOSP procedure. Panel: Claim type `WORK_INJURY`, Care setting `INPATIENT`, Gross SGD `22000`. "More OmniSyn fields": Accident flag = `WORKPLACE`, Accident status = `CONFIRMED`. Press **Check with OmniSyn**.

Expected (class R): `CLEARED`. Source of the expectation: engine fixture scenarios_43.json, expect.s (the same status in docs/evidence/clerk-parity-live-2026-12-14.json, expected.s).

This walkthrough gives no OmniSyn back-office answer for `SYN-P12`: the accident status is the one the fee sheet sends.

Observed in the capture of 2026-12-25: `CLEARED`.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| CPT4 | `SA711B` | [3B] BREAST, VARIOUS LESIONS, WIRE LOCALISATION, EXCISION (MULTIPLE) | 22000 |

The bill (the printout) shows the patient token `SYN-P12` in the box "Patient token"; the insurer finds the claim by it (step 117).

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 117.

![input](screenshots/55-s23-work-injury-domestic-worker-input.png)

![output](screenshots/55-s23-work-injury-domestic-worker-output.png)

**Printout after Save.** The same scenario was saved on a fresh visit, the visit was reopened (saved-sheet toolbar), Check was pressed again and then "Print patient cost estimate": the printout lists 1 saved fee sheet item(s), its total `S$22000` equals the Bill of the panel (Yes), and no total-only confirm box appeared. The picture is the HTML of the module's print answer re-rendered in a browser page, because the real printout goes to the printer dialog.

![printout](screenshots/55-s23-work-injury-domestic-worker-printout.png)
<!-- END step:S23 -->

<!-- BEGIN step:claim-s23 -->
<a id="step-117"></a>
### Step 117: S23: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), referred, Approve and a second approval

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 55, OmniSyn side.** Shows the result of [step 55](#step-55) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S23 (step 55). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the printout of step 55 (the bill); the token narrows the list to the claims of the patient, and the claim of S23 is picked among them by the estimate number printed on the bill (the claim reference of the row). The claim is CLEARED: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use) and OmniSyn refers it to an assessor. The assessor gives the first decision **Approve**, with the reason "Walkthrough: the large work injury claim is approved after review of the employer bill (synthetic data)". A decision of this kind needs a second approval by a different person, so the claim waits in AWAITING_SECOND_APPROVAL until a senior assessor opens the Second approval card (it names the first decider) and presses Confirm, with the reason "Walkthrough: the senior assessor confirms the approval of S23, a second person agrees (synthetic data)". **Output:** the page of the claim, in the session of the second approver, in the state SETTLEMENT_INSTRUCTED. The picture is framed on the "Lifecycle" card: the state chip and the recorded events with the user, the role, the time and the audit reference; the stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P12`, read from the printout of step 55 (the bill). The claim `CLM-23` (reference from the result panel) is row 1 of 1 on the page (1 claims matched).
- The claim page shows member `SYN-P12`, type `WORK_INJURY`, source `OPENEMR`, status `CLEARED` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 22000 and known total 22000. The panel of step 55 showed status `CLEARED`, settlement total 22000 and Bill 22000; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `CLEARED`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `PAY` and routed it `REFERRED`: "Referred to an assessor: the total is above the straight-through limit for this claim type". The stamp is `AUD-20261226-000172`.
- First decision by `superuser.sg`: **Approve** (`APPROVED`) with the reason "Walkthrough: the large work injury claim is approved after review of the employer bill (synthetic data)". OmniSyn recorded it as `AUD-20261226-000174` and the claim page shows: "APPROVED by superuser.sg at 2026-12-25T16:05:55.007Z: Walkthrough: the large work injury claim is approved after review of the employer bill (synthetic data) (AUD-20261226-000174)" The claim was then `AWAITING_SECOND_APPROVAL`; OmniSyn says a second approval is needed: yes.
- Second approval by `senior.lee` (the first decider was `superuser.sg`): `CONFIRMED` with the reason "Walkthrough: the senior assessor confirms the approval of S23, a second person agrees (synthetic data)", recorded as `AUD-20261226-000175`; the claim is then `SETTLEMENT_INSTRUCTED`.
- The claim page ends in the state `SETTLEMENT_INSTRUCTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), FIRST_DECISION (superuser.sg, SUPER_USER), SECOND_APPROVAL (senior.lee, SENIOR_ASSESSOR), SETTLEMENT_INSTRUCTED (omnisyn, SYSTEM). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `CLEARED` before and `CLEARED` after; the accident status was `CONFIRMED` before and `CONFIRMED` after.
- Requests sent by this step: finalise 1, first decision 1, second approval 1; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/117-omnisyn-claim-s23-work-injury-domestic-worker-input.png)

![output](screenshots/117-omnisyn-claim-s23-work-injury-domestic-worker-output.png)
<!-- END step:claim-s23 -->

<!-- BEGIN step:S24 -->
<a id="step-56"></a>
### Step 56: S24: depleted MediSave, shortfall to a social worker

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 56, OpenEMR side.** Result in OmniSyn: [step 118](#step-118) (Screen 4).

Patient `SYN-P11`. Chosen in the Demo scenario dropdown: "S24: depleted MediSave, shortfall to a social worker". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: HCPCS `OS-SOC-FU`, an OmniSyn service line. Panel: Claim type `SOC_OUTPATIENT`, Care setting `OUTPATIENT`, Gross SGD `240`. "More OmniSyn fields": Referral source = `POLYCLINIC`. Press **Check with OmniSyn**.

Expected (class R): `ADVISORY`. Source of the expectation: engine fixture scenarios_43.json, expect.s (the same status in docs/evidence/clerk-parity-live-2026-12-14.json, expected.s).

`SYN-P11` has no other step in this walkthrough.

Observed in the capture of 2026-12-25: `ADVISORY`.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| HCPCS | `OS-SOC-FU` | Public SOC - follow-up consultation with medication | 240 |

The bill (the printout) shows the patient token `SYN-P11` in the box "Patient token"; the insurer finds the claim by it (step 118).

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 118.

![input](screenshots/56-s24-depleted-medisave-input.png)

![output](screenshots/56-s24-depleted-medisave-output.png)

**Printout after Save.** The same scenario was saved on a fresh visit, the visit was reopened (saved-sheet toolbar), Check was pressed again and then "Print patient cost estimate": the printout lists 1 saved fee sheet item(s), its total `S$240` equals the Bill of the panel (Yes), and no total-only confirm box appeared. The picture is the HTML of the module's print answer re-rendered in a browser page, because the real printout goes to the printer dialog.

![printout](screenshots/56-s24-depleted-medisave-printout.png)
<!-- END step:S24 -->

<!-- BEGIN step:claim-s24 -->
<a id="step-118"></a>
### Step 118: S24: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), straight through, settlement instructed by OmniSyn

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 56, OmniSyn side.** Shows the result of [step 56](#step-56) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S24 (step 56). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the printout of step 56 (the bill); the token narrows the list to the claims of the patient, and the claim of S24 is picked among them by the estimate number printed on the bill (the claim reference of the row). The claim is ADVISORY and, by the limit of its claim type and the open tasks, expected to go straight through: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use); OmniSyn proposes an outcome, routes the claim without an assessor and instructs settlement itself. No decision is given. **Output:** the page of the claim in the state SETTLEMENT_INSTRUCTED, framed on the "Lifecycle" card (events FINALISED, PROPOSED and SETTLEMENT_INSTRUCTED, the last one by the system) with the settlement instruction below it. The stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P11`, read from the printout of step 56 (the bill). The claim `CLM-24` (reference from the result panel) is row 1 of 1 on the page (1 claims matched).
- The claim page shows member `SYN-P11`, type `SOC_OUTPATIENT`, source `OPENEMR`, status `ADVISORY` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 240 and known total 240. The panel of step 56 showed status `ADVISORY`, settlement total 240 and Bill 240; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `ADVISORY`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `ADJUST` and routed it `STRAIGHT_THROUGH`: "Clean claim within the straight-through limit: no assessor needed". The stamp is `AUD-20261226-000177`. OmniSyn instructed settlement itself: template `SI-02`, instructed amount 0.
- The claim page ends in the state `SETTLEMENT_INSTRUCTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), SETTLEMENT_INSTRUCTED (omnisyn, SYSTEM). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `ADVISORY` before and `ADVISORY` after; the accident status was `none` before and `none` after.
- Requests sent by this step: finalise 1, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/118-omnisyn-claim-s24-depleted-medisave-input.png)

![output](screenshots/118-omnisyn-claim-s24-depleted-medisave-output.png)
<!-- END step:claim-s24 -->

<!-- BEGIN step:S27 -->
<a id="step-57"></a>
### Step 57: S27: 140 day tenure clears the claim wait

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 57, OpenEMR side.** Result in OmniSyn: [step 119](#step-119) (Screen 4).

Patient `SYN-P07`. Chosen in the Demo scenario dropdown: "S27: 140 day tenure clears the claim wait". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: CPT4 `SA705B` (TOSP band 4A), a TOSP procedure. Panel: Claim type `DAY_SURGERY`, Care setting `DAY_SURGERY`, Gross SGD `5500`. Press **Check with OmniSyn**.

Expected (class R): `CLEARED`. Source of the expectation: engine fixture scenarios_43.json, expect.s (the same status in docs/evidence/clerk-parity-live-2026-12-14.json, expected.s); the README table "Workbook v12 versus the engine fixture" names it too.

The workbook text of S27 is "Claim Covered, e-LOG Declined (Pre-Check #7)"; the engine fixture expects `CLEARED`. The e-LOG side is Not performed (module has no such call). `SYN-P07` was used by S16 (step 50) before.

Observed in the capture of 2026-12-25: `CLEARED`.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| CPT4 | `SA705B` | [4A] BREAST, LUMP (REMOVAL) WITH PARENCHYMAL FLAP CLOSURE (UNILATERAL) | 5500 |

The bill (the printout) shows the patient token `SYN-P07` in the box "Patient token"; the insurer finds the claim by it (step 119).

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 119.

![input](screenshots/57-s27-tenure-clears-wait-input.png)

![output](screenshots/57-s27-tenure-clears-wait-output.png)

**Printout after Save.** The same scenario was saved on a fresh visit, the visit was reopened (saved-sheet toolbar), Check was pressed again and then "Print patient cost estimate": the printout lists 1 saved fee sheet item(s), its total `S$5500` equals the Bill of the panel (Yes), and no total-only confirm box appeared. The picture is the HTML of the module's print answer re-rendered in a browser page, because the real printout goes to the printer dialog.

![printout](screenshots/57-s27-tenure-clears-wait-printout.png)
<!-- END step:S27 -->

<!-- BEGIN step:claim-s27 -->
<a id="step-119"></a>
### Step 119: S27: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), straight through, settlement instructed by OmniSyn

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 57, OmniSyn side.** Shows the result of [step 57](#step-57) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S27 (step 57). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the printout of step 57 (the bill); the token narrows the list to the claims of the patient, and the claim of S27 is picked among them by the estimate number printed on the bill (the claim reference of the row). The claim is CLEARED and, by the limit of its claim type and the open tasks, expected to go straight through: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use); OmniSyn proposes an outcome, routes the claim without an assessor and instructs settlement itself. No decision is given. **Output:** the page of the claim in the state SETTLEMENT_INSTRUCTED, framed on the "Lifecycle" card (events FINALISED, PROPOSED and SETTLEMENT_INSTRUCTED, the last one by the system) with the settlement instruction below it. The stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P07`, read from the printout of step 57 (the bill). The claim `CLM-25` (reference from the result panel) is row 1 of 2 on the page (2 claims matched).
- The claim page shows member `SYN-P07`, type `DAY_SURGERY`, source `OPENEMR`, status `CLEARED` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 5500 and known total 5500. The panel of step 57 showed status `CLEARED`, settlement total 5500 and Bill 5500; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `CLEARED`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `PAY` and routed it `STRAIGHT_THROUGH`: "Clean claim within the straight-through limit: no assessor needed". The stamp is `AUD-20261226-000180`. OmniSyn instructed settlement itself: template `SI-01`, instructed amount 1900.
- The claim page ends in the state `SETTLEMENT_INSTRUCTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), SETTLEMENT_INSTRUCTED (omnisyn, SYSTEM). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `CLEARED` before and `CLEARED` after; the accident status was `none` before and `none` after.
- Requests sent by this step: finalise 1, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/119-omnisyn-claim-s27-tenure-clears-wait-input.png)

![output](screenshots/119-omnisyn-claim-s27-tenure-clears-wait-output.png)
<!-- END step:claim-s27 -->

<!-- BEGIN step:S28 -->
<a id="step-58"></a>
### Step 58: S28: dual scope, tiered cap (2B and 1B)

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 58, OpenEMR side.** Result in OmniSyn: [step 120](#step-120) (Screen 4).

Patient `SYN-P03`. Chosen in the Demo scenario dropdown: "S28: dual scope, tiered cap (2B and 1B)". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet lines: CPT4 `OSD-2B-POLYP` (TOSP band 2B), a TOSP procedure; CPT4 `SA710B` (TOSP band 1B), a TOSP procedure. Panel: Claim type `DAY_SURGERY`, Care setting `DAY_SURGERY`, Gross SGD `4200`. Press **Check with OmniSyn**.

Expected (class R): `ADVISORY`, error codes ERR-17. Source of the expectation: engine fixture scenarios_43.json, expect.s (it lists no error code); the code ERR-17 is the one the recorded run of 2026-12-14 lists (err_codes in docs/evidence/clerk-parity-live-2026-12-14.json) (the same status in docs/evidence/clerk-parity-live-2026-12-14.json, expected.s).

Captured after S21 (step 54) on the same patient, `SYN-P03`.

Observed in the capture of 2026-12-25: `ADVISORY`, error codes ERR-17.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| CPT4 | `OSD-2B-POLYP` | [2B] COLON, COLONOSCOPY WITH POLYPECTOMY - OMNISYN DEMO CODE (WORKBOOK BAND 2B) | 2000.00 |
| CPT4 | `SA710B` | [1B] BREAST, VARIOUS LESIONS, TRUCUT BIOPSY, ULTRASOUND GUIDED OR STEREOTACTIC (SINGLE) | 2200 |

The bill (the printout) shows the patient token `SYN-P03` in the box "Patient token"; the insurer finds the claim by it (step 120).

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 120.

![input](screenshots/58-s28-dual-scope-2b-1b-input.png)

![output](screenshots/58-s28-dual-scope-2b-1b-output.png)

**Printout after Save.** The same scenario was saved on a fresh visit, the visit was reopened (saved-sheet toolbar), Check was pressed again and then "Print patient cost estimate": the printout lists 2 saved fee sheet item(s), its total `S$4200` equals the Bill of the panel (Yes), and no total-only confirm box appeared. The picture is the HTML of the module's print answer re-rendered in a browser page, because the real printout goes to the printer dialog.

![printout](screenshots/58-s28-dual-scope-2b-1b-printout.png)
<!-- END step:S28 -->

<!-- BEGIN step:claim-s28 -->
<a id="step-120"></a>
### Step 120: S28: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), straight through, settlement instructed by OmniSyn

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 58, OmniSyn side.** Shows the result of [step 58](#step-58) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S28 (step 58). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the printout of step 58 (the bill); the token narrows the list to the claims of the patient, and the claim of S28 is picked among them by the estimate number printed on the bill (the claim reference of the row). The claim is ADVISORY and, by the limit of its claim type and the open tasks, expected to go straight through: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use); OmniSyn proposes an outcome, routes the claim without an assessor and instructs settlement itself. No decision is given. **Output:** the page of the claim in the state SETTLEMENT_INSTRUCTED, framed on the "Lifecycle" card (events FINALISED, PROPOSED and SETTLEMENT_INSTRUCTED, the last one by the system) with the settlement instruction below it. The stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P03`, read from the printout of step 58 (the bill). The claim `CLM-26` (reference from the result panel) is row 3 of 6 on the page (6 claims matched).
- The claim page shows member `SYN-P03`, type `DAY_SURGERY`, source `OPENEMR`, status `ADVISORY` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 4200 and known total 4200. The panel of step 58 showed status `ADVISORY`, settlement total 4200 and Bill 4200; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `ADVISORY`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `ADJUST` and routed it `STRAIGHT_THROUGH`: "Clean claim within the straight-through limit: no assessor needed". The stamp is `AUD-20261226-000183`. OmniSyn instructed settlement itself: template `SI-01`, instructed amount 630.
- The claim page ends in the state `SETTLEMENT_INSTRUCTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), SETTLEMENT_INSTRUCTED (omnisyn, SYSTEM). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `ADVISORY` before and `ADVISORY` after; the accident status was `none` before and `none` after.
- Requests sent by this step: finalise 1, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): `clerk.tan`.

![input](screenshots/120-omnisyn-claim-s28-dual-scope-2b-1b-input.png)

![output](screenshots/120-omnisyn-claim-s28-dual-scope-2b-1b-output.png)
<!-- END step:claim-s28 -->

<!-- BEGIN step:S29 -->
<a id="step-59"></a>
### Step 59: S29: repeat screening inside 10 years (ERR-35), dated 2026-11-27

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 59, OpenEMR side.** Result in OmniSyn: [step 121](#step-121) (Screen 4).

Patient `SYN-P05`. Visit date (Date of Service on the New Encounter form): `2026-11-27`. Chosen in the Demo scenario dropdown: "S29: repeat screening inside 10 years (ERR-35), dated 2026-11-27 (visit must be dated 2026-11-27)". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: CPT4 `OSD-1C-SCRCOL` (TOSP band 1C), a TOSP procedure. Panel: Claim type `DAY_SURGERY`, Care setting `DAY_SURGERY`, Gross SGD `1600`. "More OmniSyn fields": Screening = `Yes`. Press **Check with OmniSyn**.

Expected (class R): `ADVISORY`, error codes ERR-35. Source of the expectation: engine fixture scenarios_43.json, expect.s (the same status in docs/evidence/clerk-parity-live-2026-12-14.json, expected.s).

The visit is dated 2026-11-27 (the rule as-of date of OmniSyn, `RULE_YEAR_AS_OF`, under which the usage draw of the accident is kept; the scenario carries this date in the module's `data/demo_scenarios.json`): the capture sets the Date of Service field of the New Encounter form to that date before it presses Save, the same way as for S44 (step 16). It runs in group J, right after the dated group H and before group A, on a patient with no visit yet. S46 (step 65) uses the same patient and the same date after it.

Observed in the capture of 2026-12-25: `ADVISORY`, error codes ERR-35; visit dated 2026-11-27.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| CPT4 | `OSD-1C-SCRCOL` | [1C] COLON, COLONOSCOPY (SCREENING) - OMNISYN DEMO CODE (WORKBOOK BAND 1C) | 1600 |

This step has no printout, so the insurer view (step 121) uses the patient token `SYN-P05` of the result panel.

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 121.

![input](screenshots/59-s29-repeat-screening-input.png)

![output](screenshots/59-s29-repeat-screening-output.png)

**Printout after Save.** Not captured for this step: the step uses a dated visit (a second save and reopen would need a second visit on that date).
<!-- END step:S29 -->

<!-- BEGIN step:claim-s29 -->
<a id="step-121"></a>
### Step 121: S29: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), straight through, settlement instructed by OmniSyn

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 59, OmniSyn side.** Shows the result of [step 59](#step-59) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S29 (step 59). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the result panel of step 59 (that step has no printout, see below); the token narrows the list to the claims of the patient, and the claim of S29 is picked among them by the claim reference of the result panel (that step has no printout). The claim is ADVISORY and, by the limit of its claim type and the open tasks, expected to go straight through: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use); OmniSyn proposes an outcome, routes the claim without an assessor and instructs settlement itself. No decision is given. **Output:** the page of the claim in the state SETTLEMENT_INSTRUCTED, framed on the "Lifecycle" card (events FINALISED, PROPOSED and SETTLEMENT_INSTRUCTED, the last one by the system) with the settlement instruction below it. The stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P05`, read from the result panel of step 59 (that step has no printout, see below): the step uses a dated visit (a second save and reopen would need a second visit on that date). The claim `CLM-3` (reference from the result panel) is row 5 of 5 on the page (5 claims matched).
- The claim page shows member `SYN-P05`, type `DAY_SURGERY`, source `OPENEMR`, status `ADVISORY` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 1600 and known total 1600. The panel of step 59 showed status `ADVISORY`, settlement total 1600 and Bill 1600; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `ADVISORY`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `ADJUST` and routed it `STRAIGHT_THROUGH`: "Clean claim within the straight-through limit: no assessor needed". The stamp is `AUD-20261226-000186`. OmniSyn instructed settlement itself: template `SI-01`, instructed amount 0.
- The claim page ends in the state `SETTLEMENT_INSTRUCTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), SETTLEMENT_INSTRUCTED (omnisyn, SYSTEM). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `ADVISORY` before and `ADVISORY` after; the accident status was `none` before and `none` after.
- Requests sent by this step: finalise 1, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/121-omnisyn-claim-s29-repeat-screening-input.png)

![output](screenshots/121-omnisyn-claim-s29-repeat-screening-output.png)
<!-- END step:claim-s29 -->

<!-- BEGIN step:S30 -->
<a id="step-60"></a>
### Step 60: S30: band 5B day surgery is advisory

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 60, OpenEMR side.** Result in OmniSyn: [step 122](#step-122) (Screen 4).

Patient `SYN-P13`. Chosen in the Demo scenario dropdown: "S30: band 5B day surgery is advisory". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: CPT4 `SA804B` (TOSP band 5B), a TOSP procedure. Panel: Claim type `DAY_SURGERY`, Care setting `DAY_SURGERY`, Gross SGD `22000`. Press **Check with OmniSyn**.

Expected (class R): `ADVISORY`. Source of the expectation: engine fixture scenarios_43.json, expect.s (the same status in docs/evidence/clerk-parity-live-2026-12-14.json, expected.s).

`SYN-P13` has no other step in this walkthrough.

Observed in the capture of 2026-12-25: `ADVISORY`.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| CPT4 | `SA804B` | [5B] BREAST, DROOPING, MASTOPEXY/REDUCTION (BILATERAL) | 22000 |

The bill (the printout) shows the patient token `SYN-P13` in the box "Patient token"; the insurer finds the claim by it (step 122).

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 122.

![input](screenshots/60-s30-band-5b-day-surgery-input.png)

![output](screenshots/60-s30-band-5b-day-surgery-output.png)

**Printout after Save.** The same scenario was saved on a fresh visit, the visit was reopened (saved-sheet toolbar), Check was pressed again and then "Print patient cost estimate": the printout lists 1 saved fee sheet item(s), its total `S$22000` equals the Bill of the panel (Yes), and no total-only confirm box appeared. The picture is the HTML of the module's print answer re-rendered in a browser page, because the real printout goes to the printer dialog.

![printout](screenshots/60-s30-band-5b-day-surgery-printout.png)
<!-- END step:S30 -->

<!-- BEGIN step:claim-s30 -->
<a id="step-122"></a>
### Step 122: S30: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), referred, Approve and a second approval

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 60, OmniSyn side.** Shows the result of [step 60](#step-60) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S30 (step 60). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the printout of step 60 (the bill); the token narrows the list to the claims of the patient, and the claim of S30 is picked among them by the estimate number printed on the bill (the claim reference of the row). The claim is ADVISORY: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use) and OmniSyn refers it to an assessor. The assessor gives the first decision **Approve**, with the reason "Walkthrough: band 5B day surgery, the advisory is for information only (synthetic data)". A decision of this kind needs a second approval by a different person, so the claim waits in AWAITING_SECOND_APPROVAL until a senior assessor opens the Second approval card (it names the first decider) and presses Confirm, with the reason "Walkthrough: the senior assessor confirms the approval of S30, a second person agrees (synthetic data)". **Output:** the page of the claim, in the session of the second approver, in the state SETTLEMENT_INSTRUCTED. The picture is framed on the "Lifecycle" card: the state chip and the recorded events with the user, the role, the time and the audit reference; the stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P13`, read from the printout of step 60 (the bill). The claim `CLM-27` (reference from the result panel) is row 1 of 1 on the page (1 claims matched).
- The claim page shows member `SYN-P13`, type `DAY_SURGERY`, source `OPENEMR`, status `ADVISORY` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 22000 and known total 22000. The panel of step 60 showed status `ADVISORY`, settlement total 22000 and Bill 22000; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `ADVISORY`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `ADJUST` and routed it `REFERRED`: "Referred to an assessor: the total is above the straight-through limit for this claim type". The stamp is `AUD-20261226-000189`.
- First decision by `superuser.sg`: **Approve** (`APPROVED`) with the reason "Walkthrough: band 5B day surgery, the advisory is for information only (synthetic data)". OmniSyn recorded it as `AUD-20261226-000191` and the claim page shows: "APPROVED by superuser.sg at 2026-12-25T16:06:33.871Z: Walkthrough: band 5B day surgery, the advisory is for information only (synthetic data) (AUD-20261226-000191)" The claim was then `AWAITING_SECOND_APPROVAL`; OmniSyn says a second approval is needed: yes.
- Second approval by `senior.lee` (the first decider was `superuser.sg`): `CONFIRMED` with the reason "Walkthrough: the senior assessor confirms the approval of S30, a second person agrees (synthetic data)", recorded as `AUD-20261226-000192`; the claim is then `SETTLEMENT_INSTRUCTED`.
- The claim page ends in the state `SETTLEMENT_INSTRUCTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), FIRST_DECISION (superuser.sg, SUPER_USER), SECOND_APPROVAL (senior.lee, SENIOR_ASSESSOR), SETTLEMENT_INSTRUCTED (omnisyn, SYSTEM). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `ADVISORY` before and `ADVISORY` after; the accident status was `none` before and `none` after.
- Requests sent by this step: finalise 1, first decision 1, second approval 1; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/122-omnisyn-claim-s30-band-5b-day-surgery-input.png)

![output](screenshots/122-omnisyn-claim-s30-band-5b-day-surgery-output.png)
<!-- END step:claim-s30 -->

<!-- BEGIN step:S32 -->
<a id="step-61"></a>
### Step 61: S32: coordination of benefits to exactly 100%

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 61, OpenEMR side.** Result in OmniSyn: [step 123](#step-123) (Screen 4).

Patient `SYN-P14`. Chosen in the Demo scenario dropdown: "S32: coordination of benefits to exactly 100%". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: HCPCS `OS-SPEC-CI`, an OmniSyn service line. Panel: Claim type `COB`, Care setting `OUTPATIENT`, Gross SGD `5200`. "More OmniSyn fields": Service class = `SPECIALIST`. Press **Check with OmniSyn**.

Expected (class R): `CLEARED`. Source of the expectation: engine fixture scenarios_43.json, expect.s (the same status in docs/evidence/clerk-parity-live-2026-12-14.json, expected.s).

The same service line `OS-SPEC-CI` and gross as ERR-25 (step 18) on the same patient `SYN-P14`; here no "Other payer paid SGD" is entered.

Observed in the capture of 2026-12-25: `CLEARED`.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| HCPCS | `OS-SPEC-CI` | Specialist consultation with imaging | 5200 |

The bill (the printout) shows the patient token `SYN-P14` in the box "Patient token"; the insurer finds the claim by it (step 123).

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 123.

![input](screenshots/61-s32-cob-exactly-100-input.png)

![output](screenshots/61-s32-cob-exactly-100-output.png)

**Printout after Save.** The same scenario was saved on a fresh visit, the visit was reopened (saved-sheet toolbar), Check was pressed again and then "Print patient cost estimate": the printout lists 1 saved fee sheet item(s), its total `S$5200` equals the Bill of the panel (Yes), and no total-only confirm box appeared. The picture is the HTML of the module's print answer re-rendered in a browser page, because the real printout goes to the printer dialog.

![printout](screenshots/61-s32-cob-exactly-100-printout.png)
<!-- END step:S32 -->

<!-- BEGIN step:claim-s32 -->
<a id="step-123"></a>
### Step 123: S32: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), straight through, settlement instructed by OmniSyn

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 61, OmniSyn side.** Shows the result of [step 61](#step-61) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S32 (step 61). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the printout of step 61 (the bill); the token narrows the list to the claims of the patient, and the claim of S32 is picked among them by the estimate number printed on the bill (the claim reference of the row). The claim is CLEARED and, by the limit of its claim type and the open tasks, expected to go straight through: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use); OmniSyn proposes an outcome, routes the claim without an assessor and instructs settlement itself. No decision is given. **Output:** the page of the claim in the state SETTLEMENT_INSTRUCTED, framed on the "Lifecycle" card (events FINALISED, PROPOSED and SETTLEMENT_INSTRUCTED, the last one by the system) with the settlement instruction below it. The stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P14`, read from the printout of step 61 (the bill). The claim `CLM-28` (reference from the result panel) is row 3 of 3 on the page (3 claims matched).
- The claim page shows member `SYN-P14`, type `COB`, source `OPENEMR`, status `CLEARED` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 5200 and known total 5200. The panel of step 61 showed status `CLEARED`, settlement total 5200 and Bill 5200; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `CLEARED`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `PAY` and routed it `STRAIGHT_THROUGH`: "Clean claim within the straight-through limit: no assessor needed". The stamp is `AUD-20261226-000194`. OmniSyn instructed settlement itself: template `SI-10`, instructed amount 5040.
- The claim page ends in the state `SETTLEMENT_INSTRUCTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), SETTLEMENT_INSTRUCTED (omnisyn, SYSTEM). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `CLEARED` before and `CLEARED` after; the accident status was `none` before and `none` after.
- Requests sent by this step: finalise 1, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/123-omnisyn-claim-s32-cob-exactly-100-input.png)

![output](screenshots/123-omnisyn-claim-s32-cob-exactly-100-output.png)
<!-- END step:claim-s32 -->

<!-- BEGIN step:S42 -->
<a id="step-62"></a>
### Step 62: S42: tenure inside the specified-condition wait (ERR-07)

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 62, OpenEMR side.** Result in OmniSyn: [step 124](#step-124) (Screen 4).

Patient `SYN-P10`. Chosen in the Demo scenario dropdown: "S42: tenure inside the specified-condition wait (ERR-07)". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: CPT4 `SA705B` (TOSP band 4A), a TOSP procedure. Panel: Claim type `DAY_SURGERY`, Care setting `DAY_SURGERY`, Gross SGD `5500`. Press **Check with OmniSyn**.

Expected (class R): `ADVISORY`, error codes ERR-07. Source of the expectation: engine fixture scenarios_43.json, expect.s (the same status in docs/evidence/clerk-parity-live-2026-12-14.json, expected.s).

`SYN-P10` has no other step in this walkthrough.

Observed in the capture of 2026-12-25: `ADVISORY`, error codes ERR-07.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| CPT4 | `SA705B` | [4A] BREAST, LUMP (REMOVAL) WITH PARENCHYMAL FLAP CLOSURE (UNILATERAL) | 5500 |

The bill (the printout) shows the patient token `SYN-P10` in the box "Patient token"; the insurer finds the claim by it (step 124).

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 124.

![input](screenshots/62-s42-tenure-inside-wait-input.png)

![output](screenshots/62-s42-tenure-inside-wait-output.png)

**Printout after Save.** The same scenario was saved on a fresh visit, the visit was reopened (saved-sheet toolbar), Check was pressed again and then "Print patient cost estimate": the printout lists 1 saved fee sheet item(s), its total `S$5500` equals the Bill of the panel (Yes), and no total-only confirm box appeared. The picture is the HTML of the module's print answer re-rendered in a browser page, because the real printout goes to the printer dialog.

![printout](screenshots/62-s42-tenure-inside-wait-printout.png)
<!-- END step:S42 -->

<!-- BEGIN step:claim-s42 -->
<a id="step-124"></a>
### Step 124: S42: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), straight through, settlement instructed by OmniSyn

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 62, OmniSyn side.** Shows the result of [step 62](#step-62) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S42 (step 62). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the printout of step 62 (the bill); the token narrows the list to the claims of the patient, and the claim of S42 is picked among them by the estimate number printed on the bill (the claim reference of the row). The claim is ADVISORY and, by the limit of its claim type and the open tasks, expected to go straight through: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use); OmniSyn proposes an outcome, routes the claim without an assessor and instructs settlement itself. No decision is given. **Output:** the page of the claim in the state SETTLEMENT_INSTRUCTED, framed on the "Lifecycle" card (events FINALISED, PROPOSED and SETTLEMENT_INSTRUCTED, the last one by the system) with the settlement instruction below it. The stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P10`, read from the printout of step 62 (the bill). The claim `CLM-29` (reference from the result panel) is row 1 of 1 on the page (1 claims matched).
- The claim page shows member `SYN-P10`, type `DAY_SURGERY`, source `OPENEMR`, status `ADVISORY` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 5500 and known total 5500. The panel of step 62 showed status `ADVISORY`, settlement total 5500 and Bill 5500; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `ADVISORY`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `ADJUST` and routed it `STRAIGHT_THROUGH`: "Clean claim within the straight-through limit: no assessor needed". The stamp is `AUD-20261226-000197`. OmniSyn instructed settlement itself: template `SI-01`, instructed amount 0.
- The claim page ends in the state `SETTLEMENT_INSTRUCTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), SETTLEMENT_INSTRUCTED (omnisyn, SYSTEM). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `ADVISORY` before and `ADVISORY` after; the accident status was `none` before and `none` after.
- Requests sent by this step: finalise 1, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/124-omnisyn-claim-s42-tenure-inside-wait-input.png)

![output](screenshots/124-omnisyn-claim-s42-tenure-inside-wait-output.png)
<!-- END step:claim-s42 -->

<!-- BEGIN step:S43 -->
<a id="step-63"></a>
### Step 63: S43: work injury strips the CHAS subsidy

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 63, OpenEMR side.** Result in OmniSyn: [step 125](#step-125) (Screen 4).

Patient `SYN-P16`. Chosen in the Demo scenario dropdown: "S43: work injury strips the CHAS subsidy". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: HCPCS `OS-WI-CONS`, an OmniSyn service line. Panel: Claim type `WORK_INJURY`, Care setting `OUTPATIENT`, Gross SGD `380`. "More OmniSyn fields": Accident reference = `WICA-P16-SCALD`. Press **Check with OmniSyn**.

Expected (class R): `CLEARED`. Source of the expectation: engine fixture scenarios_43.json, expect.s (the same status in docs/evidence/clerk-parity-live-2026-12-14.json, expected.s).

The accident reference `WICA-P16-SCALD` comes from the scenario; this walkthrough gives no OmniSyn back-office answer for `SYN-P16`.

Observed in the capture of 2026-12-25: `CLEARED`.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| HCPCS | `OS-WI-CONS` | Work-injury consultation (incl. dressing) | 380 |

The bill (the printout) shows the patient token `SYN-P16` in the box "Patient token"; the insurer finds the claim by it (step 125).

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 125.

![input](screenshots/63-s43-work-injury-strips-chas-input.png)

![output](screenshots/63-s43-work-injury-strips-chas-output.png)

**Printout after Save.** The same scenario was saved on a fresh visit, the visit was reopened (saved-sheet toolbar), Check was pressed again and then "Print patient cost estimate": the printout lists 1 saved fee sheet item(s), its total `S$380` equals the Bill of the panel (Yes), and no total-only confirm box appeared. The picture is the HTML of the module's print answer re-rendered in a browser page, because the real printout goes to the printer dialog.

![printout](screenshots/63-s43-work-injury-strips-chas-printout.png)
<!-- END step:S43 -->

<!-- BEGIN step:claim-s43 -->
<a id="step-125"></a>
### Step 125: S43: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), straight through, settlement instructed by OmniSyn

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 63, OmniSyn side.** Shows the result of [step 63](#step-63) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S43 (step 63). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the printout of step 63 (the bill); the token narrows the list to the claims of the patient, and the claim of S43 is picked among them by the estimate number printed on the bill (the claim reference of the row). The claim is CLEARED and, by the limit of its claim type and the open tasks, expected to go straight through: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use); OmniSyn proposes an outcome, routes the claim without an assessor and instructs settlement itself. No decision is given. **Output:** the page of the claim in the state SETTLEMENT_INSTRUCTED, framed on the "Lifecycle" card (events FINALISED, PROPOSED and SETTLEMENT_INSTRUCTED, the last one by the system) with the settlement instruction below it. The stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P16`, read from the printout of step 63 (the bill). The claim `CLM-30` (reference from the result panel) is row 1 of 1 on the page (1 claims matched).
- The claim page shows member `SYN-P16`, type `WORK_INJURY`, source `OPENEMR`, status `CLEARED` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 380 and known total 380. The panel of step 63 showed status `CLEARED`, settlement total 380 and Bill 380; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `CLEARED`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `PAY` and routed it `STRAIGHT_THROUGH`: "Clean claim within the straight-through limit: no assessor needed". The stamp is `AUD-20261226-000200`. OmniSyn instructed settlement itself: template `SI-12`, instructed amount 380.
- The claim page ends in the state `SETTLEMENT_INSTRUCTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), SETTLEMENT_INSTRUCTED (omnisyn, SYSTEM). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `CLEARED` before and `CLEARED` after; the accident status was `CONFIRMED` before and `CONFIRMED` after.
- Requests sent by this step: finalise 1, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/125-omnisyn-claim-s43-work-injury-strips-chas-input.png)

![output](screenshots/125-omnisyn-claim-s43-work-injury-strips-chas-output.png)
<!-- END step:claim-s43 -->

<!-- BEGIN step:S45 -->
<a id="step-64"></a>
### Step 64: S45: personal accident, two policies, sub-limit exhausted (ERR-37)

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 64, OpenEMR side.** Result in OmniSyn: [step 126](#step-126) (Screen 4).

Patient `SYN-P01`. Chosen in the Demo scenario dropdown: "S45: personal accident, two policies, sub-limit exhausted (ERR-37)". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: HCPCS `OS-ACC-PROC`, an OmniSyn service line. Panel: Claim type `PERSONAL_ACCIDENT`, Care setting `OUTPATIENT`, Gross SGD `11000`. "More OmniSyn fields": Accident flag = `NON_WORKPLACE`, Days since accident = `1`, Accident reference = `PA-ACC-P01-S45`, Service type = `CONSULT`. Press **Check with OmniSyn**.

Expected (class R): `ADVISORY`, error codes ERR-37. Source of the expectation: engine fixture scenarios_43.json, expect.s (the same status in docs/evidence/clerk-parity-live-2026-12-14.json, expected.s).

The gross 11000 is the fixture's gross, not the fee of the single code line (see "Fill a scenario from the fee sheet"). Shares the accident policy of `SYN-P01` with S19, S20 (steps 52 and 53) and S44 (step 16).

Observed in the capture of 2026-12-25: `ADVISORY`, error codes ERR-37.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| HCPCS | `OS-ACC-PROC` | Accident treatment procedure (non-TOSP, medical benefit) | 11000 |

The bill (the printout) shows the patient token `SYN-P01` in the box "Patient token"; the insurer finds the claim by it (step 126).

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 126.

![input](screenshots/64-s45-two-policies-exhausted-input.png)

![output](screenshots/64-s45-two-policies-exhausted-output.png)

**Printout after Save.** The same scenario was saved on a fresh visit, the visit was reopened (saved-sheet toolbar), Check was pressed again and then "Print patient cost estimate": the printout lists 1 saved fee sheet item(s), its total `S$11000` equals the Bill of the panel (Yes), and no total-only confirm box appeared. The picture is the HTML of the module's print answer re-rendered in a browser page, because the real printout goes to the printer dialog.

![printout](screenshots/64-s45-two-policies-exhausted-printout.png)
<!-- END step:S45 -->

<!-- BEGIN step:claim-s45 -->
<a id="step-126"></a>
### Step 126: S45: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), referred, Hold for review

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 64, OmniSyn side.** Shows the result of [step 64](#step-64) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S45 (step 64). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the printout of step 64 (the bill); the token narrows the list to the claims of the patient, and the claim of S45 is picked among them by the estimate number printed on the bill (the claim reference of the row). The claim is ADVISORY: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use) and OmniSyn refers it to an assessor. The assessor gives the first decision **Hold for review**, with the reason "Walkthrough: the sub-limit is exhausted (ERR-37), held for review (synthetic data)". A held claim stays with the assessor (AWAITING_ASSESSOR) and can be decided later; the walkthrough leaves it there. **Output:** the page of the claim in the state AWAITING_ASSESSOR. The picture is framed on the "Lifecycle" card: the state chip and the recorded events with the user, the role, the time and the audit reference; the stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P01`, read from the printout of step 64 (the bill). The claim `CLM-31` (reference from the result panel) is row 5 of 15 on the page (15 claims matched).
- The claim page shows member `SYN-P01`, type `PERSONAL_ACCIDENT`, source `OPENEMR`, status `ADVISORY` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 11000 and known total 11000. The panel of step 64 showed status `ADVISORY`, settlement total 11000 and Bill 11000; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `ADVISORY`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `ADJUST` and routed it `REFERRED`: "Referred to an assessor: the total is above the straight-through limit for this claim type". The stamp is `AUD-20261226-000203`.
- First decision by `superuser.sg`: **Hold for review** (`HELD`) with the reason "Walkthrough: the sub-limit is exhausted (ERR-37), held for review (synthetic data)". OmniSyn recorded it as `AUD-20261226-000205` and the claim page shows: "HELD by superuser.sg at 2026-12-25T16:07:04.436Z: Walkthrough: the sub-limit is exhausted (ERR-37), held for review (synthetic data) (AUD-20261226-000205)" The claim was then `AWAITING_ASSESSOR`; OmniSyn says a second approval is needed: no.
- The claim page ends in the state `AWAITING_ASSESSOR`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), FIRST_DECISION (superuser.sg, SUPER_USER). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `ADVISORY` before and `ADVISORY` after; the accident status was `none` before and `none` after.
- Requests sent by this step: finalise 1, first decision 1, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/126-omnisyn-claim-s45-two-policies-exhausted-input.png)

![output](screenshots/126-omnisyn-claim-s45-two-policies-exhausted-output.png)
<!-- END step:claim-s45 -->

<!-- BEGIN step:S46 -->
<a id="step-65"></a>
### Step 65: S46: physiotherapy inside the physio sub-limit, dated 2026-11-27 (undated it answers ADVISORY)

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 65, OpenEMR side.** Result in OmniSyn: [step 127](#step-127) (Screen 4).

Patient `SYN-P05`. Visit date (Date of Service on the New Encounter form): `2026-11-27`. Chosen in the Demo scenario dropdown: "S46: physiotherapy inside the physio sub-limit, dated 2026-11-27 (undated it answers ADVISORY) (visit must be dated 2026-11-27)". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: HCPCS `OS-ACC-PHYS`, an OmniSyn service line. Panel: Claim type `PERSONAL_ACCIDENT`, Care setting `OUTPATIENT`, Gross SGD `1200`. "More OmniSyn fields": Accident flag = `NON_WORKPLACE`, Days since accident = `0.5`, Accident reference = `PA-ACC-P05-S46`, Service type = `PHYSIO`. Press **Check with OmniSyn**.

Expected (class R): `CLEARED`. Source of the expectation: engine fixture scenarios_43.json, expect.s (the same status in docs/evidence/clerk-parity-live-2026-12-14.json, expected.s).

Dated 2026-11-27 like S29 (step 59), which ran before it on the same patient `SYN-P05`, in group J. The module's scenario data says that undated this scenario answers `ADVISORY`; this capture does not run it undated.

Observed in the capture of 2026-12-25: `CLEARED`; visit dated 2026-11-27.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| HCPCS | `OS-ACC-PHYS` | Accident physiotherapy | 1200 |

This step has no printout, so the insurer view (step 127) uses the patient token `SYN-P05` of the result panel.

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 127.

![input](screenshots/65-s46-physio-inside-sublimit-input.png)

![output](screenshots/65-s46-physio-inside-sublimit-output.png)

**Printout after Save.** Not captured for this step: the step uses a dated visit (a second save and reopen would need a second visit on that date).
<!-- END step:S46 -->

<!-- BEGIN step:claim-s46 -->
<a id="step-127"></a>
### Step 127: S46: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), straight through, settlement instructed by OmniSyn

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 65, OmniSyn side.** Shows the result of [step 65](#step-65) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S46 (step 65). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the result panel of step 65 (that step has no printout, see below); the token narrows the list to the claims of the patient, and the claim of S46 is picked among them by the claim reference of the result panel (that step has no printout). The claim is CLEARED and, by the limit of its claim type and the open tasks, expected to go straight through: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use); OmniSyn proposes an outcome, routes the claim without an assessor and instructs settlement itself. No decision is given. **Output:** the page of the claim in the state SETTLEMENT_INSTRUCTED, framed on the "Lifecycle" card (events FINALISED, PROPOSED and SETTLEMENT_INSTRUCTED, the last one by the system) with the settlement instruction below it. The stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P05`, read from the result panel of step 65 (that step has no printout, see below): the step uses a dated visit (a second save and reopen would need a second visit on that date). The claim `CLM-4` (reference from the result panel) is row 4 of 5 on the page (5 claims matched).
- The claim page shows member `SYN-P05`, type `PERSONAL_ACCIDENT`, source `OPENEMR`, status `CLEARED` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 1200 and known total 1200. The panel of step 65 showed status `CLEARED`, settlement total 1200 and Bill 1200; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `CLEARED`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `PAY` and routed it `STRAIGHT_THROUGH`: "Clean claim within the straight-through limit: no assessor needed". The stamp is `AUD-20261226-000206`. OmniSyn instructed settlement itself: template `SI-06`, instructed amount 1200.
- The claim page ends in the state `SETTLEMENT_INSTRUCTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), SETTLEMENT_INSTRUCTED (omnisyn, SYSTEM). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `CLEARED` before and `CLEARED` after; the accident status was `none` before and `none` after.
- Requests sent by this step: finalise 1, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/127-omnisyn-claim-s46-physio-inside-sublimit-input.png)

![output](screenshots/127-omnisyn-claim-s46-physio-inside-sublimit-output.png)
<!-- END step:claim-s46 -->

<!-- BEGIN step:S47 -->
<a id="step-66"></a>
### Step 66: S47: 24 hour policy window missed on day 2 (ERR-34)

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 66, OpenEMR side.** Result in OmniSyn: [step 128](#step-128) (Screen 4).

Patient `SYN-P05`. Chosen in the Demo scenario dropdown: "S47: 24 hour policy window missed on day 2 (ERR-34)". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: HCPCS `OS-ACC-CONS`, an OmniSyn service line. Panel: Claim type `PERSONAL_ACCIDENT`, Care setting `OUTPATIENT`, Gross SGD `480`. "More OmniSyn fields": Accident flag = `NON_WORKPLACE`, Days since accident = `2`, Accident reference = `PA-ACC-P05-S47`, Service type = `CONSULT`. Press **Check with OmniSyn**.

Expected (class R): `ADVISORY`, error codes ERR-34. Source of the expectation: engine fixture scenarios_43.json, expect.s (the same status in docs/evidence/clerk-parity-live-2026-12-14.json, expected.s).

Shares the accident policy of `SYN-P05` with S46 (step 65) and S48 (step 67).

Observed in the capture of 2026-12-25: `ADVISORY`, error codes ERR-34.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| HCPCS | `OS-ACC-CONS` | Accident consultation (A&E / GP / specialist) | 480 |

The bill (the printout) shows the patient token `SYN-P05` in the box "Patient token"; the insurer finds the claim by it (step 128).

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 128.

![input](screenshots/66-s47-window-24h-missed-input.png)

![output](screenshots/66-s47-window-24h-missed-output.png)

**Printout after Save.** The same scenario was saved on a fresh visit, the visit was reopened (saved-sheet toolbar), Check was pressed again and then "Print patient cost estimate": the printout lists 1 saved fee sheet item(s), its total `S$480` equals the Bill of the panel (Yes), and no total-only confirm box appeared. The picture is the HTML of the module's print answer re-rendered in a browser page, because the real printout goes to the printer dialog.

![printout](screenshots/66-s47-window-24h-missed-printout.png)
<!-- END step:S47 -->

<!-- BEGIN step:claim-s47 -->
<a id="step-128"></a>
### Step 128: S47: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), straight through, settlement instructed by OmniSyn

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 66, OmniSyn side.** Shows the result of [step 66](#step-66) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S47 (step 66). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the printout of step 66 (the bill); the token narrows the list to the claims of the patient, and the claim of S47 is picked among them by the estimate number printed on the bill (the claim reference of the row). The claim is ADVISORY and, by the limit of its claim type and the open tasks, expected to go straight through: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use); OmniSyn proposes an outcome, routes the claim without an assessor and instructs settlement itself. No decision is given. **Output:** the page of the claim in the state SETTLEMENT_INSTRUCTED, framed on the "Lifecycle" card (events FINALISED, PROPOSED and SETTLEMENT_INSTRUCTED, the last one by the system) with the settlement instruction below it. The stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P05`, read from the printout of step 66 (the bill). The claim `CLM-32` (reference from the result panel) is row 3 of 5 on the page (5 claims matched).
- The claim page shows member `SYN-P05`, type `PERSONAL_ACCIDENT`, source `OPENEMR`, status `ADVISORY` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 480 and known total 480. The panel of step 66 showed status `ADVISORY`, settlement total 480 and Bill 480; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `ADVISORY`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `ADJUST` and routed it `STRAIGHT_THROUGH`: "Clean claim within the straight-through limit: no assessor needed". The stamp is `AUD-20261226-000209`. OmniSyn instructed settlement itself: template `SI-06`, instructed amount 0.
- The claim page ends in the state `SETTLEMENT_INSTRUCTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), SETTLEMENT_INSTRUCTED (omnisyn, SYSTEM). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `ADVISORY` before and `ADVISORY` after; the accident status was `none` before and `none` after.
- Requests sent by this step: finalise 1, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/128-omnisyn-claim-s47-window-24h-missed-input.png)

![output](screenshots/128-omnisyn-claim-s47-window-24h-missed-output.png)
<!-- END step:claim-s47 -->

<!-- BEGIN step:S48 -->
<a id="step-67"></a>
### Step 67: S48: physiotherapy above the physio sub-limit (ERR-37)

**System:** OpenEMR module (logged in as `demo_clerk`).

**Pair 67, OpenEMR side.** Result in OmniSyn: [step 129](#step-129) (Screen 4).

Patient `SYN-P05`. Chosen in the Demo scenario dropdown: "S48: physiotherapy above the physio sub-limit (ERR-37)". After you confirm, the fee sheet adds the code lines and fills the toolbar. The capture read the page back after the fill and it equals the values below (the scenario of `capture/scenarios.json`). Fee-sheet line: HCPCS `OS-ACC-PHYS`, an OmniSyn service line. Panel: Claim type `PERSONAL_ACCIDENT`, Care setting `OUTPATIENT`, Gross SGD `2400`. "More OmniSyn fields": Accident flag = `NON_WORKPLACE`, Days since accident = `0.5`, Accident reference = `PA-ACC-P05-S48`, Service type = `PHYSIO`. Press **Check with OmniSyn**.

Expected (class R): `ADVISORY`, error codes ERR-37. Source of the expectation: engine fixture scenarios_43.json, expect.s (the same status in docs/evidence/clerk-parity-live-2026-12-14.json, expected.s).

Shares the accident policy of `SYN-P05` with S46 (step 65) and S47 (step 66).

Observed in the capture of 2026-12-25: `ADVISORY`, error codes ERR-37.

Code lines as the fee sheet showed them (description and fee come from the seeded code lists):

| Type | Code | Description shown | Fee shown |
|---|---|---|---|
| HCPCS | `OS-ACC-PHYS` | Accident physiotherapy | 2400 |

The bill (the printout) shows the patient token `SYN-P05` in the box "Patient token"; the insurer finds the claim by it (step 129).

**Insurer view.** The insurer finds the claim of this check by the patient token on the bill in step 129.

![input](screenshots/67-s48-physio-above-sublimit-input.png)

![output](screenshots/67-s48-physio-above-sublimit-output.png)

**Printout after Save.** The same scenario was saved on a fresh visit, the visit was reopened (saved-sheet toolbar), Check was pressed again and then "Print patient cost estimate": the printout lists 1 saved fee sheet item(s), its total `S$2400` equals the Bill of the panel (Yes), and no total-only confirm box appeared. The picture is the HTML of the module's print answer re-rendered in a browser page, because the real printout goes to the printer dialog.

![printout](screenshots/67-s48-physio-above-sublimit-printout.png)
<!-- END step:S48 -->

<!-- BEGIN step:claim-s48 -->
<a id="step-129"></a>
### Step 129: S48: the insurer finds the claim by the token on the bill (OmniSyn Screen 4), straight through, settlement instructed by OmniSyn

**System:** OmniSyn back-office, Screen 4 (Claims Decision Engine).

**Pair 67, OmniSyn side.** Shows the result of [step 67](#step-67) (OpenEMR).

OmniSyn web app, Screen 4, the claim queue and the page of one claim. The insurer takes up the claim of S48 (step 67). **Input:** the claim queue filtered by Source `OPENEMR`, with the search box holding the patient token that the capture read from the printout of step 67 (the bill); the token narrows the list to the claims of the patient, and the claim of S48 is picked among them by the estimate number printed on the bill (the claim reference of the row). The claim is ADVISORY and, by the limit of its claim type and the open tasks, expected to go straight through: the clinic finalises the claim (the finaliser's session; the claim page has no Finalise button, so the capture sends the same finalise request that the product sends after an in-page check, made on the check page of the OmniSyn web app, which this walkthrough does not use); OmniSyn proposes an outcome, routes the claim without an assessor and instructs settlement itself. No decision is given. **Output:** the page of the claim in the state SETTLEMENT_INSTRUCTED, framed on the "Lifecycle" card (events FINALISED, PROPOSED and SETTLEMENT_INSTRUCTED, the last one by the system) with the settlement instruction below it. The stored status of the claim and the accident status are the same as before.

Observed in the capture of 2026-12-25:

- The insurer searched the claim queue (Source `OPENEMR`) for the token `SYN-P05`, read from the printout of step 67 (the bill). The claim `CLM-33` (reference from the result panel) is row 2 of 5 on the page (5 claims matched).
- The claim page shows member `SYN-P05`, type `PERSONAL_ACCIDENT`, source `OPENEMR`, status `ADVISORY` (the API status; the OmniSyn screen shows its own display label for a status), claimable total 2400 and known total 2400. The panel of step 67 showed status `ADVISORY`, settlement total 2400 and Bill 2400; the claim equals the panel in token, status, type, source and both totals: yes. The scenario expects `ADVISORY`.
- No decision was recorded on the claim before this step: yes.
- Finalise: `clerk.tan` (CLINIC_CLERK) finalised the claim; OmniSyn proposed `ADJUST` and routed it `STRAIGHT_THROUGH`: "Clean claim within the straight-through limit: no assessor needed". The stamp is `AUD-20261226-000212`. OmniSyn instructed settlement itself: template `SI-06`, instructed amount 1500.
- The claim page ends in the state `SETTLEMENT_INSTRUCTED`; recorded events: FINALISED (clerk.tan, CLINIC_CLERK), PROPOSED (omnisyn, SYSTEM), SETTLEMENT_INSTRUCTED (omnisyn, SYSTEM). The output picture is framed on the Lifecycle card.
- No lifecycle action changes the check: the stored status was `ADVISORY` before and `ADVISORY` after; the accident status was `none` before and `none` after.
- Requests sent by this step: finalise 1, first decision 0, second approval 0; other writes: 0. Sessions re-established in this step after OmniSyn signed the demo user out for idle time (sign-in requests are not writes): none.

![input](screenshots/129-omnisyn-claim-s48-physio-above-sublimit-input.png)

![output](screenshots/129-omnisyn-claim-s48-physio-above-sublimit-output.png)
<!-- END step:claim-s48 -->

## OmniSyn after the whole run

The two steps below have no single OpenEMR step in front of them. They are read-only views of OmniSyn that were taken after all the task decisions and claim decisions of the run, so each one links back to the steps it summarises.

<!-- BEGIN step:queue-after-decisions -->
<a id="step-130"></a>
### Step 130: The work queue after the four task decisions (OmniSyn Screen 6, read only)

**System:** OmniSyn back-office, Screen 6 (Human-in-the-Loop Work Queue).

**Whole-run view.** Summarises [step 22](#step-22), [step 29](#step-29) and [step 31](#step-31).

OmniSyn web app, Screen 6, the work queue after the four task decisions (read only: no decision is given here). **Input:** the top of the page with the tile row (Pending decisions, Held claim value, "Decided, last N days", Referred to MOM). **Output:** the "Pending queue" card. **The queue is empty.** OmniSyn lists only the tasks that are still pending, and the four tasks the capture created (the tasks the checks of S34, S38, S39 and S40 made, decided in steps 22 (one), 29 (two) and 31 (one)) are all decided, so nothing is waiting on a person: the page says "Nothing is waiting on a person." The OmniSyn database has no other task, because it was started with no demo history. The output picture shows the card with the empty message. The pictures do not show the decisions; the decisions are in steps 22, 29 and 31 and in the audit rows of the last step of this section. The task references of the four decided tasks are listed below, from the record.

Observed in the capture of 2026-12-25:

- The queue is empty: 0 tasks are pending, and the page says "Nothing is waiting on a person.". The tiles read (observed): Pending decisions `0`, "Decided, last 7 days" `4` (window 7 days), Held claim value: "Nothing is held.". The pictures therefore do not show the decisions.
- The tasks decided in steps 22, 29 and 31: `HITL-20261225-0001` (S34, CONFIRM_ACCIDENT, APPROVED), `HITL-20261225-0002` (S38, MOM_RULING, DECLINED), `HITL-20261225-0003` (S39, MEDICAL_OFFICER, DECLINED), `HITL-20261225-0004` (S40, ADJUSTER_REVIEW, APPROVED). Any of them still pending: none.
- Decision requests sent by this step: 0; other writes: 0.

![input](screenshots/130-omnisyn-queue-after-decisions-input.png)

![output](screenshots/130-omnisyn-queue-after-decisions-output.png)
<!-- END step:queue-after-decisions -->

<!-- BEGIN step:audit-after-decisions -->
<a id="step-131"></a>
### Step 131: The decisions in the audit trail (OmniSyn Screen 3, read only)

**System:** OmniSyn back-office, Screen 3 (Governance and Audit Trail).

**Whole-run view.** Summarises [step 22](#step-22), [step 29](#step-29), [step 31](#step-31), [step 92](#step-92), [step 98](#step-98), [step 99](#step-99), [step 117](#step-117), [step 122](#step-122) and [step 126](#step-126).

OmniSyn web app, Screen 3, the audit trail (read only). **Input:** the audit table filtered by the action `ADJUDICATION_DECLINED`. **Output:** the table filtered by `ADJUDICATION_APPROVED`. The rows of `CLAIM_FINALISED`, `SECOND_APPROVAL_CONFIRMED` and `ADJUDICATION_HELD` and the four rows of `HITL_APPROVED` and `HITL_DECLINED` (the task decisions of steps 22, 29 and 31) are read from the table in the same way and checked against the decisions of the steps above; they have no picture of their own. The capture identifies the rows of the run by the audit references its claim steps recorded, and reports how many other rows of each type the trail holds (the number was observed, not assumed).

Observed in the capture of 2026-12-25:

- Chain status: Chain intact.
- Claim lifecycle, rows of the audit trail by action. The rows of the run are told from any other row by the audit references the claim steps recorded (each one found with the right type and actor, 6 of 6 first decisions): `CLAIM_FINALISED` 45 row(s) of this run (45 recorded by the claim steps), 0 other row(s) in the trail (observed); `ADJUDICATION_APPROVED` 2 row(s) of this run (2 recorded by the claim steps), 0 other row(s) in the trail (observed); `ADJUDICATION_HELD` 1 row(s) of this run (1 recorded by the claim steps), 0 other row(s) in the trail (observed); `ADJUDICATION_DECLINED` 3 row(s) of this run (3 recorded by the claim steps), 0 other row(s) in the trail (observed); `SECOND_APPROVAL_CONFIRMED` 5 row(s) of this run (5 recorded by the claim steps), 0 other row(s) in the trail (observed).
- Task decisions, the rows written by the user that decided: `HITL_APPROVED` 2 row(s) (2 expected; 0 other row(s) in the trail, observed), `HITL_DECLINED` 2 row(s) (2 expected; 0 other row(s) in the trail, observed).
- Decision requests sent by this step: 0; other writes: 0.

![input](screenshots/131-omnisyn-audit-after-decisions-input.png)

![output](screenshots/131-omnisyn-audit-after-decisions-output.png)
<!-- END step:audit-after-decisions -->

## Coverage of CLERK_PARITY.md

**Not captured.** Two behaviours that the module [README](../../../interface/modules/custom_modules/oe-module-omnisyn/README.md) describes were not captured and are not shown by any screenshot here: (1) role refusal: a user with no mapped role (including a superuser) gets no request and no event; (2) the "Reset demo" refusal (HTTP 409) while logged in as a demo user: step 40 was run as `admin` only. Step 20 (S41 and ERR-28) is a gap by design and has no OmniSyn result.

<!-- BEGIN coverage -->
[`CLERK_PARITY.md`](../../../interface/modules/custom_modules/oe-module-omnisyn/docs/CLERK_PARITY.md) has 57 scenario rows (41 R reproducible, 14 P partial, 2 G gap). Of the 57 rows, 43 captured in a step of their own, 7 performed with the OmniSyn back-office, 3 partly performed, 2 gaps by design, 2 covered by the mechanism of another captured row, without screenshots of their own. Every scenario that the Demo scenario dropdown lists (51) has a step with screenshots in this walkthrough. Every id appears once, with the class of that file.

| Id | Patient | Class | Coverage |
|---|---|---|---|
| S01 | SYN-P01 | R | Captured, step 05. The insurer's view of the claim: step 79 |
| S02 | SYN-P01 | R | Captured, step 06. The insurer's view of the claim: step 80 |
| S03 | SYN-P01 | R | Captured, step 07. The insurer's view of the claim: step 81 |
| S04 | SYN-P01 | R | Captured, step 41. The insurer's view of the claim: step 103 |
| S05 | SYN-P01 | R | Captured, step 42. The insurer's view of the claim: step 104 |
| S06 | SYN-P01 | R | Captured, step 43. The insurer's view of the claim: step 105 |
| S07 | SYN-P01 | R | Captured, step 44. The insurer's view of the claim: step 106 |
| S08 | SYN-P09 | R | Captured, step 09 (also covers ERR-14). The insurer's view of the claim: step 83 |
| S09 | SYN-P03 | R | Captured, step 46. The insurer's view of the claim: step 108 |
| S10 | SYN-P03 | R | Captured, step 12. The insurer's view of the claim: step 86 |
| S11 | SYN-P03 | R | Captured, step 45. The insurer's view of the claim: step 107 |
| S12 | SYN-P05 | R | Captured, step 13. The insurer's view of the claim: step 87 |
| S13 | SYN-P02 | R | Captured, step 47. The insurer's view of the claim: step 109 |
| S14 | SYN-P04 | R | Captured, step 48. The insurer's view of the claim: step 110 |
| S15 | SYN-P04 | R | Captured, step 49. The insurer's view of the claim: step 111 |
| S16 | SYN-P07 | R | Captured, step 50. The insurer's view of the claim: step 112 |
| S17 | SYN-P08 | R | Captured, step 51. The insurer's view of the claim: step 113 |
| S18 | SYN-P06 | R | Captured, step 08. The insurer's view of the claim: step 82 |
| S19 | SYN-P01 | R | Captured, step 52. The insurer's view of the claim: step 114 |
| S20 | SYN-P01 | R | Captured, step 53. The insurer's view of the claim: step 115 |
| S21 | SYN-P03 | R | Captured, step 54. The insurer's view of the claim: step 116 |
| S22 | SYN-P01 | P | Partly performed, steps 32 and 34, the e-LOG request, approval and final bill are Not performed (module has no such call): the fee-sheet check is step 32 and step 34 only shows the e-LOG desk read only. The insurer's view of the claim: step 101 |
| S23 | SYN-P12 | R | Captured, step 55. The insurer's view of the claim: step 117 |
| S24 | SYN-P11 | R | Captured, step 56. The insurer's view of the claim: step 118 |
| S25 | SYN-P03 | R | Captured, step 14. The insurer's view of the claim: step 88 |
| S26 | SYN-P01 | P | Partly performed, steps 33 and 34, the e-LOG request, approval and final bill are Not performed (module has no such call): the fee-sheet check is step 33 and step 34 only shows the e-LOG desk read only. The insurer's view of the claim: step 102 |
| S27 | SYN-P07 | R | Captured, step 57. The insurer's view of the claim: step 119 |
| S28 | SYN-P03 | R | Captured, step 58. The insurer's view of the claim: step 120 |
| S29 | SYN-P05 | R | Captured, step 59. The insurer's view of the claim: step 121 |
| S30 | SYN-P13 | R | Captured, step 60. The insurer's view of the claim: step 122 |
| S31 | SYN-P14 | R | Captured, step 15. The insurer's view of the claim: step 89 |
| S32 | SYN-P14 | R | Captured, step 61. The insurer's view of the claim: step 123 |
| S33 | SYN-P15 | P | Captured, step 17. The insurer's view of the claim: step 91 |
| S34 | SYN-P06 | P | Performed with the OmniSyn back-office, steps 21-22. The insurer's view of the claim: step 94 |
| S35 | SYN-P06 | P | Captured, step 23 (it relies on the confirm-accident answer of step 22). The insurer's view of the claim: step 95 |
| S36 | SYN-P06 | P | Performed with the OmniSyn back-office, steps 24 and 26 (now matches the fixture). The insurer's view of the claim: step 96 |
| S37 | SYN-P06 | P | Performed with the OmniSyn back-office, steps 25 and 26. The insurer's view of the claim: step 97 |
| S38 | SYN-P06 | P | Performed with the OmniSyn back-office, steps 27 and 29. The insurer's view of the claim: step 98 |
| S39 | SYN-P06 | P | Performed with the OmniSyn back-office, steps 28 and 29. The insurer's view of the claim: step 99 |
| S40 | SYN-P06 | P | Performed with the OmniSyn back-office, steps 30-31. The insurer's view of the claim: step 100 |
| S41 | SYN-P06 | G | Gap by design, step 20 |
| S42 | SYN-P10 | R | Captured, step 62. The insurer's view of the claim: step 124 |
| S43 | SYN-P16 | R | Captured, step 63. The insurer's view of the claim: step 125 |
| S44 | SYN-P01 | R | Captured, step 16 (now matches the fixture). The insurer's view of the claim: step 90 |
| S45 | SYN-P01 | R | Captured, step 64. The insurer's view of the claim: step 126 |
| S46 | SYN-P05 | R | Captured, step 65. The insurer's view of the claim: step 127 |
| S47 | SYN-P05 | R | Captured, step 66. The insurer's view of the claim: step 128 |
| S48 | SYN-P05 | R | Captured, step 67. The insurer's view of the claim: step 129 |
| ERR-03 | SYN-P01 | R | Same mechanism as S02 (step 06), not captured |
| ERR-14 | SYN-P09 | R | Same mechanism as S08 (step 09), not captured |
| ERR-15 | SYN-P04 | R | Captured, step 10. The insurer's view of the claim: step 84 |
| ERR-18 | SYN-P01 | R | Captured, step 11. The insurer's view of the claim: step 85 |
| ERR-25 | SYN-P14 | P | Captured, step 18 (REFERRED, Save not blocked). The insurer's view of the claim: step 92 |
| ERR-27 | SYN-P06 | P | Performed with the OmniSyn back-office, steps 21-22 |
| ERR-28 | SYN-P06 | G | Gap by design, step 20 |
| REPLAY | SYN-P01 | P | Partly performed, steps 37-39, a same-key replay is Not performed (module has no such call): the late delivery by the module outbox retry under the stored key is performed and evidenced by the settings-page count and hand-recorded SQL counts, not by an OmniSyn screen |
| UNPRICED | SYN-P01 | P | Captured, step 19 (UNPRICED, the panel printed ERR-05 with its message). The insurer's view of the claim: step 93 |
<!-- END coverage -->

Other Screen 8 features of that file: the patient attribute editor is a gap (only `age` and `residency` are synced) and is not performed (the plugin simulator is never used here); the outage control and "Not checked" list is reproducible and is shown in step 37 (fail open) and step 39.

## Divergence notes

<!-- BEGIN divergence -->
All dates below are the capture dates recorded in `capture/observed.json`.

| Step | Id | Class | Expected (walkthrough) | Recorded live (2026-12-14) | Observed in this capture |
|---|---|---|---|---|---|
| 05 | S01 | R | CLEARED | same as expected | `CLEARED` |
| 06 | S02 | R | BLOCKED | same as expected | `BLOCKED`, error codes ERR-03 |
| 07 | S03 | R | ADVISORY | same as expected | `ADVISORY`, error codes ERR-17, ERR-01 |
| 08 | S18 | R | STATUTORY_OVERRIDE | same as expected | `STATUTORY_OVERRIDE`, error codes ERR-09 |
| 09 | S08 | R | BLOCKED | same as expected | `BLOCKED`, error codes ERR-14 |
| 10 | ERR-15 | R | BLOCKED | same as expected | `BLOCKED`, error codes ERR-15 |
| 11 | ERR-18 | R | BLOCKED | same as expected | `BLOCKED`, error codes ERR-18 |
| 12 | S10 | R | ADVISORY | same as expected | `ADVISORY`, error codes ERR-12 |
| 13 | S12 | R | CLEARED | same as expected | `CLEARED` |
| 14 | S25 | R | ADVISORY | same as expected | `ADVISORY`, error codes ERR-08 |
| 15 | S31 | R | ADVISORY | same as expected | `ADVISORY`, error codes ERR-23 |
| 16 | S44 | R | CLEARED | same as expected | `CLEARED` |
| 17 | S33 | P | CLEARED | same as expected | `CLEARED` |
| 18 | ERR-25 | P | REFERRED | same as expected | `REFERRED`, error codes ERR-25 |
| 19 | UNPRICED | P | UNPRICED | same as expected | `UNPRICED`, error codes ERR-05 |
| 21 | S34 | P | BLOCKED | same as expected | `BLOCKED`, error codes ERR-27 |
| 23 | S35 | P | CLEARED (corporate 450) | same as expected | `CLEARED`, corporate 450, cash 0 |
| 24 | S36 | P | ADVISORY (corporate 3500, cash 1500) | same as expected | `ADVISORY`, error codes ERR-29, corporate 3500, cash 1500 |
| 25 | S37 | P | ADVISORY (corporate 0) | same as expected | `ADVISORY`, error codes ERR-30, corporate 0, cash 1670 |
| 27 | S38 | P | REFERRED | same as expected | `REFERRED`, error codes ERR-31 |
| 28 | S39 | P | REFERRED | same as expected | `REFERRED`, error codes ERR-32 |
| 30 | S40 | P | ADVISORY (corporate 180) | same as expected | `ADVISORY`, error codes ERR-33, corporate 180, cash 0 |
| 32 | S22 | P | CLEARED | same as expected | `CLEARED` |
| 33 | S26 | P | CLEARED | same as expected | `CLEARED` |
| 41 | S04 | R | CLEARED | same as expected | `CLEARED` |
| 42 | S05 | R | CLEARED | same as expected | `CLEARED` |
| 43 | S06 | R | CLEARED | same as expected | `CLEARED` |
| 44 | S07 | R | ADVISORY | same as expected | `ADVISORY`, error codes ERR-05 |
| 45 | S11 | R | ADVISORY | CLEARED (fixture ADVISORY) | `ADVISORY`, error codes ERR-11 |
| 46 | S09 | R | CLEARED | same as expected | `CLEARED` |
| 47 | S13 | R | ADVISORY | same as expected | `ADVISORY`, error codes ERR-06 |
| 48 | S14 | R | CLEARED | ADVISORY (ERR-36) (fixture CLEARED) | `CLEARED` |
| 49 | S15 | R | ADVISORY | same as expected | `ADVISORY`, error codes ERR-36 |
| 50 | S16 | R | ADVISORY | same as expected | `ADVISORY`, error codes ERR-36 |
| 51 | S17 | R | ADVISORY | CLEARED (fixture ADVISORY) | `ADVISORY`, error codes ERR-04 |
| 52 | S19 | R | CLEARED | ADVISORY (ERR-41) (fixture CLEARED) | `CLEARED` |
| 53 | S20 | R | ADVISORY | same as expected | `ADVISORY`, error codes ERR-34 |
| 54 | S21 | R | ADVISORY | same as expected | `ADVISORY`, error codes ERR-17 |
| 55 | S23 | R | CLEARED | BLOCKED (ERR-27) (fixture CLEARED) | `CLEARED` |
| 56 | S24 | R | ADVISORY | same as expected | `ADVISORY` |
| 57 | S27 | R | CLEARED | same as expected | `CLEARED` |
| 58 | S28 | R | ADVISORY | same as expected | `ADVISORY`, error codes ERR-17 |
| 59 | S29 | R | ADVISORY | CLEARED (fixture ADVISORY) | `ADVISORY`, error codes ERR-35 |
| 60 | S30 | R | ADVISORY | same as expected | `ADVISORY` |
| 61 | S32 | R | CLEARED | same as expected | `CLEARED` |
| 62 | S42 | R | ADVISORY | same as expected | `ADVISORY`, error codes ERR-07 |
| 63 | S43 | R | CLEARED | BLOCKED (ERR-27) (fixture CLEARED) | `CLEARED` |
| 64 | S45 | R | ADVISORY | same as expected | `ADVISORY`, error codes ERR-37 |
| 65 | S46 | R | CLEARED | ADVISORY (ERR-41) (fixture CLEARED) | `CLEARED` |
| 66 | S47 | R | ADVISORY | same as expected | `ADVISORY`, error codes ERR-34 |
| 67 | S48 | R | ADVISORY | same as expected | `ADVISORY`, error codes ERR-37 |

The "Recorded live (2026-12-14)" column compares the status of the module's recorded live run (`docs/evidence/clerk-parity-live-2026-12-14.json`, the status it records, codes in brackets) with the engine fixture status that this walkthrough expects, for steps 41 and later (the first 40 rows keep the meaning they had: "same as expected" unless a divergence is recorded in scenarios.json): "same as expected" when they are equal, "not recorded" when that file has no entry for the id. The recorded run differs from the fixture for S11, S14, S17, S19, S23, S29, S43, S46. These are differences between the 2026-12-14 recorded run and the engine fixture, not between this capture and the fixture: this capture (2026-12-25) observed S11 `ADVISORY`, S14 `CLEARED`, S17 `ADVISORY`, S19 `CLEARED`, S23 `CLEARED`, S29 `ADVISORY`, S43 `CLEARED`, S46 `CLEARED`.

- **S33** (step 17, history): fixture `CLEARED`. History, not an open divergence. Before OmniSyn PR #27 (2026-12-15) the engine compared `primary_diagnosis` by exact string (`prepost.ts`, "(c) diagnosis match") against the seeded admission `K80.2 gallstones`, while the module sends the bare code by design, so the live API answered `ADVISORY` ERR-21 for `K80.2` and `K80.20` (live on 2026-12-14, and, as recorded by the person running the capture (not preserved in observed.json or the screenshots), a capture earlier on 2026-12-15 on a stack built from OmniSyn main at efa07c5 answered `ADVISORY` ERR-21; `K80.2 gallstones` and no diagnosis gave `CLEARED`). These earlier probe results were read through the OmniSyn debug simulator in the probes of 2026-12-15 (`POST /sim/plugin/check`). Upstream issue OmnisynSG/omnisyn-poc#26 (https://github.com/OmnisynSG/omnisyn-poc/issues/26) was fixed by PR #27 (https://github.com/OmnisynSG/omnisyn-poc/pull/27): the ERR-21 diagnosis check now compares the ICD-10 code part, matching on the 3-character category plus prefix extension, so a bare `K80.20` matches the admission `K80.2 gallstones`. S33 was first observed CLEARED on OmniSyn main at 27c1043a20 (the commit that carried PR #27) and was observed again on the capture whose commit is named in the group L provenance line (a descendant of 27c1043a20; typed in by hand, not recorded by the script). It matches the fixture. The earlier `ADVISORY` is history only; the module was not changed. **Observed here: `CLEARED`.**
- **S41 and ERR-28** are not run: see step 20.
<!-- END divergence -->

### What was and was not checked

<!-- BEGIN checked -->
| Step | Id | Status word observed | Expected codes (fixture) | Codes printed on the panel |
|---|---|---|---|---|
| 06 | S02 | `BLOCKED` | ERR-03 | ERR-03 |
| 07 | S03 | `ADVISORY` | ERR-17, ERR-01 | ERR-17, ERR-01 |
| 08 | S18 | `STATUTORY_OVERRIDE` | ERR-09 | ERR-09 |
| 09 | S08 | `BLOCKED` | ERR-14 | ERR-14 |
| 10 | ERR-15 | `BLOCKED` | ERR-15 | ERR-15 |
| 11 | ERR-18 | `BLOCKED` | ERR-18 | ERR-18 |
| 12 | S10 | `ADVISORY` | ERR-12 | ERR-12 |
| 14 | S25 | `ADVISORY` | ERR-08 | ERR-08 |
| 15 | S31 | `ADVISORY` | ERR-23 | ERR-23 |
| 18 | ERR-25 | `REFERRED` | ERR-25 | ERR-25 |
| 19 | UNPRICED | `UNPRICED` | ERR-05 | ERR-05 |
| 21 | S34 | `BLOCKED` | ERR-27 | ERR-27 |
| 24 | S36 | `ADVISORY` | ERR-29 | ERR-29 |
| 25 | S37 | `ADVISORY` | ERR-30 | ERR-30 |
| 27 | S38 | `REFERRED` | ERR-31 | ERR-31 |
| 28 | S39 | `REFERRED` | ERR-32 | ERR-32 |
| 30 | S40 | `ADVISORY` | ERR-33 | ERR-33 |
| 44 | S07 | `ADVISORY` | ERR-05 | ERR-05 |
| 47 | S13 | `ADVISORY` | ERR-06 | ERR-06 |
| 49 | S15 | `ADVISORY` | ERR-36 | ERR-36 |
| 50 | S16 | `ADVISORY` | ERR-36 | ERR-36 |
| 51 | S17 | `ADVISORY` | ERR-04 | ERR-04 |
| 53 | S20 | `ADVISORY` | ERR-34 | ERR-34 |
| 54 | S21 | `ADVISORY` | ERR-17 | ERR-17 |
| 58 | S28 | `ADVISORY` | ERR-17 | ERR-17 |
| 59 | S29 | `ADVISORY` | ERR-35 | ERR-35 |
| 62 | S42 | `ADVISORY` | ERR-07 | ERR-07 |
| 64 | S45 | `ADVISORY` | ERR-37 | ERR-37 |
| 66 | S47 | `ADVISORY` | ERR-34 | ERR-34 |
| 67 | S48 | `ADVISORY` | ERR-37 | ERR-37 |

The capture reads the status word on the panel (`data-omnisyn-status`) for every fee-sheet step and the error codes from the full text of the panel, which prints the codes of the answer ("OmniSyn codes: ..."). The last column lists the codes read from the panel; "none read from the panel" would mean the panel text held no code.
<!-- END checked -->

- The capture masks every secret value it knows, including the short default admin password `pass`; that word is therefore also replaced where it appears in ordinary prose in a few screenshots (steps 22 and 39 show masks in the middle of a sentence). The screenshots were not edited.
- Each scenario sends one check, with a pause between checks. On the shared demo API the usage is shared and persists; on a local OmniSyn stack it stays local.
- Steps 01 to 04, 20, 35, 36, 38 and 40 have no OmniSyn status; the back-office steps (22, 26, 29, 31, 34 and 39) read OmniSyn screens, not a status.

### What was not verified

The usage rows behind S36 and S44 (the reason their visit is dated 2026-11-27), the probe values of S33 (taken on the build before OmniSyn PR #27), S36 and S44 (read through the OmniSyn debug simulator on 2026-12-15), the outbox counts and the delivery time of steps 37 and 38 came from manual, read-only probes (the debug simulator) and queries of the local OmniSyn and OpenEMR databases. This folder does not reproduce them; the screenshots and `observed.json` do not contain them. A reader can repeat them (counts and non-secret columns only; run `psql` as the compose database user of the OmniSyn stack, and `mysql` on the OpenEMR database):

```sql
-- OmniSyn database: S36, the usage rows of the cap
select accident_ref, paid_by, amount_sgd, note, created_at from ops.wica_usage where accident_ref = 'WICA-P06-CAP' order by usage_id;
-- OmniSyn database: S44, the personal accident draws
select accident_ref, policy_id, amount_sgd, created_at from ops.pa_usage where accident_ref = 'PA-ACC-P01-S44' order by usage_id;
-- OpenEMR database: the outbox of steps 37 and 38
select id, reason, attempts, next_attempt_at, recorded_at, created_at from omnisyn_outbox order by id;
```

After the delivery the outbox row stays in the table, marked recorded (`recorded_at` set), until Reset demo deletes it; the settings page counts only unrecorded rows.

## Cleanup

The scenarios write a visit (encounter) per patient and billing lines. The capture deletes the code lines of an earlier run before each scenario, and ends with "Reset demo" (step 40), which deletes the demo patients and everything recorded for them and creates them again (patient ids may change; the `SYN-Pxx` tokens do not). To clean by hand: log in as `admin`, open the module's settings page, scroll to "Reset demo", type `RESET DEMO` and press the button.

To remove everything, including the stack: `sudo -n docker compose -p omnisyn-walkthrough down --volumes` (run in the module's `docker/` directory; it deletes the stack's database and files).

The failure injection of step 37 temporarily changes the stored base URL and the script restores it in a `finally` block (step 38 does it in the normal flow). If the capture is killed in between, open the settings page and put the base URL back.

## Regenerate the screenshots

Run on a fresh stack (see "Every re-run (fresh volumes)"), from the capture folder. The groups run on their own, in this order: H, J, A, B, I, C, D, E, G, L, K, F (H and J first, on a fresh stack, before any other group; L runs after G on the same pair; K is left out of the default run and is started by hand on its own fresh stacks):

```bash
cd docs/omnisyn/walkthrough/capture
npm install
export PLAYWRIGHT_CHROMIUM_PATH=/path/to/chrome      # optional
export OPENEMR_BASE_URL=http://localhost:3102
export OPENEMR_ADMIN_USER=admin OPENEMR_ADMIN_PASSWORD=<the stack's admin password>
export OMNISYN_WEB_URL=<the OmniSyn web app> OMNISYN_WEB_USER=<demo user> OMNISYN_WEB_PASSWORD=<only without the dropdown>
for g in H J A B I C D E G L F; do node capture.mjs --group "$g" || break; done      # or CAPTURE_GROUPS=B node capture.mjs
# group K on its own fresh stacks (it is not in the default run): node capture.mjs --group K
node render-readme.mjs --prune-stale     # fills the observed values of this README from observed.json
node render-readme.mjs --check           # verifies links, images and coverage
```

- Groups: H the two dated visits (S44 step 16 and S36 step 24 by their place in this README; run first, before A), J the two dated visits of the later-added scenarios (S29 step 59 and S46 step 65; run right after H), A setup (steps 01 to 04), B core (05 to 08), I the other later-added dropdown scenarios (steps 41 to 67 except 59 and 65; run after B and before C, because S11 and then S09 must come before S10 and S25), C clerk fields (09 to 16), D edge statuses (17 to 19), E gap (20), G class P extras (21 to 34), L the insurer in OmniSyn (79 to 131; run after G and before F; the claim found by the token of the bill for every fee scenario, the insurer's decision on every claim that is not CLEARED, then the queue and the audit trail; it needs the OmniSyn web variables and the records of the groups before it), K the trail from the dropdown to the OmniSyn records (68 to 78; run after G and before F; it needs the admin login and the OmniSyn web variables), F admin (35 to 40). Re-runnable on the same stack state: A, B, D (step 19 creates its site-local code only when it is missing), E. Not re-runnable without fresh volumes: H (S44, S36), J (dated visits, the shared accident policy), I (CDMP balances, the shared accident policy), C, G (accident references, decided tasks), L (one decision per claim, which cannot be repeated), K (one check and one visit per patient, a held claim; do not run G and K on one OmniSyn database) and F (base URL, reset). Groups I and J need only the clerk login, like B; group K also needs the admin login and the OmniSyn web variables.
- Group letters changed in this revision: S44 and S36 moved from groups C and G to group H (the dated visits); steps 41 and later are new groups I and J, appended after step 40 so that steps 01 to 40 keep their numbers. Anything keyed on the group letter of those two steps must follow `capture/scenarios.json`. Group D needs `OPENEMR_ADMIN_PASSWORD` (with `OPENEMR_ADMIN_USER`) as well as group F, because step 19 creates its site-local code as admin.
- `node capture.mjs --check` validates `scenarios.json` against the seeded catalogue with no network call.
- **How the fee sheet is filled.** For every fee step whose id the "Demo scenario" dropdown lists (the ids of the module's `data/demo_scenarios.json`), the capture chooses the scenario in the dropdown like a clerk: it selects the option, accepts the browser's confirm dialog (the text is recorded), waits until the lock and the reload are over, then reads the page back (claim type, care setting, gross, "More OmniSyn fields", oncology rows, code lines) and compares it with `capture/scenarios.json`. A difference is a `PROBLEM` line and exit code 1. A step the dropdown does not list (the failure-injection step 37, and UNPRICED while the site-local code does not exist) is filled by hand through the code search, and S41, the gap step, adds no code at all (the capture only sets a claim type and opens "More OmniSyn fields"); `filledBy` in `observed.json` says which way each step went. `CAPTURE_FILL=manual` forces the by-hand way for every step, as the earlier captures did; the default is `CAPTURE_FILL=dropdown`. A listed scenario that the page does not offer is an error, never a silent fall back.
- **The dropdown shots.** Group A also photographs the dropdown itself on the visit of `SYN-P01` (closed, expanded list, S01 chosen, S03 chosen after it, and the locked state with a slowed-down form submit) into `screenshots-dropdown/`, as listed under `dropdownDemo` in `capture/scenarios.json`; nothing is checked there. The confirm text, the lines before and after each choice and the toolbar styling (`dropdownDemo` and `styling`) are recorded at the top level of `capture/observed.json`, next to the step records. A group A run needs the stack to offer the dropdown (`OMNISYN_SEED_DEMO=1`); a missing dropdown stops the run with exit code 1. The locked-state shot (D5) is taken with the window grown to the height of the page, so that the toolbar and the status area are both in the picture; the run measures that the busy text and the toolbar lie inside the visible area and records it (`busyShot`, `busyTextInViewport` in `dropdownDemo`). The shot is optional: if the busy text cannot be seen, or lies outside the picture, the picture is not kept, the run records why and the README says so.
- Without `OPENEMR_BASE_URL` the script prints its usage and exits 2 before any network call. It also exits 2 for an unknown group, for group G, L, K or F without `OMNISYN_WEB_URL` and `OMNISYN_WEB_USER`, and for group D, K or F without the admin login.
- Every group merges its records into `capture/observed.json` by step id, so a run of one group never drops another group's records. A step that fails stops the run with the step id and a non-zero exit code; the other groups are untouched.
- Exit codes: 0 every step matched, 1 a step differed or failed, 2 missing configuration. The script exits 1 when the observed status of a non-divergent step differs from the expected one (S36, S44, S29 and S46 are checked strictly, on a visit dated 2026-11-27); a step marked divergent in `scenarios.json` (none now) would record the observed status instead, and a step marked `reportOnly` (none now: it would be a step with no recorded expectation anywhere) records the observed status and asserts nothing. It also exits 1 when the panel text of step 18 does not contain the ERR-25 message "Another payer has already settled this bill in full", when the Date of Service of a dated visit cannot be set or does not show after the save, and when the site-local code of step 19 cannot be created. It also exits 1 when the description or fee shown on the fee sheet for a code is not the seeded one, when a code is not found, and when a task of group G is not found or is not the task that the Check of its scenario created, or when a claim step of group L finds a claim that already carries a decision, whose figures differ from the panel, or whose decision changes the stored status or the accident.
- The outbox row counts of steps 37 and 38 are read with SQL by whoever runs the capture (counts only) and recorded with `node record-outbox.mjs --step replay-late-1 --waiting 1` (also `--delivered`, `--failed`); run `render-readme.mjs` again afterwards.
- Verification: the acceptance checker validates this README text against `capture/observed.json` and the recorded oracles and validates the PNG structure; the image content (what each screenshot shows) is verified by reviewers opening the images, not by an automated check.
- The scenario facts are in `capture/scenarios.json`; the record of the last run is `capture/observed.json` (statuses, error codes, panel text, code lines, task references, counts; no secret).

### Regenerate the PDF

<!-- BEGIN pdf-regenerate -->
Run from the capture folder (no stack and no secret needed; it reads only `PLAYWRIGHT_CHROMIUM_PATH`, default `~/.cache/ms-playwright/chromium-1255/chrome-linux64/chrome`). The script stops with a non-zero exit code when a picture the README names is missing; `--check` only verifies that every picture exists.

```bash
cd docs/omnisyn/walkthrough/capture
node render-readme.mjs --prune-stale   # refresh the README first
node make-pdf.mjs --check              # every referenced picture exists
node make-pdf.mjs                      # prints, reads the page count with pdfinfo, updates the README note and prints again until it is stable
node make-pdf.mjs --verify             # no write: the PDF page count must equal the README note (exit 1 otherwise)
```

The note in the README holds the page count of the PDF it is printed into, so `make-pdf.mjs` closes the loop itself: it prints, reads the count with `pdfinfo` (poppler-utils; the script stops if it is missing), writes a differing count into the `pdf.pages` key of `readme-text.json`, runs `node render-readme.mjs` and prints again, at most 3 prints. Only the date in `pdf.printedOn` is still set by hand.
<!-- END pdf-regenerate -->
