# Plan: oe-module-omnisyn (OmniSyn SG pre-treatment billing check, thin client)

Branch: `rpfilomeno/feat-omnisyn-fee-sheet`. Module path: `interface/modules/custom_modules/oe-module-omnisyn/`. PHP namespace: `OpenEMR\Modules\OmniSyn\` (PSR-4 to `src/`). Authoritative contract: `docs/omnisyn/openapi.json` (v0.1.0). Synthetic data only.

## 1. Goal and non-goals

**Goal.** A custom module that, from the OpenEMR fee sheet, asks OmniSyn SG to check one encounter before it is billed and shows the answer without reinterpreting it. The module authenticates every call with a freshly minted HS256 acting-user token, sends only opaque tokens, codes and allow-listed non-identifying attributes, and fails open and visibly when OmniSyn cannot answer: billing continues, an "OmniSyn: not checked" badge shows, and a CHECK_SKIPPED event is queued and retried with the same Idempotency-Key until OmniSyn records it. All rules, caps and money math stay in OmniSyn. The module only transports, authenticates, and displays.

**Non-goals.** Any change to OmniSyn. Real patient data. Billing submission or claim-batch logic. Payer-side roles. Editing or resolving OmniSyn tasks (the module never sends a decision and never writes `decided_by`). Patches to core files (no edit to `interface/forms/fee_sheet/**`, `library/**`, `src/**` outside the module). Any arithmetic, rounding, or reformatting of amounts. Reading env vars at runtime in production code (see OQ-3).

## 2. Design

### 2.1 Fee-sheet integration point (verified against code)

- No fee-sheet or billing-save event exists. `src/Events/Billing/` holds only `Payments/DeletePayment.php` and `Payments/PostFrontPayment.php`. `library/FeeSheet.class.php` has no `dispatch` call (grep: none). `interface/forms/fee_sheet/new.php` dispatches nothing (its only core-service uses are `ServiceContainer::getTwig()` at lines 639 and 1785). There is no template-render event on this page.
- **Usable seam:** `new.php:683` calls `Header::setupHeader([...])`. `src/Core/Header.php:99-104` dispatches `ScriptFilterEvent` (`html.head.script.filter`, `src/Events/Core/ScriptFilterEvent.php:21`) with `CONTEXT_ARGUMENT_SCRIPT_NAME` set to `$_SERVER['SCRIPT_NAME']`. `Header.php:111-117` emits the returned scripts. `setScripts()` filters them through `ModulesApplication::filterSafeLocalModuleFiles` (`src/Core/ModulesApplication.php:267`), so only module-local files pass. `StyleFilterEvent` works the same way (`Header.php:106-127`). Precedent: `oe-module-comlink-telehealth/.../TeleHealthCalendarController.php:160-184`.
- **Design:** the Bootstrap subscribes to `ScriptFilterEvent` and `StyleFilterEvent`. When the script path ends in `/forms/fee_sheet/new.php` and the kill switch is on and the user is authorised, it appends `public/js/omnisyn-fee-sheet.js` and `public/css/omnisyn.css`. The JS runs inside the core page and does DOM work only:
  - Adds a "Check with OmniSyn" button beside Refresh (`new.php:1775`) and a badge/result container above the action buttons.
  - Intercepts clicks on `bn_save`, `bn_save_close` and `bn_save_stay` (`new.php:1778-1783`) in the capture phase. It POSTs the form's `bill[*]` lines to the module endpoint `public/check.php`. On any non-BLOCKED outcome it re-submits with `form.requestSubmit(submitter)`, so the original submitter name (the one `new.php:552-569` tests) is preserved. On BLOCKED it opens the blocking dialog and does not submit.
  - Reads the CSRF token from the form's hidden `csrf_token_form` (`new.php:1051`). Posts it to the endpoint, which verifies with `CsrfUtils` (same gate style as `new.php:57`).
- The server never trusts the JS for any decision. `check.php` builds the request, calls the client, and returns a Twig-rendered HTML fragment plus a boolean `blocks` computed server-side as `status === 'BLOCKED'`. The JS only inserts the fragment and reads that boolean.
- Pre-save check means the mapper input is the **posted lines**, not the DB. The same mapper also accepts a DB snapshot (`BillingUtilities::getBillingByEncounter`, `src/Billing/BillingUtilities.php:1422`) for the "Check with OmniSyn" button on a page opened with saved lines and for the outbox. Both produce one `FeeSheetSnapshot` DTO.
- Rejected: patching `new.php` or `FeeSheet::save()` to dispatch an event (forbidden, no core patches). Polling `billing` rows from a background service (checks after save, cannot block, no UI). A `TemplatePageEvent` (not fired on this page). Menu/tab entries (do not place a check at the point of billing entry).
- **Limit to state in README:** the UI hook is DOM-level and depends on fee-sheet field names (`bill[n][code_type|code|mod|units|price|justify|del]`, `FeeSheet.class.php:955-962`). A core markup change can break it. E2E coverage is a manual/Selenium step (OQ-14).

### 2.2 Module-level layout

```
oe-module-omnisyn/
  composer.json  info.txt  version.php  README.md  moduleConfig.php
  openemr.bootstrap.php            # registers namespace, builds Bootstrap, subscribeToEvents()
  ModuleManagerListener.php        # install/enable/disable/unregister: toggles background service row
  table.sql  cleanup.sql           # idempotent installs (#IfNotTable guards); cleanup drops tables + bg row
  docs/MAPPING.md
  src/
    Bootstrap.php                  # composition root: wires listeners and the service factory
    ServiceFactory.php             # builds object graph for entry scripts (the only place that calls `new` on services)
    Settings/{OmniSynSettings.php (readonly DTO), SettingsRepository.php, SettingsRepositoryInterface.php, Defaults.php}
    Auth/{ActingRole.php (enum), ActingUser.php, RoleResolver.php, TokenMinter.php, Base64Url.php}
    Client/{OmniSynClientInterface.php, OmniSynClient.php, HttpClientFactory.php, SkipReason.php (enum),
            CircuitBreaker.php, CircuitStateStore.php (interface), DbCircuitStateStore.php, IdempotencyKeyFactory.php,
            RequestLogger.php, ResponseDecoder.php}
    Client/Dto/{ClaimResult, ClerkItem, Advisory, Settlement, Task, TasksResult, PingResult, PatientPutResult, CheckOutcome (Checked|Skipped)}
    Mapping/{FeeSheetMapper.php, FeeSheetSnapshot.php, FeeSheetLine.php, PatientAttributeMapper.php,
             PatientTokenFactory.php, EncounterRefFactory.php, FacilityTokenFactory.php, BodyAllowList.php}
    Outbox/{OutboxRepository.php, SkippedEventOutbox.php, OutboxRunner.php}
    Patient/{PatientSyncService.php, PatientSyncRepository.php}
    Web/{CheckController.php, TasksController.php, SettingsController.php, TestConnectionController.php, ResultPresenter.php}
  public/{check.php, tasks.php, settings.php, test_connection.php, js/omnisyn-fee-sheet.js, css/omnisyn.css}
  templates/{settings.html.twig, result_panel.html.twig, blocking_dialog.html.twig, badge.html.twig}
  scripts/outbox_task.php          # background-service entry (function omnisyn_outbox_run)
```
`public/*.php` and `scripts/outbox_task.php` are thin entry points: they load `globals.php`, build a `Request` (`CurrentRequest::get()`), call `ServiceFactory`, and delegate to a controller. They hold no logic. The module sits under `interface/`, so the `legacy-directories` gate may need admin approval (OQ-13).

### 2.3 Settings and secrets

- Table `omnisyn_settings(setting_key varchar PK, setting_value text, is_encrypted tinyint)`, accessed only through `SettingsRepository` using `QueryUtils` and nowdoc SQL. Keys: `enabled` (kill switch, default off), `base_url`, `integration_id`, `integration_key` (encrypted), `salt` (encrypted, generated on install via `random_bytes`; used by the token factories), `timeout_ms`, `role_map` (JSON: ACL group title => `CLINIC_CLERK|CLINIC_DOCTOR`), `circuit_failure_threshold`, `circuit_cooldown_seconds`, `tosp_code_types`, `care_setting_pos_map`, `residency_field_id`.
- Defaults live in one `Defaults` class. Timeout default comes from the brief (about 3 s); circuit thresholds are design choices, flagged in OQ-9.
- `integration_key` and `salt` are encrypted with `CryptoGen::encryptStandard` and decrypted with `decryptStandard` (`src/Common/Crypto/CryptoGen.php:90,98`). A `CryptoInterface` is injected. The settings form never echoes the key: a blank submit keeps the stored value, and the form shows only "set / not set".
- Settings page (`public/settings.php`, Twig) is gated by `AclMain::aclCheckCore('admin', 'manage_modules')` (precedent: comlink `moduleConfig.php:27`) and by the CSRF token. Fields: kill switch, base URL, integration id, key (write-only), timeout, circuit params, role mapping (one row per ACL group from `AclExtended::aclGetGroupTitleList()`, `src/Common/Acl/AclExtended.php:113`, dropdown of CLINIC_CLERK / CLINIC_DOCTOR / none), TOSP code types, residency field, "Test connection" (see 2.8). A visible "Synthetic data only" notice.
- Env vars `OMNISYN_BASE_URL`, `OMNISYN_INTEGRATION_ID`, `OMNISYN_INTEGRATION_KEY` are never read by production code, never written to any file, fixture, log or test source. Only the env-gated integration test reads them (2.12). See OQ-3.
- Base URL validation on save: https (or http only for localhost), no credentials in the URL; path is not fixed by the user, the client appends `/integration/v1/...`.

### 2.4 Acting-user token (TokenMinter)

- `TokenMinter::mint(ActingUser $u, SettingsSnapshot $s): string` builds the header as the exact string `{"alg":"HS256","typ":"JWT"}` (a constant, not `json_encode` of an array), then base64url (no padding) of header and of claims JSON.
- The claim set is exactly `iss` (integration id), `sub` (OpenEMR `users.id` as string, opaque), `role` (`CLINIC_CLERK` | `CLINIC_DOCTOR`), `facility` (opaque facility token, 2.7), `jti` (hex of `random_bytes(16)`, 32 chars, inside 8..64), `iat` (from an injected PSR-20 `ClockInterface`, integer seconds), `exp` (`iat + 60`, the maximum from the contract's "at most 60 seconds"). No other claims; `TokenMinter` builds the claims from a closed list and the test asserts the key set.
- Signature: `hash_hmac('sha256', "$h.$c", $key, true)`, base64url. No JWT library.
- A new token per HTTP request (including each retry and each outbox attempt). Never stored, cached, or logged. `ActingUser`/`SettingsSnapshot` have no `__toString`, and `__debugInfo` redacts the key.
- `iat` is the clock's current time with no backdating (skew question in OQ-10).

### 2.5 Role resolution (RoleResolver)

- Input: OpenEMR username of the session user. Uses `AclExtended::aclGetGroupTitles($username)` (`AclExtended.php:135`; it returns null when the user has no group, so null is handled) and the `role_map` setting.
- Output: `ActingRole` or null. Null means "refuse to call": no HTTP, and the UI shows "OmniSyn: not available for your role" (a local state, not a CHECK_SKIPPED, because no check was attempted on OmniSyn's behalf; see OQ-6). A group with no mapping is ignored. If the user's groups map to both roles, the least-privileged role (`CLINIC_CLERK`) wins (OQ-6).
- Superuser status is not a role: an admin with no mapped group is refused.

### 2.6 Client (OmniSynClient)

- Interface `OmniSynClientInterface` with `ping()`, `putPatient()`, `validate()`, `getClaim()`, `getTasks()`, `postSkippedEvent()`. Each takes the typed request value and an `ActingUser`, and returns a typed result. Network outcomes are values, not exceptions: `validate()` returns `CheckOutcome` = `Checked(ClaimResult)` or `Skipped(SkipReason, ?int httpStatus)`.
- Transport: an injected `Psr\Http\Client\ClientInterface` plus PSR-17 factories (`psr/http-client`, `psr/http-factory` and `guzzlehttp/guzzle` are already in the root `composer.json`). `HttpClientFactory` builds the Guzzle client from settings with `timeout` and `connect_timeout` set from `timeout_ms`, `http_errors=false`, and no redirects. Tests inject a fake PSR-18 client; no network in the isolated suite.
- Headers per request: `x-omnisyn-integration: <id>`, `Authorization: Bearer <fresh token>`, `Accept` and `Content-Type: application/json`, and `Idempotency-Key` on validate and event posts.
- Paths: `GET /integration/v1/ping`; `PUT /integration/v1/patients/{token}`; `POST /integration/v1/claims/validate`; `GET /integration/v1/claims/{ref}`; `GET /integration/v1/tasks?claim_ref=`; `POST /integration/v1/events`. Path segments are only validated tokens or refs matching the OpenAPI patterns (`PatientToken`, `Ref`).
- **Outcome to skip-reason mapping** (the enum values are the contract's `CheckSkipReason`):

| Condition | Result |
|---|---|
| Guzzle/PSR-18 timeout (`ConnectException` with timeout, or `RequestException` with cURL timeout) | Skipped `TIMEOUT` |
| Other `NetworkExceptionInterface` / connect failure | Skipped `NETWORK_ERROR` |
| HTTP 5xx | Skipped `HTTP_5XX` |
| breaker open (no request sent) | Skipped `CIRCUIT_OPEN` |
| HTTP 401 | Skipped `HTTP_401`, flagged as configuration fault in UI |
| HTTP 403 | Skipped `HTTP_403`, flagged as configuration fault |
| 200 body fails `ResponseDecoder` (missing required key, unknown status, wrong type) | Skipped `SCHEMA_MISMATCH` |
| 400, other 422 (UNKNOWN_FIELD, PHI_REFUSED, VALIDATION), 404 on validate after one patient re-sync | Skipped `SCHEMA_MISMATCH` plus a visible "contract fault" note (never the body or `$e->getMessage()`) |
| 422 `IDEMPOTENCY_KEY_REUSED` | see 2.9 |
| 429 and other 4xx | not in the contract's enum, OQ-8 (default: `HTTP_5XX`-style skip is NOT used; treated as `NETWORK_ERROR`) |
| `OUTAGE_SIMULATED` | never emitted by the module (OQ-7) |

- Catch discipline: the client catches only named PSR-18 exceptions (`Psr\Http\Client\ClientExceptionInterface`) and `\JsonException`. It never catches `\Throwable`/`\Exception`/`\Error`, to satisfy `ForbiddenCatchTypeRule`. Anything else propagates.
- Logging (`RequestLogger`, PSR-3, context arrays only): a log record has exactly `method`, `route` (template such as `claims/validate`, not the concrete token), `status`, `claim_ref` (when present), `elapsed_ms`, and `skip_reason`. It never receives headers, a token, the key, a request body or a response body. A unit test with a spy logger checks this using obviously fake sentinel strings.

### 2.7 Derived identifiers

- **patient_token** (`PatientTokenFactory`): `"OEMR-" . substr(hash_hmac('sha256', "patient|{site_id}|{pid}", $salt), 0, 24)`; the pattern is `^(SYN|OEMR)-[A-Za-z0-9-]{2,40}$`. Deterministic, so stable across calls; salted with the install-generated secret so it cannot be recomputed from a pid. The `SYN-` prefix is never produced by the module (OQ-5: the demo ping and examples use `SYN-P01`).
- **encounter_ref** (`EncounterRefFactory`): `"ENC-" . substr(hash_hmac('sha256', "encounter|{site_id}|{pid}|{encounter}", $salt), 0, 24)`; pattern `^[A-Za-z0-9_-]{1,64}$`. One ref per OpenEMR encounter, stable across rechecks. `{encounter}` is `form_encounter.encounter` (the visit number the fee sheet uses), not a name or date.
- **facility token** (`FacilityTokenFactory`): `"FAC-" . substr(hash_hmac('sha256', "facility|{site_id}|{facility_id}", $salt), 0, 24)`; used for the JWT `facility` claim and the body `facility_id` (a `Code`) so the two always agree (OQ-11).
- **Idempotency key** (`IdempotencyKeyFactory`): for validate, `"oe:" . $encounterRef . ":" . substr(sha256(canonical_json(body)), 0, 40)`. Pattern `^[A-Za-z0-9._:-]{8,128}$`; length is about 70. `canonical_json` sorts object keys recursively (list order preserved) and uses fixed `json_encode` flags, so the same logical body always hashes the same and a changed fee sheet gets a new key. For events: `"oe-skip:" . substr(sha256(encounter_ref|reason|occurred_at), 0, 40)`, stored on the outbox row at enqueue time and reused on every retry.

### 2.8 Circuit breaker

- `CircuitBreaker` (injected `ClockInterface` and a `CircuitStateStore`). PHP has no shared memory across requests, so state is one row in `omnisyn_circuit(id=1, state, consecutive_failures, opened_at, probe_started_at)` behind `DbCircuitStateStore` (QueryUtils). An in-memory store is used in tests.
- States: CLOSED; OPEN after `circuit_failure_threshold` consecutive failures of type TIMEOUT / NETWORK_ERROR / HTTP_5XX / SCHEMA_MISMATCH on 200; after `circuit_cooldown_seconds` one HALF_OPEN probe is allowed (claimed atomically with `UPDATE ... WHERE state='OPEN' AND opened_at <= ?` and an affected-rows check, so concurrent requests do not all probe); probe success closes, probe failure re-opens and restarts the cooldown.
- 401/403 and 4xx contract faults do not trip the breaker (they are not outages and a retry would fail the same way); a success resets the counter. While OPEN, `validate`/`putPatient` return `Skipped(CIRCUIT_OPEN)` without a request; the outbox drain is also held, except for the half-open probe.
- Both numeric settings come from the settings table with `Defaults` values (OQ-9). `ping` from "Test connection" bypasses and does not move the breaker.

### 2.9 Idempotency and 422 IDEMPOTENCY_KEY_REUSED

- Same logical body gives the same key, so a retry replays the first response (the contract: same key and same body replays).
- If OmniSyn answers 422 with `code: IDEMPOTENCY_KEY_REUSED` (key collision against a different stored body, or a canonicalisation drift), the client retries **once** with `IdempotencyKeyFactory` output suffixed `:r1` (still within the pattern). A second `IDEMPOTENCY_KEY_REUSED` becomes `Skipped(SCHEMA_MISMATCH)` with a visible note. The module never reuses the same key with a different body. Event posts use a body fixed by the outbox row, so they cannot hit this unless the stored row is edited (then the row is flagged and retried with a new `:r1` key; OQ-8).

### 2.10 Outbox (CHECK_SKIPPED) and what drives retries

- Table `omnisyn_outbox(id, encounter_ref, reason, occurred_at, idempotency_key, actor_user_id, actor_role, facility_token, attempts, next_attempt_at, last_http_status, recorded_at NULL, created_at)`. No free text, no PHI; the columns hold only contract-allowed values plus the actor to mint a token with.
- Enqueue: on any `Skipped` from `validate` (all reasons, including `HTTP_401`/`HTTP_403`), the `SkippedEventOutbox` inserts one row. It first tries one immediate post (same key) when the breaker allows; otherwise it waits for the runner. Dedup: `UNIQUE(idempotency_key)` makes a repeated skip of the same encounter, reason and timestamp collapse.
- Driver: a `background_services` row `OmniSynOutbox` (`function` = `omnisyn_outbox_run`, `require_once` = `/interface/modules/custom_modules/oe-module-omnisyn/scripts/outbox_task.php`, `execute_interval` in minutes, inserted by `table.sql` guarded with `#IfNotRow background_services name OmniSynOutbox`, pattern from `oe-module-weno/table.sql:74-80`). It is run by cron (`library/ajax/execute_background_services.php` in CLI mode, lines 56-71) or by the ajax poller while any user is logged in. `ModuleManagerListener` sets `active=1` on enable and `0` on disable/unregister (pattern: faxsms `ModuleManagerListener.php:127-154`).
- Runner: select rows with `recorded_at IS NULL AND next_attempt_at <= now` (bounded batch); per row mint a fresh token for the stored actor and `POST /events` with the stored key; 201 sets `recorded_at`; any failure bumps `attempts` and sets exponential backoff capped at a settings value; the row is **never abandoned** (retried until recorded, per the brief). 401/403 rows stay queued and surface in the settings page status ("N events waiting, last HTTP status"). The kill switch off means the runner does nothing and rows are kept (OQ-12).
- An opportunistic drain of a few due rows also runs after a successful `validate`, so a restored connection flushes without waiting for cron.

### 2.11 Patient attribute sync

- `PatientSyncService::ensure(pid)` runs before the first validate for a patient, and again when the allowed attribute hash changes. State in `omnisyn_patient_sync(pid PK, patient_token, attrs_hash, synced_at)`; it holds no PHI.
- `PatientAttributeMapper` emits only keys in the `PUT` schema's allow-list, with `age` and `residency` required by the contract. `age` comes from the OpenEMR date of birth through one core helper (the DOB is never sent or stored). **`residency` has no OpenEMR source** (`patient_data` has no citizenship/residency column). Until the admin names a patient layout field in `residency_field_id`, `ensure()` fails closed locally: no PUT, no validate, and the UI shows "OmniSyn: setup incomplete" (not a skip). See OQ-1.
- Everything else in the PUT schema (`gen_tier`, `pchi_band`, `chas_tier`, `hsg_enrolled`, `medisave_*`, `*_used_ytd`, `guardian_msv`, `employer_plan`, `corp_blocked`, `personal_policy`, `policy_start`, `exclusion_active`, `pa_policy_*`, `last_same_procedure_date`, `active_primaries`, `msv_month_*`) is "sent as omitted" (listed in `MAPPING.md`).
- 404 "unknown patient token" on validate triggers one re-sync and one retry (2.6).

### 2.12 Result handling and display (ResultPresenter + Twig)

All rules key on `status`; none key on `blocking[]` length.

| Status | Behaviour |
|---|---|
| `BLOCKED` (only) | Blocking dialog: each `blocking[]` item shows `reason` and `recommendation`, in the API's order and sorted by nothing (the `priority` field is displayed, not used to sort). `blocks=true`. |
| `REFERRED` | Does **not** block. `blocking[]` is still shown inside the panel as returned, and `hitl_task` plus a read-only task list (via `GET tasks`). `blocks=false`. |
| `UNPRICED` | Label "NOT PRICED" with the `unpriced` object's `reason`, `missing_codes`, `fill_with` as returned. Does not block. |
| `ADVISORY` | A banner that needs an explicit tick-to-confirm before submit continues; contents are `advisories[]` (`message`, `checklist`, `recommendation`). |
| corrections | `corrections[]` shown as a quiet strip (reason + recommendation), no confirmation, shown for any status that carries them. |
| `CLEARED` with empty corrections/advisories | "OmniSyn: OK". |
| `STATUTORY_OVERRIDE` | Not specified by the brief. Shown as its raw status text plus the panel; does not block (OQ-4). |

- Numbers: Twig prints each value with no `round`/`number_format`/arithmetic filter. `null` prints as the translated "Not assessed" and `0` prints as `0`; `Money` fields are `?int|float`, never coerced. A unit test renders a settlement containing null and 0 and asserts they differ. No JS does maths; JS only toggles panel visibility and reads `blocks`/`needs_confirm` booleans produced by PHP.
- Float rendering: the decoded JSON number is printed through PHP's default string conversion, which can drop trailing zeros (`420.00` shows `420`). Whether that counts as "exactly as returned" is OQ-2.
- All dynamic text goes through the OpenEMR Twig escape filters (`|text`); static labels use `|xlt`; API-supplied strings are not translated. The "Not assessed" label and the other static strings are `xl*` literals.
- Skipped state: badge "OmniSyn: not checked" (reason shown as the enum text); for `HTTP_401`/`HTTP_403` the badge adds "configuration fault, contact an administrator". Save proceeds.
- The "Check with OmniSyn" result and the pre-save result use the same fragment. `GET claims/{ref}` is used by a "Refresh" action to re-read a stored result; `GET tasks` by "Refresh tasks". Neither writes anything to OmniSyn.

### 2.13 Kill switch

`enabled=0` (the default): the Bootstrap registers no listener (no script, no badge, no button), controllers return 404/“disabled” without building a client, and the outbox runner returns immediately. So there are no outbound calls of any kind, apart from the admin "Test connection" button, which is disabled while off (OQ-12).

## 3. FeeSheetMapper and MAPPING.md

`FeeSheetMapper::map(FeeSheetSnapshot, ids): array` returns an associative array built only by writing keys from the closed `BodyAllowList` (one list for validate, one for patient PUT, one for events); an unmapped OpenEMR value is never copied across by name. A field with no source is **not set at all** (never `null`, `0`, `""`, or a default). `MAPPING.md` must list every key of the validate body and the PUT body from the OpenAPI with its source, or the words "sent as omitted".

Validate body (`POST /claims/validate`):

| Field | OpenEMR source | v1 status |
|---|---|---|
| `patient_token` (required) | `PatientTokenFactory(pid)` | sent |
| `encounter_ref` | `EncounterRefFactory(pid, encounter)` | sent |
| `service_date` | `form_encounter.date` for the encounter, date part, formatted `Y-m-d` only | sent |
| `facility_id` | `form_encounter.facility_id` through `FacilityTokenFactory` | sent (OQ-11) |
| `tosp_codes` (max 20) | `billing.code` where `code_type` is in setting `tosp_code_types`, `activity=1`, not flagged deleted | sent if setting names a code type; if empty, omitted; if more than 20, no truncation: local "setup/size" skip, no request (OQ-1b) |
| `primary_diagnosis` | no stored "primary" flag. Candidate: the ICD10 line referenced first by the first procedure line's `justify` | **gap, needs a rule from the user (OQ-1c)**; omitted until decided |
| `care_setting` | `form_encounter.pos_code` through the admin map `care_setting_pos_map` (POS code to OUTPATIENT/DAY_SURGERY/INPATIENT) | omitted unless the admin maps it; the module ships no map (OQ-1d) |
| `claim_type` | none | sent as omitted (OQ-1d) |
| `gross_sgd` | no stored encounter total; summing fee lines is money math | **omitted** unless the user allows a single straight summation (OQ-1e) |
| `line_items[]` (`type`, `code`, `drug_*`, `cancer_type`, `indication`, `amount`) | `billing.fee` per line is available, but `type` (CDL_DRUG / NON_CDL_DRUG / SERVICE) has no source | sent as omitted (OQ-1e) |
| `accident_flag`, `accident_date`, `first_visit_date`, `condition_type`, `mc_days`, `light_duty_days` | candidates in `form_misc_billing_options` (`employment_related`, `auto_accident`, `other_accident`, `onset_date`, `date_initial_treatment`, `off_work_from/to`), but the value mapping is a reinterpretation | sent as omitted in v1 (OQ-1f) |
| `accident_ref`, `accident_status`, `accident_confirmed`, `mom_ireport_ref`, `employer_log_ref` | none | sent as omitted |
| `admission_token`, `episode_token`, `scheme`, `service_class`, `payer_order`, `use_public_scheme`, `scan_type`, `service`, `service_type`, `benefit_type` | none (insurance company to scheme code would need an admin map) | sent as omitted |
| `cdmp_chronicity`, `diagnosis_on_chronic_list`, `at_enrolled_clinic`, `claim_as_chronic`, `cancer_type`, `active_primaries`, `maf_applied_sgd`, `cdl_drawn_month`, `cancer_services_drawn_year`, `other_payer_paid_sgd`, `approved_log_sgd`, `days_since_accident` | none | sent as omitted |
| `named_doctor`, `valid_referral`, `referral`, `screening`, `symptom_code`, `procedure_intent`, `exclusion`, `exclusion_active`, `mcaf_signed`, `panel_specialist`, `panel_provider` | none | sent as omitted |
| `pa_policy_id`, `secondary_pa_policy_id` | none (`insurance_data.policy_number` is identifying and must not be sent) | sent as omitted |

Patient PUT body: `age` (required; from the date of birth, DOB not sent), `residency` (required; **no source**, see 2.11 and OQ-1a); all other keys sent as omitted. The 2.7 identifiers are the only values derived from OpenEMR identity, and only through the salted HMAC.

Event body: `kind` (the constant `CHECK_SKIPPED`), `encounter_ref`, `reason` (a `SkipReason` enum value), `occurred_at` (the clock's time at the skip, ISO 8601 UTC with a `Z` or offset, matching `IsoDateTime`).

**PHI guard (hard rule 1).** `BodyAllowList` is a closed set of keys per endpoint, copied from the OpenAPI schemas. After mapping, `assertAllowed(array $body)` checks recursive keys (including `line_items[*]` keys) and throws a `\LogicException`-derived error for any key outside the list; the client calls it before sending. A free-text field (`primary_diagnosis` description suffix, `drug_name`, `indication`, any note) is never filled from OpenEMR free text, and values are matched against the OpenAPI regexes before sending; a value that fails its pattern is dropped with a visible local note, never rewritten.

## 4. Acceptance criteria

Each is checkable by a stranger. "Isolated" means `openemr-cmd phpunit-isolated` (no DB, no network).

**A. Packaging and install**
1. `php -l` passes for every `.php` file in the module (`openemr-cmd php-parserror` exit 0). Every new PHP file under `src/` starts with `declare(strict_types=1)`.
2. `composer.json` is valid JSON with `"type": "openemr-module"`, and `composer validate` on it exits 0.
3. `table.sql` passes `tests/Tests/Isolated/Modules/ModuleSqlIdempotencyTest.php` (every statement guarded) and creates tables `omnisyn_settings`, `omnisyn_outbox`, `omnisyn_circuit`, `omnisyn_patient_sync`. Re-running it against an installed DB changes nothing and exits 0. `cleanup.sql` drops the four tables and the background-service row.
4. After enabling the module in Module Manager the `background_services` table has one row named `OmniSynOutbox` with `active=1`; after disabling it `active=0`.

**B. Settings page and secrets**
5. `GET public/settings.php` as a user without `admin/manage_modules` returns no form (denied). As an admin it shows fields for kill switch, base URL, integration id, key, timeout, circuit values, role mapping, TOSP code types, and a Test connection button.
6. After saving a key, `omnisyn_settings.setting_value` for `integration_key` and `salt` is not equal to the plaintext, and `CryptoGen::decryptStandard` of it returns the plaintext. The settings page HTML never contains the key.
7. Saving a form with a blank key keeps the old key. Saving with a non-HTTPS non-localhost base URL, or a URL with credentials, is refused with an error and nothing is stored.
8. A repository-wide search of the module for the three env var values (when set in the shell) finds nothing, and `grep -rn "OMNISYN_" <module>` finds the names only in the README, the env-gated test, and nothing else under `src/`.
9. With `enabled=0`: the fee sheet page source contains no omnisyn script or style tags; `public/check.php` called directly performs no HTTP request (fake PSR-18 client records zero requests); the outbox runner makes zero requests.

**C. Token (`TokenMinter`, isolated)**
10. The header segment decodes to the exact bytes `{"alg":"HS256","typ":"JWT"}`; no segment contains `=`, `+` or `/`.
11. The decoded claims have exactly the keys `iss, sub, role, facility, jti, iat, exp` (no more, no fewer), `iss` equals the configured id, `role` is `CLINIC_CLERK` or `CLINIC_DOCTOR`, `exp - iat <= 60`, `jti` length is between 8 and 64.
12. The signature equals one computed by an independent reference HS256 implementation written inside the test (own base64url and `hash_hmac`, sharing no code with the module), for several keys and claim sets.
13. Two tokens minted back to back have different `jti`. A tampered claim fails verification with the reference implementation.
14. The fake PSR-18 client sees `x-omnisyn-integration: <id>` and a different `Authorization: Bearer ...` on each of ten requests.

**D. Role mapping**
15. A user whose ACL groups include a group mapped to `CLINIC_DOCTOR` gets that role; one mapped to `CLINIC_CLERK` gets that role; a user in neither, a user with no group (null), and a superuser with no mapped group get null, and for them the controller makes zero HTTP requests and renders the "not available for your role" state.

**E. Client outcomes (isolated, fake PSR-18 responses)**
16. 200 + `CLEARED` fixture gives `Checked` with the settlement values equal to the fixture's values (`null` stays `null`, `0` stays `0`).
17. Timeout exception gives `Skipped(TIMEOUT)`; a connect/DNS failure `Skipped(NETWORK_ERROR)`; 500/502/503 `Skipped(HTTP_5XX)`; 401 `Skipped(HTTP_401)`; 403 `Skipped(HTTP_403)`; a 200 whose body lacks `status` or has an unknown `status` `Skipped(SCHEMA_MISMATCH)`.
18. After N consecutive 5xx/timeouts (N = the configured threshold) the next call returns `Skipped(CIRCUIT_OPEN)` and the fake client records no new request; after the cooldown (injected fake clock) exactly one probe request is sent; a probe success closes the circuit, a probe failure re-opens it. 401/403 do not open the circuit.
19. Same encounter and same fee sheet produce the same Idempotency-Key across calls; a changed body gives a different key; the key matches `^[A-Za-z0-9._:-]{8,128}$`.
20. A 422 with `code: IDEMPOTENCY_KEY_REUSED` causes exactly one more request with a different key and the same body; a second such 422 gives `Skipped(SCHEMA_MISMATCH)`.
21. Spy-logger test: after exercising every outcome with sentinel secret, token and body values, no log record contains the key, any `Bearer` string, the token, the request body or the response body; records contain only `status`, `claim_ref`, `elapsed_ms`, route, skip reason.
22. The client never issues a request other than the six contract operations, and never sends `decided_by` (assert on every recorded request body and path).

**F. Mapper, identifiers and PHI guard (isolated)**
23. `patient_token` for a given (site, pid, salt) is identical on repeated calls, differs for different pids and for different salts, matches `^OEMR-[A-Za-z0-9-]{2,40}$`, and does not contain the pid digits as a substring-only encoding (it is not reversible without the salt: test with two salts).
24. `encounter_ref` matches `^[A-Za-z0-9_-]{1,64}$`, is stable per (pid, encounter) and differs across encounters.
25. For a snapshot with a sample of lines, the mapped validate body only contains keys listed in the `docs/omnisyn/openapi.json` `claims/validate` request schema (the test loads the JSON file and compares). A test that injects an extra key (such as `nric`, `name`, `dob`, `injury_description`) into a body makes `assertAllowed` throw. The same holds for PUT and events bodies against their schemas, including keys nested in `line_items[]`.
26. Every field of the validate and PUT schemas that `FeeSheetMapper` has no source for is absent from the output (not `null`), and `docs/MAPPING.md` mentions each schema key of both bodies exactly once, marking those with no source "sent as omitted" (the test parses MAPPING.md against the schema key list).
27. A snapshot with a free-text value in a code field that fails the OpenAPI `Code` pattern is dropped, not rewritten.
28. A patient with no configured residency source results in no PUT and no validate request.

**G. One test per outcome (presenter and controller, isolated, rendered HTML asserted)**
29. CLEARED with empty arrays: output contains "OmniSyn: OK" and `blocks=false`.
30. Corrections only: output contains a corrections strip with each `reason` and `recommendation`, no dialog, `blocks=false`.
31. ADVISORY with `advisories[]`: output contains a banner with the `message` and `checklist` items and a confirm control; `needs_confirm=true`, `blocks=false`.
32. BLOCKED with several `blocking[]` items given in a non-sorted `priority` order: the dialog lists them in exactly the response order, with reason and recommendation each; `blocks=true`.
33. REFERRED with a non-empty `blocking[]`: the items are visible but `blocks=false`; no blocking dialog markup is present.
34. UNPRICED: output contains "NOT PRICED" and the `unpriced.missing_codes`; `blocks=false`.
35. Skipped (each of TIMEOUT, HTTP_5XX, CIRCUIT_OPEN, NETWORK_ERROR): output contains "OmniSyn: not checked", `blocks=false`; for HTTP_401 and HTTP_403 it also contains the configuration-fault text.
36. Settlement with `medisave: null` and `cash: 0` renders "Not assessed" for the first and "0" for the second, in the same panel; the rendered numbers match the fixture's text for each non-null value; the Twig source contains no `round`, `number_format`, `+`, `-`, `*` or `/` arithmetic over amounts.
37. A response containing HTML/script text in `reason` is escaped in the output.

**H. Outbox**
38. A skipped check inserts exactly one `omnisyn_outbox` row with valid enum `reason`, `encounter_ref`, and an idempotency key matching the pattern; repeating the same skip does not insert a second row.
39. Running the runner while the fake server returns 5xx leaves `recorded_at` NULL, increments `attempts`, and moves `next_attempt_at` later; the retry request carries the identical Idempotency-Key and a different `jti`. When the fake server then returns 201 with `{"recorded":true,"event_id":"1"}`, `recorded_at` is set and no further request is made for that row.
40. The posted event body has exactly `kind`, `encounter_ref`, `reason`, `occurred_at` with `kind` equal to `CHECK_SKIPPED`.
41. With `enabled=0`, the runner sends nothing and leaves rows unchanged.

**I. Fee sheet UI (manual or Selenium, documented in README)**
42. With the module enabled and configured, opening the fee sheet shows a "Check with OmniSyn" button and an OmniSyn status area. Opening any other page shows neither.
43. Clicking Save with a BLOCKED response keeps the user on the fee sheet and shows the blocking dialog; no billing rows were written (`SELECT COUNT(*) FROM billing WHERE encounter = ?` unchanged). With a CLEARED, REFERRED, UNPRICED or skipped response, Save completes as it does without the module (the same redirect and the same billing rows).
44. With the OmniSyn base URL unreachable, Save still completes and the badge reads "OmniSyn: not checked".

**J. Docs and gates**
45. `README.md` covers install, enable, configure (settings listed, key never written to disk by the module in plain text), role mapping, kill switch, the integration-test env vars by name only, and has a table of demo scenarios run (scenario, patient token used, expected status, observed status, date). The rows are filled by actually running the demo API; any scenario not run is marked "not run".
46. `openemr-cmd psr12-report`, `phpstan` (no new baseline entries), `rector-dry-run`, `codespell` and `phpunit-isolated` pass. `npm run lint:js` passes for the module's JS.
47. `git diff master --stat` shows no change to any file outside `interface/modules/custom_modules/oe-module-omnisyn/`, `tests/**` and `docs/work/omnisyn-module/` (checked by `npm run check:lane`).
48. Optional integration test (skipped unless all three env vars are set): ping returns `ok:true`; a PUT then validate of a synthetic patient returns a response the decoder accepts; a POST CHECK_SKIPPED returns `recorded:true`. Test output and the repository contain no env values.

## 5. File ownership

**Engineer** may edit: everything under `interface/modules/custom_modules/oe-module-omnisyn/**` (src, public, templates, scripts, `table.sql`, `cleanup.sql`, `composer.json`, `version.php`, README, `docs/MAPPING.md`). Its own unit tests for new code may go under `tests/Tests/Isolated/Modules/OmniSyn/Engineer*/` only if the orchestrator allows; by default all tests are tester-owned. It must not edit `sql/**`, `version.php` at the repo root, `src/**`, `library/**`, `interface/forms/**`, `.claude/**`, `.github/**`, `phpstan*`, `.phpstan/**`, `AGENTS.md`/`CLAUDE.md`, any test or fixture, and must not read `tests/**/OmniSyn/Acceptance/**`.

**Tester** may edit: `tests/Tests/Isolated/Modules/OmniSyn/**` (unit tests with a module autoloader like `tests/Tests/Isolated/Modules/Weno/WenoStateWritesTest.php:21-39`), `tests/Tests/Isolated/Modules/OmniSyn/fixtures/**` (synthetic responses, a reference HS256 implementation inside the test), an `acceptance/` subtree for held-out tests, and the optional env-gated integration test. It must not edit product source, and fixtures must use fake sentinel secrets and no real credentials or env values.

**Planner**: only `docs/work/omnisyn-module/plan.md`.

Off limits to everyone: `sites/**`, `public/assets/**`, `swagger/**`, `docs/omnisyn/openapi.json` (read only).

## 6. Invariants at risk

| Invariant | Risk | Guard |
|---|---|---|
| strict types, native types | many new files | AC 1, phpstan level 10, no `mixed` without narrowing; DTOs are `final readonly` |
| Core must not name module classes | the hook could tempt a core edit | listeners only in the module; no core file edited (AC 47) |
| Request input via Symfony `Request`; no `$_GET`/`$_POST`/`filter_input` | entry scripts need input | `CurrentRequest::get()` in thin entry points only; controllers take `Request` |
| No direct output; Twig; `QueryUtils`; nowdoc SQL | settings, outbox, breaker tables | all HTML in `templates/*.twig`; all SQL in repositories using `<<<'SQL'` |
| Schema via sql upgrade only, no `AFTER`, no migrations | module tables | `table.sql` uses `#IfNotTable` guards (AC 3); no root `sql/` change, so root `v_database` is untouched (OQ-13) |
| Catch must rethrow `\Error`/`\Exception`; no `$e->getMessage()` to users | client failure handling | only named PSR-18 exceptions caught; user text is fixed strings; a test greps for `getMessage` in `Web/` |
| Clinical data skipped on write must be reported | patient sync / mapper dropping a field | every dropped or omitted value yields a visible local note (AC 27, 28) |
| Audit events inside a transaction | the outbox and patient sync write on the module's own tables, not inside core transactions | no `EventAuditLogger` events claimed by the module; if added later, queue until after commit |
| Compliance output (C-CDA/FHIR/QRDA/Direct) | none touched | n/a; `docs/architecture/compliance.md` not applicable |
| ACL | checks reach OmniSyn and show billing data | settings: `admin/manage_modules`; check endpoints: `AclMain::aclCheckForm('fee_sheet')` (same gate as `new.php:43`) plus a valid session pid/encounter; CSRF on every POST |
| Secrets | key, salt, JWT in logs/files | CryptoGen at rest (AC 6), logger contract (AC 21), no env read in `src` (AC 8) |
| No PHI to a third party | a mapper mistake leaks identity | closed allow-list per endpoint and a schema-driven test (AC 25); HMAC tokens; `insurance_data` never read |
| Clinical safety: a false BLOCK or a missed block | the UI could re-derive status | `blocks` computed once, server-side, `=== 'BLOCKED'` (AC 32, 33) |

## 7. Risks

- The UI hook is DOM-based, so a core markup change in the fee sheet breaks it (no event exists). The README lists the field names it relies on; a Selenium smoke test is recommended.
- `requestSubmit(submitter)` after an async check needs browser verification with the legacy `onsubmit="return validate(this)"` handler at `new.php:1050`. The Save buttons use `name`, so the submitter must be passed. If a target browser fails this, the fallback is a hidden input mirroring the button name.
- The module's own PHP entry points are new files under `interface/`. The `legacy-directories` check may need an admin override.
- Fee-sheet lines the module does not understand (products in `prod[*]`, ippf fields) are ignored by design.
- The outbox actor can be removed or re-roled after enqueue; the stored role is used as is (the action was already done by that user).
- Background services only run with cron or while a user is logged in. A site with neither will not flush the outbox. The README must say so.
- Auto-check on save adds the call latency (up to the timeout) to every Save; the timeout setting is the control.

## 8. Open questions (the user decides; the plan does not invent answers)

1. **Missing sources for required or key fields.** (a) `residency` is required by the patient PUT and by nothing in OpenEMR. Which patient layout field (or other source) should supply it, and what are the value mappings to SC/PR/EP/MDW? Without it no check can run. (b) `tosp_codes`: which OpenEMR `code_type` holds TOSP codes, and what happens on more than 20 codes (the module will not truncate)? (c) `primary_diagnosis`: what is the rule for "primary" (OpenEMR has no flag)? (d) `claim_type` and `care_setting`: any source, or accept omitted and an admin POS map? (e) `gross_sgd` and `line_items`: the module may not do money math. Do you allow sending per-line `billing.fee` unchanged (needs a line `type` with no source), or a single straight summation, or omit both and let OmniSyn price from `tosp_codes` alone? (f) Do you want the accident / MC fields mapped from `form_misc_billing_options` in a later version?
2. "Show numbers exactly as returned": PHP prints decoded JSON `420.00` as `420`. Is that acceptable, or do you require the original text (which needs a raw-number-preserving decoder)?
3. The brief says the three values come "from env only". Do you want (a) the settings page to be the only runtime source and env used only by the integration test and for operators typing the values in, or (b) a runtime fallback to env when a setting is empty? The plan assumes (a).
4. `STATUTORY_OVERRIDE` (in the OpenAPI `Status` enum) is not in the brief. Proposed: show the panel and never block. Confirm.
5. Patient token prefix: the module produces `OEMR-<hmac>`. The OpenAPI examples and the demo use `SYN-P01`. Are demo scenarios expected to use a `SYN-` token for pre-seeded patients (an override mapping pid to token), or is the module-generated `OEMR-` token always used and created with PUT?
6. A user mapped to both roles: the plan picks `CLINIC_CLERK` (least privilege). Should it instead refuse? And for an unmapped user, is the local "not available for your role" state acceptable instead of a CHECK_SKIPPED event?
7. The OpenAPI `CheckSkipReason` also has `OUTAGE_SIMULATED`, which the brief does not list. The plan never emits it (it is a demo-side value). Confirm.
8. Errors with no enum value: 400, 422 (other than the idempotency case), 404 after resync, 429 and other 4xx. The plan reports them as `SCHEMA_MISMATCH` (400/422/404) and `NETWORK_ERROR` (429/other 4xx). Is that right, or should they not queue an event?
9. Circuit breaker thresholds and the event-retry backoff cap are not given. The plan makes them settings with defaults in one `Defaults` class. What defaults (failure count, cooldown, backoff cap, outbox interval) do you want?
10. JWT `iat`: use the current time exactly, or backdate a few seconds for clock skew (still `exp - iat <= 60`)?
11. Body `facility_id` and JWT `facility`: the plan sends the same opaque HMAC token for both. Does OmniSyn expect its own facility codes instead (a mapping table in settings)?
12. Kill switch semantics: with it off, should queued CHECK_SKIPPED rows keep waiting and flush on re-enable (the plan), and should "Test connection" be disabled while off (the plan)?
13. Is admin approval of the `legacy-directories` gate expected for a new module under `interface/modules/custom_modules/`? Also, root `version.php` `v_database` and `sql/` are not touched (module-owned `table.sql` only). Confirm that is acceptable.
14. BLOCKED handling: the plan blocks the Save with a dialog and offers "Go back" only. Is there a supervisor "save anyway" path? That would be a policy decision and, if a decision is recorded anywhere, it must not use `decided_by`. Also: is a Selenium/E2E check of the fee-sheet hook required for acceptance, or is a manual run documented in the README enough?
15. Is ACL via existing ACOs (`admin/manage_modules`, the fee-sheet form ACL) enough for "ACL setup", or do you want a dedicated ACO (for example `omnisyn/check`) created by an install script? A custom ACO needs GACL changes beyond `table.sql`.
16. The patient attribute `age` is derived from the date of birth by an existing core helper. Is that derivation allowed under "the module never computes numbers", or should age be a stored layout field?

## 9. Decisions (user said "go with the defaults"; supersedes section 8)

Answers to questions 4-16 are the proposed defaults in that list (see the bracketed values in the orchestrator's question list):
- Q2 decimals: `420.00` shown as `420` is acceptable. Q3: settings page is the only runtime source; env is used only by the integration test.
- Q4: `STATUTORY_OVERRIDE` shows the panel and never blocks. Q5: the module generates `OEMR-<hmac>` by default and also supports an optional admin-set pid-to-token override (so a synthetic patient can map to a seeded `SYN-Pnn` demo token).
- Q6: both roles -> CLINIC_CLERK; unmapped user -> local "not available for your role" message, no call, no event. Q7: `OUTAGE_SIMULATED` is never emitted.
- Q8: 400/422/404 -> `SCHEMA_MISMATCH`; 429 and other 4xx -> `NETWORK_ERROR`. Q9: breaker 5 failures / 60 s cooldown; backoff cap 15 min; outbox tick 5 min (all settings, defaults in one `Defaults` class).
- Q10: `iat` = now - 5 s, `exp` = iat + 60 s at most. Q11: same opaque facility token for JWT `facility` and body `facility_id`.
- Q12: kill switch off -> queued events wait and flush on re-enable; Test connection disabled. Q14: BLOCKED dialog offers "Go back" only; manual browser run documented in README (no Selenium required).
- Q15/Q18: reuse existing ACOs (`admin/manage_modules`, fee-sheet ACL); module-owned `table.sql` only, no `version.php`/`sql/` change. Q16: `age` via the existing core helper.

Questions 1-3 had no safe default. Conservative decisions (the user may override):
- Q1 `residency`: admin setting names the patient field that holds residency plus a value map to SC/PR/EP/MDW. If the field is unset or the value unmapped, the module makes NO call and shows a local "OmniSyn: patient residency not recorded" state (not a CHECK_SKIPPED event, since no check was attempted). Never guessed or defaulted.
- Q2 `gross_sgd` / `line_items`: the module never sums or computes. `gross_sgd` and `claim_type` and `care_setting` are OMITTED from the mapped body unless the clerk types them into optional pass-through inputs on the OmniSyn panel, which are sent exactly as entered (validated against the OpenAPI enums/range only). Listed in docs/MAPPING.md. Note: the OmniSyn fixtures send `gross_sgd` in 47 of 48 scenarios, so checks without it may return UNPRICED or weak results; flag this in README.
- Q3: `tosp_codes` come from billing lines whose code_type is chosen in settings (default: unset, then omitted); more than 20 codes -> field omitted and a visible local note, never truncated. `primary_diagnosis`: first justified diagnosis in line order only if exactly one diagnosis code exists, otherwise omitted.

Reference (read-only, source/docs/fixtures only, never `.env` files): the OmniSyn repo at /home/ubuntu/workspace/omnisyn-poc; request/response fixtures in packages/engine/test/fixtures/scenarios_43.json (synthetic, 48 scenarios).
