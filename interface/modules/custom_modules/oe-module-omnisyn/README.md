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

## Security

- The base URL is admin-trusted: only a user with module management rights can set it. It must be https (http only for localhost), without credentials, query or fragment. The host must be a plain ASCII name (letters, digits, dots, hyphens) or an IP literal in brackets: percent escapes, non-ASCII characters (including Unicode dots), backslashes, control characters and IPv6 zone ids are refused. Link-local IP literals are refused: 169.254.0.0/16, fe80::/10, the AWS IPv6 metadata address `fd00:ec2::254`, and IPv6 forms that embed a link-local IPv4 address: IPv4-mapped (`::ffff:0:0/96`, such as `::ffff:169.254.169.254`), IPv4-translated (`::ffff:0:0:0/96`), NAT64 (`64:ff9b::/96`), 6to4 (`2002::/16`) and IPv4-compatible (`::a.b.c.d`). A bracketed IPv6 literal that cannot be parsed is refused. Numeric IPv4 spellings (decimal such as `2852039166`, hex such as `0xa9fea9fe`, octal such as `0251.0376.0251.0376`, and a trailing dot) are read as inet_aton does, and a numeric host that cannot be read is refused. DNS names are not resolved, so a name that resolves to a link-local address is not caught. This is a known and accepted risk (decided 2026-12-12): the setting is admin-only, and a connect-time address check in the HTTP client was left out of this proof of concept. Loopback and private addresses are accepted on purpose, because on-premise and local test servers use them; point the module only at a host you trust.
- The module sends requests only to the configured host and sends nothing while the kill switch is off.
- If the module is enabled in Manage Modules but fails to start (tables missing, settings or key store unreadable), it fails closed: no script, button or request. The cause is logged, and an admin who opens the settings page sees a warning that the module failed to start instead of the form.

## Fields the clerk can type

Because OpenEMR has no source for `claim_type`, `care_setting` or `gross_sgd`, the toolbar offers optional inputs. They are sent as entered after enum or range validation, and are never computed. `gross_sgd` is parsed as a JSON number, so a value with more than about 15 significant digits would not round-trip exactly; amounts of normal precision are unaffected. OmniSyn fixtures send `gross_sgd` in almost every scenario, so a check without it may come back `UNPRICED` or weak.

## Background retries

CHECK_SKIPPED events wait in `omnisyn_outbox` and are retried with exponential backoff (capped) using the stored Idempotency-Key and a fresh token. A row is never abandoned. The retries run only from the background service (the `OmniSynOutbox` row), which needs either cron (`library/ajax/execute_background_services.php`) or a logged-in user's browser. A site with neither will not flush the queue. A fee sheet check never drains the queue itself, so it cannot slow a Save down.

Before each delivery the acting user's role is resolved again. A user who is no longer mapped to a role (or is inactive) has their events kept, not sent and not dropped; they are rescheduled with the usual backoff and show in the "Waiting more than 24 hours" count on the settings page.

## Limits

- The fee sheet hook is DOM-level (no event exists on that page). It relies on these field names: `bill[n][code_type|code|mod|units|price|justify|del]`, the form id `fee_sheet_form`, the hidden `csrf_token_form` and the buttons `bn_save`, `bn_save_close`, `bn_save_stay`. A core markup change can break it.
- Fee sheet lines the module does not understand (products, IPPF fields) are ignored by design.
- A pre-save check adds its latency to every Save. The whole server side check has a time budget of three transport timeouts (the patient PUT, the validate call and one retry; 9 s with the default 3000 ms). No new outgoing call is started once a further call could end after the budget. When the budget is spent the check is shown as "not checked" with reason `TIMEOUT` and its event is queued for the background service. The browser waits for that budget plus 10 s (the server sends the value on init), so a BLOCKED answer is never lost to an early client abort.
- Only a click on Save, Save and Close, Save Current, or the Enter key (which the browser turns into a click on the default button) is checked. These fee sheet saves bypass the check, because core submits them by script (`interface/forms/fee_sheet/review/js/fee_sheet_core.js`) with its own `$.post` / `$.ajax` calls that the module does not patch:
  - `codeselect_and_save` (choosing a code from a search result list) posts the whole form with `bn_save=Save&running_as_ajax=1`.
  - `justify_start` (opening the diagnosis justification editor) posts the form with `running_as_ajax=1&dx_update=1`, and `new.php` saves it before the dialog opens.
  Intercepting them would mean aborting and replaying core's own AJAX request and callback chain from a global jQuery prefilter, which cannot be verified without a browser run, so they are listed here instead. The next click on Save is checked as usual.
- Lines already billed (`bill[n][billed]` set) are not checked. The fee sheet posts a billed line as display text and hidden `code_type`, `code` and `mod` only, with no units or justification, so the module could not send it faithfully. A partly billed sheet is therefore checked on its unbilled lines only. See `docs/MAPPING.md`.
- A skipped event is retried with the acting user's current role; the event endpoint's own failures do not count toward opening the circuit that guards the check (an open circuit still holds events back).
- The "OmniSyn: not checked" badge is kept for the rest of the browser session in `sessionStorage` (a status word and a reason code, no patient data, no tokens) and is shown again when the fee sheet reloads. A later successful check clears it.

## Manual browser run (fee sheet)

Last driven on 2026-12-12 with Chrome (Selenium) against the demo API and synthetic data: the toolbar check showed CLEARED ("OmniSyn: OK"), ADVISORY (banner, confirm box, corrections) and BLOCKED (dialog with ERR-14; Save kept the page and added no billing rows). With an unreachable server Save completed, the "not checked" badge showed and two CHECK_SKIPPED events were queued, then delivered after the API returned. Not driven: the Continue button after an advisory, the badge after a reload, and REFERRED/UNPRICED in the UI.

1. Enable the module and configure it against a demo OmniSyn instance with a synthetic patient whose residency is set.
2. Open the fee sheet: the button and status area are present; open any other page: they are not.
3. Press Save with a BLOCKED answer: the page stays, the dialog shows, and `SELECT COUNT(*) FROM billing WHERE encounter = ?` is unchanged.
4. With CLEARED, REFERRED, UNPRICED or an unreachable server, Save completes as it does without the module, and after the reload the "OmniSyn: not checked" badge is still shown.
5. If the toolbar did not load (init failed or was still running), Save completes and the "OmniSyn: not checked" badge is shown.
6. Make the server slow (a base URL that never answers): the Save completes within the budget plus the browser margin, with the "not checked" badge and reason TIMEOUT, and a waiting event in the outbox.
7. With an ADVISORY answer from the toolbar button (not Save), the Continue button is hidden. With an ADVISORY answer from Save, Continue appears and is enabled by the confirm box.
8. Paths that save without the check (so a clerk can see the difference): pick a code from a search result list (`codeselect_and_save`) and open the justification editor on a line (`justify_start`). Both save the form with no OmniSyn call.

## Integration test

An optional test is skipped unless all three variables are set in the shell: `OMNISYN_BASE_URL`, `OMNISYN_INTEGRATION_ID`, `OMNISYN_INTEGRATION_KEY`. Production code never reads them.

## Demo scenarios

Rows are filled only by running the demo API. Anything not run says so. The first row comes from `OmniSynIntegrationTest` run against the demo host with synthetic data; the other rows come from the same test class and `OmniSynFailOpenLiveTest`. The fail-open row covers the client outcome only, not the badge in a browser.

| Scenario | Patient token used | Expected status | Observed status | Date |
|---|---|---|---|---|
| Cleared with no corrections | SYN-P01 (fixture `scenario_s01`) | CLEARED | CLEARED, settlement total/corp/cash matched the fixture | 2026-12-12 |
| Advisory | SYN-P01 or SYN-P06 (reference scenario S03, fixture `scenario_s03_advisory`) | ADVISORY | ADVISORY, 2 corrections, settlement total/corp/cash matched the fixture | 2026-12-12 |
| Blocked | SYN-P01 or SYN-P06 (reference scenario S02, fixture `scenario_s02_blocked`) | BLOCKED | BLOCKED, blocking count matched the fixture | 2026-12-12 |
| Referred | SYN-P01 or SYN-P06 (reference scenario S38, fixture `scenario_s38_referred`) | REFERRED | REFERRED | 2026-12-12 |
| Unpriced | SYN-P01 (reference probe X18, code `9Z`, fixture `scenario_x18_unpriced`) | UNPRICED | UNPRICED, medisave and cash null (the live run returned it) | 2026-12-12 |
| Server unreachable (fail open) | none (closed local port, no credentials) | not checked | Skipped outcome (NETWORK_ERROR or TIMEOUT), no exception; the browser badge was not exercised | 2026-12-12 |
