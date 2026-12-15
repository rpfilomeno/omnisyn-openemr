# OmniSyn module: step-by-step test walkthrough

This walkthrough lets you reproduce, from the OpenEMR fee sheet, the clerk scenarios that the OmniSyn module supports. For every scenario it shows what to enter (an **input** screenshot: the fee-sheet code lines and the filled OmniSyn panel) and what OmniSyn answers (an **output** screenshot: the badge, banner or dialog). The checks in the last capture were answered by a local OmniSyn stack (see "Which OmniSyn API to point at"). The scenario facts (codes, gross amount, claim type, optional fields, expected status) come from the OmniSyn fixture `scenarios_43.json`, the module's [`docs/CLERK_PARITY.md`](../../../interface/modules/custom_modules/oe-module-omnisyn/docs/CLERK_PARITY.md) and its recorded live run [`docs/evidence/clerk-parity-live-2026-12-14.json`](../../../interface/modules/custom_modules/oe-module-omnisyn/docs/evidence/clerk-parity-live-2026-12-14.json).

Everything here is synthetic: the patients are `SYN-P01` to `SYN-P16` and the logins are demo accounts. **The scenarios write rows**: each patient gets one visit (encounter) for the day, and a code added on the fee sheet is stored as a billing line at once. Use only a throwaway stack, never one that holds real data (see "Cleanup").

Screenshots were captured on 2026-12-15 with the script in [`capture/`](capture/) (see "Regenerate the screenshots"). There are 50 PNG files; the largest is 295 KB and together they are 8073 KB.

## Credentials review

Variable names only. No value is written in this folder, and the capture script reads its settings from the process environment and never prints, types or stores a secret.

| Variable | Who reads it | What it holds |
|---|---|---|
| `OMNISYN_BASE_URL`, `OMNISYN_INTEGRATION_ID`, `OMNISYN_INTEGRATION_KEY` | the stack's one-shot provisioning service (see the module README, "Provisioning from the environment") | the OmniSyn API address, integration id and integration key. They are exported in the shell that starts the stack and passed to compose by bare name. The capture script never reads them. |
| `OMNISYN_SEED_DEMO=1` | the stack | seeds the 16 demo patients, the CPT4 codes and the demo users, and shows the "Reset demo" section |
| `OMNISYN_DEMO_LOGIN_PICKER=1` | the stack | shows the "Demo accounts" dropdown on the login page (username only) |
| `OMNISYN_DEMO_PASSWORD` | the stack (optional) and the script (optional) | the demo password; unset means the documented default `demo` |
| `OE_PASS` | the stack (optional) | the `admin` password of the stack; unset means the documented default `pass` |
| `OPENEMR_BASE_URL` | the script (required) | the base URL of the throwaway stack, for example `http://localhost:3102`; unset prints usage and exits 2 before any network call |
| `OPENEMR_ADMIN_USER`, `OPENEMR_ADMIN_PASSWORD` | the script (optional) | the admin login for group F; if either is unset, group F is skipped and reported as not captured |
| `PLAYWRIGHT_CHROMIUM_PATH` | the script (optional) | path of a Chromium binary |
| `HTTP_PORT`, `HTTPS_PORT` | compose | published ports of the stack |

Logins that exist on the stack:

| Login | Password | Used for |
|---|---|---|
| `demo_clerk` | `demo` (documented default, public) | groups A to E, through the login-page dropdown |
| `demo_doctor`, `demo_billing` | `demo` | exist, not used by the capture |
| `admin` | `pass` (documented default of the compose file) | group F only |

Not available: the admin login of any other, shared demo deployment is not in the environment used for this capture, which is one reason the walkthrough runs on its own throwaway stack (there the settings page, Test connection, the failure injection and Reset demo can be shown). The integration key is write only: the settings page never shows it, and the capture never types it. The settings screenshots hide the OmniSyn base URL and integration id.

## Which OmniSyn API to point at

The module needs an OmniSyn API that knows its integration id. Two options:

1. **The shared demo API.** Its integration must be registered first. If the module answers `HTTP_401` (Test connection says "check the integration id and key"), the integration id is unknown or the key is wrong; someone with OmniSyn super-user access must register the integration. Scenarios also draw on shared usage rows there (see S44).
2. **A local OmniSyn stack** from <https://github.com/OmnisynSG/omnisyn-poc>. This is what the last capture used.
   - Clone it and start it: `sudo -n docker compose -p <name> up --build --detach` (ports through `API_PORT` and `WEB_PORT`).
   - Create the integration with the repository's CLI: `integration:create <id> "SYN-<name>"`. The name must start with `SYN-`. The key is printed once; keep it in your shell or an env file outside the repository, never in this folder.
   - The module accepts plain http only for `localhost` (otherwise https). When OpenEMR runs in Docker, `localhost` is the OpenEMR container itself, so the API must appear there. Use a bridge: join the OmniSyn network with `sudo -n docker network connect <omnisyn network> <openemr container>`, then run `sudo -n docker run -d --network container:<openemr container> alpine/socat TCP-LISTEN:8090,bind=127.0.0.1,fork TCP:<omnisyn api container>:8090`, and set the module's base URL to `http://localhost:8090`.
   - Provision the OpenEMR stack with that base URL, the integration id and the key (`OMNISYN_BASE_URL`, `OMNISYN_INTEGRATION_ID`, `OMNISYN_INTEGRATION_KEY`), or enter them on the settings page.

### Fresh start with a local OmniSyn stack

A fresh OmniSyn database drops the integration, so a full fresh start of both stacks goes in this order:

```bash
# 1. OmniSyn: fresh database, rebuilt
cd <omnisyn-poc clone>
sudo -n docker compose -p <name> down --volumes
sudo -n docker compose -p <name> up --build --detach
# 2. create the integration again (the key is printed once; export it, do not write it into the repository)
#    run the repository's CLI: integration:create <id> "SYN-<name>"
# 3. OpenEMR: fresh volumes with the NEW key (provisioning never overwrites an already stored key,
#    so the OpenEMR volumes must be fresh too): follow "Every re-run (fresh volumes)" above
# 4. the bridge, because the OpenEMR container was created again
sudo -n docker network connect <omnisyn network> <openemr container>
sudo -n docker run -d --network container:<openemr container> alpine/socat TCP-LISTEN:8090,bind=127.0.0.1,fork TCP:<omnisyn api container>:8090
```

The old socat sidecar belongs to the removed container's network namespace; remove it (`sudo -n docker rm -f <old sidecar>`) before starting the new one.

A local stack starts with a fresh database seeded with synthetic history, so some statuses can differ from the 2026-12-14 shared-demo evidence; this README records what was observed.

## Prerequisites and stack bring-up

Run the docker commands from the module's `docker/` directory (`interface/modules/custom_modules/oe-module-omnisyn/docker`). Docker needs `sudo -n`. Pick free ports first (`ss -ltn` shows the busy ones); the examples use `3102` (HTTP) and `3103` (HTTPS).

### Why a fresh volume for every full run

Start every full run, and every capture, on fresh volumes:

- Each scenario writes rows. A patient gets one visit per day, and a code added on the fee sheet is stored at once as a billing line, so running the steps again on the same stack duplicates the lines and can change the status.
- S44 (accident reference) is first run only: the usage draw persists on the OmniSyn side, so the same reference answers differently on a second run.
- Step 03 assumes the patient has no visit yet (otherwise OpenEMR opens the existing visit and shows no New Encounter form).
- The seed sets ages, birth dates and so the birthday popup relative to the day it ran.

### First start

```bash
cd interface/modules/custom_modules/oe-module-omnisyn/docker
export OMNISYN_BASE_URL OMNISYN_INTEGRATION_ID OMNISYN_INTEGRATION_KEY      # values from your own source, never from this repository
export OMNISYN_SEED_DEMO=1 OMNISYN_DEMO_LOGIN_PICKER=1
sudo -n --preserve-env HTTP_PORT=3102 HTTPS_PORT=3103 docker compose -p omnisyn-walkthrough up --detach
sudo -n docker compose -p omnisyn-walkthrough wait omnisyn-provision          # exit 0 = provisioned
```

The first start installs OpenEMR and takes several minutes. Do not use `up --detach --wait` (compose reports the finished one-shot service as an error). `--preserve-env` keeps the exported variables across `sudo`; the compose file passes them to the containers by bare name. Then install the capture dependency once (`cd docs/omnisyn/walkthrough/capture && npm install`, the only dependency is `playwright-core`) and open `http://localhost:3102/` to follow the steps by hand: the login page shows the "Demo accounts" dropdown.

### Every re-run (fresh volumes)

```bash
cd interface/modules/custom_modules/oe-module-omnisyn/docker
sudo -n docker compose -p omnisyn-walkthrough down --volumes                  # deletes this stack's database and files
export OMNISYN_BASE_URL OMNISYN_INTEGRATION_ID OMNISYN_INTEGRATION_KEY
export OMNISYN_SEED_DEMO=1 OMNISYN_DEMO_LOGIN_PICKER=1
sudo -n --preserve-env HTTP_PORT=3102 HTTPS_PORT=3103 docker compose -p omnisyn-walkthrough up --detach
sudo -n docker compose -p omnisyn-walkthrough wait omnisyn-provision          # exit 0 = provisioned
```

If you use a local OmniSyn stack, see "Fresh start with a local OmniSyn stack" below first: its key changes when it is reset, and provisioning never overwrites an already stored key.

Alternative: the compose file has its own token mechanism that wipes the volumes when the container is created again, see [`Resetting the volumes on deploy`](../../../interface/modules/custom_modules/oe-module-omnisyn/README.md#resetting-the-volumes-on-deploy) in the module README: `OMNISYN_RESET_VOLUMES=$(date +%s) sudo -n --preserve-env docker compose -p omnisyn-walkthrough up --detach --force-recreate`. **Demo only: changing the token irreversibly deletes the database, the sites folder and the logs of that project.** "Reset demo" on the settings page (step 25) only deletes the demo patients and their rows; it is not a fresh volume (visits of other patients, users' changes and the stored settings stay).

## Capture status of the last run

Fee-sheet scenarios of groups B and C that ran: 13. Observed status equal to the expected one: 12. Check skipped, no OmniSyn status returned: 0. Unexpected differences from the expected status: S44. Recorded divergences reproduced: ERR-25, UNPRICED. S33 did not reproduce (observed CLEARED, the fixture value). The checks were answered by a local OmniSyn stack (see "Which OmniSyn API to point at"). All observed statuses are listed under "Divergence notes".


## A. Setup

Log in as the clerk, find a demo patient, open the visit and open the Fee Sheet. These four steps are shown once, with `SYN-P01`; every later step starts the same way with its own patient.


### Step 01: Log in as demo_clerk

Open the login page. Choose `demo_clerk` in the "Demo accounts" dropdown (it fills the user name), type the demo password and press Login. The OpenEMR main screen opens.

![input](screenshots/01-login-picker-input.png)

![output](screenshots/01-login-picker-output.png)

### Step 02: Find the patient

Type the patient token (`SYN-P01`) in the search box at the top and press Enter. The patient finder lists the patient `Synthetic P01`; click it to open the dashboard. (Patient ids equal the `Pxx` number on a fresh seed, but they change after "Reset demo"; always search by the `SYN-Pxx` token.)

![input](screenshots/02-patient-search-input.png)

![output](screenshots/02-patient-search-output.png)

### Step 03: Open a visit (New Encounter)

Press the `+` (New Encounter) button next to "Select Encounter". Choose the visit category "Office Visit", type a reason and press Save. A patient has one visit per day: if one already exists, OpenEMR opens it instead of showing the form, and the walkthrough reuses it.

![input](screenshots/03-new-encounter-input.png)

![output](screenshots/03-new-encounter-output.png)

### Step 04: Open the Fee Sheet and see the OmniSyn toolbar

In the visit, open the "Administrative" menu and choose "Fee Sheet". Below the code section the fee sheet now carries the OmniSyn toolbar: the **Check with OmniSyn** button, the claim type, care setting and gross SGD inputs, and the collapsed "More OmniSyn fields" part. The OmniSyn answer appears under the toolbar. If the toolbar does not appear, the logged-in user has no mapped OmniSyn role or the module is off (see the module README).

Every scenario below needs a rendering provider before a code search or a Save: pick one under "Select Providers" (the capture uses "Doctor, Demo"). Add a code line by choosing the code type (CPT4), typing the code (for example `1B`) in "Search for Additional Codes", pressing Search and choosing the code in the result list.

![input](screenshots/04-fee-sheet-toolbar-input.png)

![output](screenshots/04-fee-sheet-toolbar-output.png)

## B. Core statuses

The statuses every clerk meets first. Patient and codes are given at each step.

Notes for all steps of groups B to D:

- **Birthday popup.** The seeded patients have today's date as birthday, so a "Happy Birthday" popup covers the dashboard, and the `+` New Encounter button, when you first open a patient. Close it before you continue (steps 02 and 03).
- **Badge text.** A `CLEARED` answer shows the badge "OmniSyn: OK"; every other status shows "OmniSyn: <STATUS>".
- **Leftover lines.** A code added on the fee sheet is stored at once. If you run a step again on the same visit, the earlier line is still there: tick its Delete box and press Save to remove it, or (preferred) start from fresh volumes (see "Every re-run (fresh volumes)"). Add each code through "Search for Additional Codes", where step 05 first does it.
- **Rendering provider.** Save needs a rendering provider and the check does not (steps 05, 09, 10, 11, 13 to 16, 18 and 19 ran the check with the provider unselected). The page reloads after a code search and the dropdown can show "-- Please Select --" again, so select it again when you press Save. What the screenshots show, per step (read from every input and output picture; the input and the output picture of a step show the same state):
  - **"* Doctor, Demo" selected:** steps 06, 07, 08, 12, 17, 20, 21 and 24.
  - **"-- Please Select --" (unselected):** steps 05, 09, 10, 11, 13, 14, 15, 16, 18 and 19.
- **Steps without a code line.** Steps whose scenario has no procedure code (08, 13, 14, 16, 17, 19, 21) send only panel fields, so the fee-sheet code table is empty in their screenshots by design. Step 18 also tries to add an ICD10 diagnosis, which this stack cannot find.

### Step 05: S01: cleared with no corrections

Patient `SYN-P01`. Fee-sheet line: CPT4 `1B`. Panel: Care setting `DAY_SURGERY`, Gross SGD `2200`. Press **Check with OmniSyn**.

Expected (class R): `CLEARED`.

Observed in the capture of 2026-12-15: `CLEARED`.

![input](screenshots/05-s01-cleared-input.png)

![output](screenshots/05-s01-cleared-output.png)

### Step 06: S02: screening colonoscopy under the age gate (ERR-03)

Patient `SYN-P01`. Fee-sheet line: CPT4 `2C`. Panel: Care setting `DAY_SURGERY`, Gross SGD `1600`. "More OmniSyn fields": Screening = `Yes`. Press **Save** (the check runs first).

Expected (class R): `BLOCKED`, error codes ERR-03. Save is blocked and the page stays.

Observed in the capture of 2026-12-15: `BLOCKED`, error codes ERR-03.

Save is blocked: the dialog appears and the page stays; "Go back" closes the dialog.

![input](screenshots/06-s02-screening-blocked-input.png)

![output](screenshots/06-s02-screening-blocked-output.png)

### Step 07: S03: unbundling pair, two corrections

Patient `SYN-P01`. Fee-sheet lines: CPT4 `2C`, CPT4 `3A`. Panel: Care setting `DAY_SURGERY`, Gross SGD `4800`. Press **Check with OmniSyn**.

Expected (class R): `ADVISORY`, error codes ERR-01, ERR-17.

Observed in the capture of 2026-12-15: `ADVISORY` (status word only: the panel printed no error code, so the expected ERR-01, ERR-17 was not observed).

![input](screenshots/07-s03-unbundling-advisory-input.png)

![output](screenshots/07-s03-unbundling-advisory-output.png)

### Step 08: S38: disputed work injury, Save is not blocked

Patient `SYN-P06`. Panel: Claim type `WORK_INJURY`, Gross SGD `800`. "More OmniSyn fields": Accident reference = `WICA-P06-DISPUTED`. No fee-sheet code line: this scenario sends no procedure code, so the code table is empty. Press **Check with OmniSyn** first (the REFERRED badge stays on the page), then press **Save**.

Expected (class P): `REFERRED`, error codes ERR-31. Save is not blocked: the page goes on to save.

Observed in the capture of 2026-12-15: `REFERRED` (status word only: the panel printed no error code, so the expected ERR-31 was not observed).

Pressing Save is not blocked: the check runs, shows the badge and the page then goes on to save and leaves for the encounter Summary within a moment. The output screenshot shows the badge after pressing Save, because the capture script holds the page in place (it cancels the form submit; it records that the Save was submitted). A reader sees the badge for a longer time by pressing Check first.

![input](screenshots/08-s38-disputed-referred-input.png)

![output](screenshots/08-s38-disputed-referred-output.png)

### Step 09: S18: statutory override

Patient `SYN-P06`. Fee-sheet line: CPT4 `5A`. Panel: Care setting `DAY_SURGERY`, Gross SGD `3800`. Press **Check with OmniSyn**.

Expected (class R): `STATUTORY_OVERRIDE`, error codes ERR-09.

Observed in the capture of 2026-12-15: `STATUTORY_OVERRIDE` (status word only: the panel printed no error code, so the expected ERR-09 was not observed).

![input](screenshots/09-s18-statutory-override-input.png)

![output](screenshots/09-s18-statutory-override-output.png)

## C. Clerk fields

Scenarios that need the optional "More OmniSyn fields" (a claim type first shows the group that belongs to it).

### Step 10: S08 and ERR-14: minor without a guardian

Patient `SYN-P09`. Fee-sheet line: CPT4 `3B`. Panel: Care setting `DAY_SURGERY`, Gross SGD `6200`. Press **Check with OmniSyn**.

Expected (class R): `BLOCKED`, error codes ERR-14.

Observed in the capture of 2026-12-15: `BLOCKED`, error codes ERR-14.

![input](screenshots/10-s08-minor-no-guardian-input.png)

![output](screenshots/10-s08-minor-no-guardian-output.png)

### Step 11: ERR-15: named doctor

Patient `SYN-P04`. Fee-sheet line: CPT4 `2B`. Panel: Gross SGD `210`. "More OmniSyn fields": Named doctor = `Yes`. Press **Check with OmniSyn**.

Expected (class R): `BLOCKED`, error codes ERR-15.

Observed in the capture of 2026-12-15: `BLOCKED`, error codes ERR-15.

![input](screenshots/11-err15-named-doctor-input.png)

![output](screenshots/11-err15-named-doctor-output.png)

### Step 12: ERR-18: approved e-LOG amount

Patient `SYN-P01`. Fee-sheet line: CPT4 `2B`. Panel: Gross SGD `6200`. "More OmniSyn fields": Approved e-LOG SGD = `4800`. Press **Check with OmniSyn**.

Expected (class R): `BLOCKED`, error codes ERR-18.

Observed in the capture of 2026-12-15: `BLOCKED`, error codes ERR-18.

![input](screenshots/12-err18-approved-log-input.png)

![output](screenshots/12-err18-approved-log-output.png)

### Step 13: S10: CDMP scheme, single chronicity, not the enrolled clinic

Patient `SYN-P03`. Panel: Gross SGD `110`. "More OmniSyn fields": Scheme = `CDMP`, CDMP chronicity = `SINGLE`, Enrolled clinic = `No`. No fee-sheet code line: this scenario sends no procedure code, so the code table is empty. Press **Check with OmniSyn**.

Expected (class R): `ADVISORY`, error codes ERR-12.

Observed in the capture of 2026-12-15: `ADVISORY` (status word only: the panel printed no error code, so the expected ERR-12 was not observed).

![input](screenshots/13-s10-cdmp-input.png)

![output](screenshots/13-s10-cdmp-output.png)

### Step 14: S12: specialist outpatient with a polyclinic referral

Patient `SYN-P05`. Panel: Claim type `SOC_OUTPATIENT`, Gross SGD `580`. "More OmniSyn fields": Referral source = `POLYCLINIC`, Service = `SCAN`. No fee-sheet code line: this scenario sends no procedure code, so the code table is empty. Press **Check with OmniSyn**.

Expected (class R): `CLEARED`.

Observed in the capture of 2026-12-15: `CLEARED`.

![input](screenshots/14-s12-referral-input.png)

![output](screenshots/14-s12-referral-output.png)

### Step 15: S25: pre-existing exclusion

Patient `SYN-P03`. Fee-sheet line: CPT4 `4A`. Panel: Care setting `DAY_SURGERY`, Gross SGD `5200`. "More OmniSyn fields": Pre-existing exclusion = `Yes`. Press **Check with OmniSyn**.

Expected (class R): `ADVISORY`, error codes ERR-08.

Observed in the capture of 2026-12-15: `ADVISORY` (status word only: the panel printed no error code, so the expected ERR-08 was not observed).

![input](screenshots/15-s25-exclusion-input.png)

![output](screenshots/15-s25-exclusion-output.png)

### Step 16: S31: oncology with three line items

Patient `SYN-P14`. Panel: Claim type `ONCOLOGY`, Care setting `OUTPATIENT`. "Oncology line items", one row each: CDL_DRUG 2000, CDL_DRUG 800, SERVICE 700. No fee-sheet code line: this scenario sends no procedure code, so the code table is empty. Press **Check with OmniSyn**.

Expected (class R): `ADVISORY`, error codes ERR-23, ERR-22.

Observed in the capture of 2026-12-15: `ADVISORY` (status word only: the panel printed no error code, so the expected ERR-23, ERR-22 was not observed).

The advisory text of this step is incomplete on purpose of the module: the drug name and cancer type are never sent (see the R-row limits in `CLERK_PARITY.md`), so OmniSyn cannot name the drug (the text reads "... is not on the Cancer Drug List" without a drug).

![input](screenshots/16-s31-oncology-lines-input.png)

![output](screenshots/16-s31-oncology-lines-output.png)

### Step 17: S44: personal accident with an accident reference (first run only)

Patient `SYN-P01`. Panel: Claim type `PERSONAL_ACCIDENT`, Gross SGD `1350`. "More OmniSyn fields": Accident flag = `NON_WORKPLACE`, Days since accident = `1`, Accident reference = `PA-ACC-P01-S44`, Service type = `CONSULT`. No fee-sheet code line: this scenario sends no procedure code, so the code table is empty. Press **Check with OmniSyn**.

Expected (class R): `CLEARED`.

Observed in the capture of 2026-12-15: `ADVISORY`.

![input](screenshots/17-s44-accident-reference-input.png)

![output](screenshots/17-s44-accident-reference-output.png)

## D. Recorded divergences

Three scenarios where the live OmniSyn API answered differently from the reference fixture on 2026-12-14 (see "Divergence notes"). They are recorded, not fixed.

### Step 18: S33: pre and post admission (recorded divergence)

Patient `SYN-P15`. Fee-sheet line: ICD10 `K80.2`. Panel: Claim type `PRE_POST`, Gross SGD `640`. "More OmniSyn fields": Admission reference = `OMN-EP-ADM-2026-001`. Press **Check with OmniSyn**.

Expected (class P): `CLEARED`. **Recorded live divergence:** the OmniSyn fixture expects `CLEARED`; the live API answered `ADVISORY` (ERR-21) on 2026-12-14 (see "Divergence notes").

Observed in the capture of 2026-12-15: `CLEARED`.

![input](screenshots/18-s33-diagnosis-divergence-input.png)

![output](screenshots/18-s33-diagnosis-divergence-output.png)

### Step 19: ERR-25: other payer paid in full (recorded divergence)

Patient `SYN-P14`. Panel: Claim type `COB`, Gross SGD `5200`. "More OmniSyn fields": Service class = `SPECIALIST`, Other payer paid SGD = `5200`. No fee-sheet code line: this scenario sends no procedure code, so the code table is empty. Press **Check with OmniSyn**.

Expected (class P): `BLOCKED`, error codes ERR-25. **Recorded live divergence:** the OmniSyn fixture expects `BLOCKED`; the live API answered `REFERRED` (ERR-25) on 2026-12-14 (see "Divergence notes").

Observed in the capture of 2026-12-15: `REFERRED` (status word only: the panel printed no error code, so the expected ERR-25 was not observed).

![input](screenshots/19-err25-cob-divergence-input.png)

![output](screenshots/19-err25-cob-divergence-output.png)

### Step 20: UNPRICED: code 7C (recorded divergence)

Patient `SYN-P01`. Fee-sheet line: CPT4 `7C`. Panel: Gross SGD `4800`. Press **Check with OmniSyn**.

Expected (class P): `UNPRICED`. **Recorded live divergence:** the OmniSyn fixture expects `UNPRICED`; the live API answered `CLEARED` on 2026-12-14 (see "Divergence notes").

Observed in the capture of 2026-12-15: `CLEARED`.

![input](screenshots/20-unpriced-divergence-input.png)

![output](screenshots/20-unpriced-divergence-output.png)

## E. Gap by design

A scenario the fee sheet cannot reproduce by design.

### Step 21: S41 and ERR-28: no identity field exists

S41 and ERR-28 send a patient name and an NRIC to OmniSyn and expect the engine to refuse them. The module cannot send them: `BodyAllowList` and the PHI guard make identity in a payload impossible from OpenEMR, and no panel input exists for them. The input screenshot shows the fee sheet of `SYN-P06` with the toolbar; the output screenshot shows the panel with the claim type `SOC_OUTPATIENT`, which opens the most groups (general, specialist outpatient, accident): there is no name or NRIC field. Nothing is sent, so no status exists. The recorded result of the raw payload, outside the module, is HTTP 422 with ERR-28 and PHI_REFUSED (see `CLERK_PARITY.md`, "Live evidence"). Not run live from the fee sheet.

![input](screenshots/21-s41-no-identity-fields-input.png)

![output](screenshots/21-s41-no-identity-fields-output.png)

## F. Admin (isolated stack only)

Needs the `admin` login of the throwaway stack (documented default, see "Credentials review"). Run last, because "Reset demo" deletes and re-creates the demo patients. If no admin login is available, group F is not captured: the capture script skips it and says so.

### Step 22: Settings page (key field is write only)

Log in as `admin` and open the module's settings page (Administration, Modules, Manage Modules, the OmniSyn "Configure" button). The input screenshot is the top of the page, the output screenshot the bottom. The Base URL and Integration id fields are hidden in the pictures. The **Integration key** field is empty and write only: the text under it says "A key is set. Leave blank to keep it." The role mapping table, the TOSP code type (`CPT4`), the residency field and the "Reset demo" section are on the page.

![input](screenshots/22-settings-page-input.png)

![output](screenshots/22-settings-page-output.png)

### Step 23: Test connection

Press **Test connection** (it is enabled while the module is switched on). The page asks OmniSyn through the module and shows the result next to the button: a success text, or "Could not reach OmniSyn" with a reason code. The admin's own ACL group must map to a role (the demo role map maps `Administrators` to CLINIC_DOCTOR), otherwise no request is sent.

The input screenshot shows the same settings view as the output of step 22, scrolled to the buttons: the "before" state is the page with nothing next to the Test connection button. Click the button; the result text appears beside it (output screenshot).

![input](screenshots/23-test-connection-input.png)

![output](screenshots/23-test-connection-output.png)

### Step 24: Fail open: OmniSyn unreachable

This step was captured as `admin`, not as a demo user (the top menu in its screenshots shows Modules and Admin): changing the Base URL is admin-only setup, and the fee sheet of the step is opened in a second browser session so that the settings session stays valid.

Fail open means a Save is never held up when OmniSyn cannot be reached. To show it on a throwaway stack: on the settings page set the Base URL to a closed local port (`http://localhost:1`, accepted because http is allowed for localhost), leave the key field empty and press Save. Then open a fee sheet, add a code, fill the panel and press **Save**. The OmniSyn check cannot reach the server, the page shows the badge "OmniSyn: not checked" with a reason, and the Save goes on. Finally put the original Base URL back on the settings page. The capture script does exactly this and restores the stored base URL in a `finally` block; if the script is killed, restore the URL by hand. The input screenshot is the filled fee sheet, the output screenshot is the page after Save (the capture stops the page from leaving so the badge stays visible; the script records that the Save was submitted). After the restore, the circuit breaker may keep the module quiet for its cooldown (60 s by default) after repeated failures.

![input](screenshots/24-fail-open-input.png)

![output](screenshots/24-fail-open-output.png)

### Step 25: Reset demo

Last step, because it deletes the demo patients with everything recorded for them (visits, billing lines) and creates them again; patient ids may change. On the settings page, scroll to "Reset demo", type the words `RESET DEMO` and press the red **Reset demo** button; confirm the browser question. The result page lists counts only. While you are logged in as a demo user the reset is refused: use `admin`.

![input](screenshots/25-reset-demo-input.png)

![output](screenshots/25-reset-demo-output.png)

## Coverage of CLERK_PARITY.md

**Not captured.** Two behaviours that the module [README](../../../interface/modules/custom_modules/oe-module-omnisyn/README.md) describes were not captured and are not shown by any screenshot here: (1) role refusal: a user with no mapped role (including a superuser) gets no request and no event; (2) the "Reset demo" refusal (HTTP 409) while logged in as a demo user: step 25 was run as `admin` only. Step 21 (S41 and ERR-28) is a gap by design and has no OmniSyn result.

[`CLERK_PARITY.md`](../../../interface/modules/custom_modules/oe-module-omnisyn/docs/CLERK_PARITY.md) has 57 scenario rows (41 R reproducible, 14 P partial, 2 G gap). One representative per mechanism is captured; the rest are mapped here. Every id appears once, with the class of that file.

| Id | Patient | Class | Coverage |
|---|---|---|---|
| S01 | SYN-P01 | R | Captured, step 05 |
| S02 | SYN-P01 | R | Captured, step 06 |
| S03 | SYN-P01 | R | Captured, step 07 |
| S04 | SYN-P01 | R | Same mechanism as S01 (step 05), not captured |
| S05 | SYN-P01 | R | Same mechanism as S01 (step 05), not captured |
| S06 | SYN-P01 | R | Same mechanism as S02 (step 06), not captured |
| S07 | SYN-P01 | R | Same mechanism as S01 (step 05), not captured |
| S08 | SYN-P09 | R | Captured, step 10 (also covers ERR-14) |
| S09 | SYN-P03 | R | Same mechanism as S10 (step 13), not captured |
| S10 | SYN-P03 | R | Captured, step 13 |
| S11 | SYN-P03 | R | Same mechanism as S10 (step 13), not captured |
| S12 | SYN-P05 | R | Captured, step 14 |
| S13 | SYN-P02 | R | Same mechanism as S12 (step 14), not captured |
| S14 | SYN-P04 | R | Same mechanism as S12 (step 14), not captured |
| S15 | SYN-P04 | R | Same mechanism as ERR-15 (step 11), not captured |
| S16 | SYN-P07 | R | Same mechanism as S12 (step 14), not captured |
| S17 | SYN-P08 | R | Same mechanism as S10 (step 13), not captured |
| S18 | SYN-P06 | R | Captured, step 09 |
| S19 | SYN-P01 | R | Same mechanism as S44 (step 17), not captured |
| S20 | SYN-P01 | R | Same mechanism as S44 (step 17), not captured |
| S21 | SYN-P03 | R | Same mechanism as S01 (step 05), not captured |
| S22 | SYN-P01 | P | Outside OpenEMR: the fee-sheet check equals S01 (step 05); the extra step happens in OmniSyn or e-LOG |
| S23 | SYN-P12 | R | Same mechanism as S44 (step 17), not captured |
| S24 | SYN-P11 | R | Same mechanism as S12 (step 14), not captured |
| S25 | SYN-P03 | R | Captured, step 15 |
| S26 | SYN-P01 | P | Outside OpenEMR: the fee-sheet check equals S01 (step 05); the extra step happens in OmniSyn or e-LOG |
| S27 | SYN-P07 | R | Same mechanism as S01 (step 05), not captured |
| S28 | SYN-P03 | R | Same mechanism as S01 (step 05), not captured |
| S29 | SYN-P05 | R | Same mechanism as S02 (step 06), not captured |
| S30 | SYN-P13 | R | Same mechanism as S01 (step 05), not captured |
| S31 | SYN-P14 | R | Captured, step 16 |
| S32 | SYN-P14 | R | Same mechanism as ERR-25 (step 19), not captured |
| S33 | SYN-P15 | P | Captured, step 18 |
| S34 | SYN-P06 | P | Outside OpenEMR: the fee-sheet check equals S38 (step 08); the extra step happens in OmniSyn or e-LOG |
| S35 | SYN-P06 | P | Outside OpenEMR: the fee-sheet check equals S38 (step 08); the extra step happens in OmniSyn or e-LOG |
| S36 | SYN-P06 | P | Outside OpenEMR: the fee-sheet check equals S38 (step 08); the extra step happens in OmniSyn or e-LOG |
| S37 | SYN-P06 | P | Outside OpenEMR: the fee-sheet check equals S38 (step 08); the extra step happens in OmniSyn or e-LOG |
| S38 | SYN-P06 | P | Captured, step 08 |
| S39 | SYN-P06 | P | Outside OpenEMR: the fee-sheet check equals S38 (step 08); the extra step happens in OmniSyn or e-LOG |
| S40 | SYN-P06 | P | Outside OpenEMR: the fee-sheet check equals S38 (step 08); the extra step happens in OmniSyn or e-LOG |
| S41 | SYN-P06 | G | Captured, step 21 (gap by design) |
| S42 | SYN-P10 | R | Same mechanism as S01 (step 05), not captured |
| S43 | SYN-P16 | R | Same mechanism as S44 (step 17), not captured |
| S44 | SYN-P01 | R | Captured, step 17 |
| S45 | SYN-P01 | R | Same mechanism as S44 (step 17), not captured |
| S46 | SYN-P05 | R | Same mechanism as S44 (step 17), not captured |
| S47 | SYN-P05 | R | Same mechanism as S44 (step 17), not captured |
| S48 | SYN-P05 | R | Same mechanism as S44 (step 17), not captured |
| ERR-03 | SYN-P01 | R | Same mechanism as S02 (step 06), not captured |
| ERR-14 | SYN-P09 | R | Same mechanism as S08 (step 10), not captured |
| ERR-15 | SYN-P04 | R | Captured, step 11 |
| ERR-18 | SYN-P01 | R | Captured, step 12 |
| ERR-25 | SYN-P14 | P | Captured, step 19 |
| ERR-27 | SYN-P06 | P | Outside OpenEMR: the fee-sheet check equals S38 (step 08); the extra step happens in OmniSyn or e-LOG |
| ERR-28 | SYN-P06 | G | Gap by design, same as S41 (step 21), not run |
| REPLAY | SYN-P01 | P | Outside OpenEMR: the fee-sheet check equals S01 (step 05); the extra step happens in OmniSyn or e-LOG |
| UNPRICED | SYN-P01 | P | Captured, step 20 |


Other Screen 8 features of that file: the patient attribute editor is a gap (only `age` and `residency` are synced); the outage control and "Not checked" list is reproducible and is shown in step 24 (fail open).

## Divergence notes

All dates below are the capture date 2026-12-15 unless another date is given.

| Step | Id | Class | Expected | Recorded live (2026-12-14) | Observed in this capture |
|---|---|---|---|---|---|
| 05 | S01 | R | CLEARED | same as expected | `CLEARED` |
| 06 | S02 | R | BLOCKED | same as expected | `BLOCKED`, error codes ERR-03 |
| 07 | S03 | R | ADVISORY | same as expected | `ADVISORY` |
| 08 | S38 | P | REFERRED | same as expected | `REFERRED` |
| 09 | S18 | R | STATUTORY_OVERRIDE | same as expected | `STATUTORY_OVERRIDE` |
| 10 | S08 | R | BLOCKED | same as expected | `BLOCKED`, error codes ERR-14 |
| 11 | ERR-15 | R | BLOCKED | same as expected | `BLOCKED`, error codes ERR-15 |
| 12 | ERR-18 | R | BLOCKED | same as expected | `BLOCKED`, error codes ERR-18 |
| 13 | S10 | R | ADVISORY | same as expected | `ADVISORY` |
| 14 | S12 | R | CLEARED | same as expected | `CLEARED` |
| 15 | S25 | R | ADVISORY | same as expected | `ADVISORY` |
| 16 | S31 | R | ADVISORY | same as expected | `ADVISORY` |
| 17 | S44 | R | CLEARED | same as expected | `ADVISORY` |
| 18 | S33 | P | CLEARED | ADVISORY | `CLEARED` |
| 19 | ERR-25 | P | BLOCKED | REFERRED | `REFERRED` |
| 20 | UNPRICED | P | UNPRICED | CLEARED | `CLEARED` |


- **S33** (step 18): the OmniSyn fixture expects `CLEARED`; the recorded run on the shared demo API (2026-12-14) answered `ADVISORY` with ERR-21 (probable cause, not proven: OmniSyn compares `primary_diagnosis` by exact string with the admission value `K80.2 gallstones` while the module sends the code only). **Observed here: `CLEARED`, the fixture's value; the recorded divergence did not reproduce on the local OmniSyn stack.** Read this with care: the stack has no ICD10 code set, so the search for `K80.2` finds nothing, no diagnosis line is on the fee sheet and the payload has no `primary_diagnosis`; the service date is the visit date (today), not 2026-11-22; and the local OmniSyn database is a fresh seed. So the step does not prove or disprove the probable cause.
- **ERR-25** (step 19): fixture `BLOCKED`, recorded live `REFERRED` with the same error code (probably fixture grading). **Observed here: `REFERRED`, as recorded.**
- **UNPRICED** (step 20): fixture `UNPRICED`, recorded live `CLEARED` (corp 4800): code `7C` now prices. **Observed here: `CLEARED` with corporate 4800, as recorded.**
- **S44** (step 17): fixture and recorded run `CLEARED`. **Observed here: `ADVISORY`** (the panel says only part of the medical sub-limit of the personal accident policy remains and the rest falls outside the benefit). This is a non-divergent step that differs from its expectation on its first run: the local OmniSyn history for `SYN-P01` is not the shared demo's, so the policy balances differ. It is recorded, not corrected; the capture script prints a warning, not a failure, for this step because accident-reference usage draws persist on the OmniSyn side and change the answer on any re-run.
- **S41 and ERR-28** are not run: see step 21.

### What was and was not checked

The checker of the capture script read the status word on the panel (`data-omnisyn-status`) for every step. Error codes were verified only where the panel prints them. In the screenshots the only place a code is printed is the item line of the blocking dialog of the four `BLOCKED` steps (06, 10, 11, 12). For every other step the panel shows corrections text and amounts but no `ERR-` code, so `observedErrors` is empty in `capture/observed.json` for them and only the status word was observed. The expected codes below come from the OmniSyn fixture and were not observed:

| Step | Id | Status word observed | Expected codes (fixture, not observed) |
|---|---|---|---|
| 06 | S02 | `BLOCKED` | ERR-03, observed in the dialog |
| 07 | S03 | `ADVISORY` | ERR-01, ERR-17 |
| 08 | S38 | `REFERRED` | ERR-31 |
| 09 | S18 | `STATUTORY_OVERRIDE` | ERR-09 |
| 10 | S08 | `BLOCKED` | ERR-14, observed in the dialog |
| 11 | ERR-15 | `BLOCKED` | ERR-15, observed in the dialog |
| 12 | ERR-18 | `BLOCKED` | ERR-18, observed in the dialog |
| 13 | S10 | `ADVISORY` | ERR-12 |
| 15 | S25 | `ADVISORY` | ERR-08 |
| 16 | S31 | `ADVISORY` | ERR-23, ERR-22 |
| 19 | ERR-25 | `REFERRED` | ERR-25 (the claim line shows the rule name `OTHER_PAYER_ALREADY_PAID`, not the code) |

Steps 05, 14, 17, 18, 20: the fixture expects no error code, and none was printed. Steps 01 to 04, 21, 22, 23 and 25 have no OmniSyn status; step 24 shows the badge "not checked" with NETWORK_ERROR.
- Each scenario sends one check, with a pause between checks. On the shared demo API the usage is shared and persists; on a local OmniSyn stack it stays local.

## Cleanup

The scenarios write a visit (encounter) per patient and billing lines. The capture deletes the code lines of an earlier run before each scenario, and ends with "Reset demo" (step 25), which deletes the demo patients and everything recorded for them and creates them again (patient ids may change; the `SYN-Pxx` tokens do not). To clean by hand: log in as `admin`, open the module's settings page, scroll to "Reset demo", type `RESET DEMO` and press the button.

To remove everything, including the stack: `sudo -n docker compose -p omnisyn-walkthrough down --volumes` (run in the module's `docker/` directory; it deletes the stack's database and files).

The failure injection of step 24 temporarily changes the stored base URL and restores it in a `finally` block. If the capture is killed in between, open the settings page and put the base URL back.

## Regenerate the screenshots

```bash
cd docs/omnisyn/walkthrough/capture
npm install
export PLAYWRIGHT_CHROMIUM_PATH=/path/to/chrome      # optional
OPENEMR_BASE_URL=http://localhost:3102 \
OPENEMR_ADMIN_USER=admin OPENEMR_ADMIN_PASSWORD=<the stack's admin password> \
node capture.mjs
```

- Without `OPENEMR_BASE_URL` the script prints its usage and exits 2 before any network call.
- Without `OPENEMR_ADMIN_USER` and `OPENEMR_ADMIN_PASSWORD`, group F (steps 22 to 25) is skipped and listed as not captured.
- `CAPTURE_ONLY=fee` runs groups A to E only, `CAPTURE_ONLY=admin` runs group F only.
- Exit codes: 0 every step matched, 1 a step differed or failed, 2 missing configuration. The script exits 1 when the observed status of a non-divergent step differs from the expected one; for the three recorded divergences it records the observed status instead.
- Verification: the acceptance checker validates this README text against `capture/observed.json` and the recorded oracles and validates the PNG structure; the image content (what each screenshot shows) was verified by reviewers opening the images, not by an automated check.
- The scenario facts are in `capture/scenarios.json`; the record of the last run is `capture/observed.json` (statuses, error codes and the panel text, no secret).
- A full run takes about 25 minutes and needs fresh volumes (see "Every re-run (fresh volumes)" above), so that the first visit shows the New Encounter form (step 03) and no earlier run's lines or accident-reference usage remain.
