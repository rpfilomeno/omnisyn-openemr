# oe-module-omnisyn

Asks OmniSyn SG to check one encounter from the OpenEMR fee sheet before it is billed, and shows the answer without reinterpreting it. The module only transports, authenticates and displays. Every rule, cap and amount comes from OmniSyn.

**Synthetic data only.** Do not connect this module to real patient data.

## What it does

- Adds a "Check with OmniSyn" button and a status area to the fee sheet, and checks on Save.
- Authenticates each call with a fresh HS256 acting-user token (60 seconds at most, new `jti` every request, never stored or logged).
- Sends only opaque tokens, codes and allow-listed non-identifying attributes. See `docs/MAPPING.md`.
- Blocks the Save only when the returned `status` is exactly `BLOCKED`. `REFERRED` never blocks, even when it carries `blocking` items. `UNPRICED` shows "NOT PRICED".
- Fails open and visibly: when OmniSyn cannot answer, billing continues, the badge reads "OmniSyn: not checked", and a CHECK_SKIPPED event is queued and retried with the same Idempotency-Key until OmniSyn records it.
- Never edits or resolves OmniSyn tasks and never sends a decision. The claim and task refresh is accepted only for a claim whose `encounter_ref` matches the encounter open in the session.

## Install

1. Copy the module directory to `interface/modules/custom_modules/oe-module-omnisyn`.
2. In Administration, Modules, Manage Modules, register and install it. The install runs `table.sql`, which is safe to re-run and creates `omnisyn_settings`, `omnisyn_outbox`, `omnisyn_circuit`, `omnisyn_patient_sync` and a background service row named `OmniSynOutbox`.
3. Enable it. Enabling switches the background service on, disabling switches it off.

`cleanup.sql` removes the four tables and the background service row.

## Configure

Open the module's configure button (the settings page, admin / manage_modules only). Fields:

| Setting | Notes |
|---|---|
| Kill switch | Off by default. While off: no script, no button, no request of any kind, the outbox waits, and Test connection is disabled. |
| Base URL | https only (http only for localhost), no credentials in the URL. |
| Integration id | Sent as `x-omnisyn-integration` and as the token `iss`. |
| Integration key | Write only. Stored encrypted (CryptoGen). A blank submit keeps the stored key. Never shown again. |
| Timeout, circuit failures, cooldown, backoff cap | Defaults: 3000 ms, 5 failures, 60 s, 900 s. The timeout accepts 100 to 5000 ms. |
| Role mapping | One row per ACL group: CLINIC_CLERK, CLINIC_DOCTOR or none. A user in both gets CLINIC_CLERK. A user with no mapped group, including a superuser, is refused locally: no request and no event. |
| TOSP code types | Billing code types that hold TOSP codes. Empty means `tosp_codes` is not sent. More than 20 codes means none are sent and a note is shown. |
| Residency field and value map | A patient field plus `VALUE=SC` style lines. Required: without both, no call is made and the fee sheet shows a local "residency not recorded" or "setup incomplete" state. |
| Patient token overrides | Optional `PID=SYN-xxx` lines so a synthetic patient can use a seeded demo token. |

Test connection needs the admin's own user to map to a role too; an unmapped admin is told to map their ACL group first and no request is sent.

The settings page keeps its key and the salt encrypted in the database. The salt is created once, when its row is absent. A salt row that cannot be read or decrypted is never replaced (that would change every token and reference); the module then reports itself as off until it is repaired. If the module tables are missing or the settings cannot be read, the module is treated as disabled and the page loads normally. The module never reads environment variables at runtime and never writes a key to disk in plain text.

## Fields the clerk can type

Because OpenEMR has no source for `claim_type`, `care_setting` or `gross_sgd`, the toolbar offers optional inputs. They are sent as entered after enum or range validation, and are never computed. `gross_sgd` is parsed as a JSON number, so a value with more than about 15 significant digits would not round-trip exactly; amounts of normal precision are unaffected. OmniSyn fixtures send `gross_sgd` in almost every scenario, so a check without it may come back `UNPRICED` or weak.

## Background retries

CHECK_SKIPPED events wait in `omnisyn_outbox` and are retried with exponential backoff (capped) using the stored Idempotency-Key and a fresh token. A row is never abandoned. The retries run from the background service, which needs either cron (`library/ajax/execute_background_services.php`) or a logged-in user's browser. A site with neither will not flush the queue. A few due rows are also flushed after any successful check.

## Limits

- The fee sheet hook is DOM-level (no event exists on that page). It relies on these field names: `bill[n][code_type|code|mod|units|price|justify|del]`, the form id `fee_sheet_form`, the hidden `csrf_token_form` and the buttons `bn_save`, `bn_save_close`, `bn_save_stay`. A core markup change can break it.
- Fee sheet lines the module does not understand (products, IPPF fields) are ignored by design.
- A pre-save check adds the call latency (up to the timeout) to every Save.

## Manual browser run (fee sheet)

1. Enable the module and configure it against a demo OmniSyn instance with a synthetic patient whose residency is set.
2. Open the fee sheet: the button and status area are present; open any other page: they are not.
3. Press Save with a BLOCKED answer: the page stays, the dialog shows, and `SELECT COUNT(*) FROM billing WHERE encounter = ?` is unchanged.
4. With CLEARED, REFERRED, UNPRICED or an unreachable server, Save completes as it does without the module.
5. If the toolbar did not load (init failed or was still running), Save completes and the "OmniSyn: not checked" badge is shown.

## Integration test

An optional test is skipped unless all three variables are set in the shell: `OMNISYN_BASE_URL`, `OMNISYN_INTEGRATION_ID`, `OMNISYN_INTEGRATION_KEY`. Production code never reads them.

## Demo scenarios

Rows are filled only by running the demo API. Anything not run says so.

| Scenario | Patient token used | Expected status | Observed status | Date |
|---|---|---|---|---|
| Cleared with no corrections | not yet run | CLEARED | not yet run | not yet run |
| Advisory | not yet run | ADVISORY | not yet run | not yet run |
| Blocked | not yet run | BLOCKED | not yet run | not yet run |
| Referred | not yet run | REFERRED | not yet run | not yet run |
| Unpriced | not yet run | UNPRICED | not yet run | not yet run |
| Server unreachable (fail open) | not yet run | not checked | not yet run | not yet run |
