# oe-module-omnisyn

Asks OmniSyn SG to check one encounter from the OpenEMR fee sheet before it is billed, and shows the answer without reinterpreting it. For the check, the module transports, authenticates and displays: every rule, cap and amount in the settlement, the payer split and the bill total comes from OmniSyn. The one addition is the patient printout (below), which also lists items, the clinic and the patient name read from OpenEMR.

**Synthetic data only.** Do not connect this module to real patient data.

## What it does

- Adds a "Check with OmniSyn" button and a status area to the fee sheet, and checks on Save.
- Authenticates each call with a fresh HS256 acting-user token (60 seconds at most, new `jti` every request, never stored or logged).
- Sends only opaque tokens, codes and allow-listed non-identifying attributes. See `docs/MAPPING.md`.
- Blocks the Save only when the returned `status` is exactly `BLOCKED`. `REFERRED` never blocks, even when it carries `blocking` items. `UNPRICED` shows "NOT PRICED".
- Shows OmniSyn ERR codes as returned: as code chips under the status badge, and as the per-item code on blocking, referred, correction and advisory rows.
- Fails open and visibly: when OmniSyn cannot answer, billing continues, the badge reads "OmniSyn: not checked", and a CHECK_SKIPPED event is queued and retried with the same Idempotency-Key until OmniSyn records it.
- Never edits or resolves OmniSyn tasks and never sends a decision. The claim and task refresh is accepted only for a claim whose `encounter_ref` matches the encounter open in the session.
- Shows the result as a panel: status pill, settlement instruction id, the first advisory message (or first blocking reason), the bill and what the patient pays, a payer split bar and table, advisory chips and a counter checklist, all taken from the response. Amounts are shown as returned (no rounding, `S$` prefix, thousands grouped in the integer part only, `Not assessed` for a null). Layout: a title with the settlement instruction id, the Bill and Patient pays figures, a payer-sequence bar (segments proportional to the payer amounts, same colours as the step circles; none while the status is `UNPRICED` or the Bill is unknown) and a four-column table (step, payer with a one-line description, what the counter does, amount). The panel reads `settlement.*`, and from the optional `detail` object `maf_applied_sgd`, `gross_before_maf`, `ip_ceiling.plan_id`, `ip_ceiling.plan_name` and `employer_plan`; each is optional and a missing or wrongly typed value is simply left out. When MAF applies, a first MAF row is shown, Bill and the footer `Total accounted for` show `gross_before_maf`, and a `Claimable total` line shows `settlement.total`; the patient printout shows the same figures: with MAF it lists a first `Medication Assistance Fund (MAF)` payer row, and its Total bill, the "You pay today" note and the saved-items comparison use `gross_before_maf`, so the rows add up to the Total bill; without MAF it uses `settlement.total`. When `maf_applied_sgd` is larger than `gross_before_maf` the figures are inconsistent, so the panel and the printout ignore MAF and behave as if it had not applied (no MAF row, `settlement.total`). The printout sentence for a fully covered bill also names the Medication Assistance Fund when the MAF row is shown. Known total and Prevented leakage are no longer shown, and the counter checklist is unchanged. The MAF display has not been verified against a live OmniSyn run. The checklist is a counter aid kept in the browser only; it does not affect Save, the confirm box or anything sent to OmniSyn. It is shown only when OmniSyn returns checklist entries.
- Prints a patient cost estimate ("Print patient cost estimate", shown with the checklist for a result that is not `BLOCKED` or `UNPRICED`). The module re-reads the stored claim result for the open encounter and renders a standalone A4 document into a hidden frame. The printout shows the bill total, what the patient pays and each payer amount as OmniSyn returned them, and the item fees as stored, all in one money format: a whole amount has no decimals (`2000.00` prints as `S$2000`), any other amount has at least two decimals (`12.5` prints as `S$12.50`), digits are never rounded and there is no thousands separator. The on-screen panel keeps the returned digits unchanged. Read from OpenEMR and shown on the printout only: the clinic name, address and phone (facility of the encounter), the patient's name (`patient_data`; it is read only when the user also holds the patients/demographics ACL (`aclCheckCore('patients', 'demo')`), otherwise it is not read at all and the printout shows a blank name line, as it does when the name is empty) and the saved fee-sheet items (`billing` rows of the encounter, not diagnoses, with their stored fee). The printout always shows the patient token (the pseudonym OmniSyn already receives, printed exactly as OmniSyn knows it) in its own box, with or without the name, so the insurer can look the claim up by it; if no token is available the print is refused (reason `no-token`). The name, clinic and items are never sent to OmniSyn, never written to a log, the outbox or the check response, and never shown on the on-screen panel. The response is sent `no-store` and one audit event is written for the print, without the name, and one for each refused or denied print attempt (a reason code only). The items are listed only when their fees add up (in cents) to the printed Total bill (`gross_before_maf` when MAF applies, else `settlement.total`); otherwise the printout shows the total bill alone and the clerk is told to save the fee sheet and check again. The sum is used for that comparison only and is never printed.

**Known limitation (printed token).** The claim result OmniSyn returns carries no patient token, so the printout derives the token from the patient at print time. That pseudonym equals what OmniSyn received for the claim unless the token override setting changes between the fee-sheet check and the print; the printed token then differs from the one OmniSyn holds and the insurer's lookup by it fails. Do not change the token override while estimates are open.

## Install

1. Copy the module directory to `interface/modules/custom_modules/oe-module-omnisyn`.
2. In Administration, Modules, Manage Modules, register and install it. The install runs `table.sql`, which is safe to re-run and creates `omnisyn_settings`, `omnisyn_outbox`, `omnisyn_circuit`, `omnisyn_patient_sync`, `omnisyn_encounter_panel` (the claim type and care setting last checked per encounter, shown locked when the fee sheet is reopened) and a background service row named `OmniSynOutbox`. The row's handler is the namespaced function `OpenEMR\Modules\OmniSyn\run_outbox_task` (defined by `scripts/outbox_task.php`; a function, not `Class::method`, because some core releases only accept a function name). `table.sql` also repairs an existing row that still names the old handler, changing only `function` and `require_once` (never `active`, the interval or the schedule). `table.sql` runs again on a Module Manager install or SQL upgrade action and on every provisioning run, so a site without provisioning gets the repair the next time one of those runs.
3. Enable it. Enabling switches the background service on, disabling switches it off.

`cleanup.sql` removes the module tables and the background service row.

### How the `omnisyn_encounter_panel` table gets created

The table is created by `omnisyn-provision`, which runs `table.sql` on every `up` (the `#IfNotTable` guard makes that idempotent). It is not created by the Module Manager on an upgrade: raising `$v_patch` in `version.php` only changes the version string recorded at install, and the Module Manager offers no SQL upgrade because the module has no `N_N_N-to-N_N_N` upgrade files. A site that does not run provisioning gets the table only on a fresh install or when `table.sql` is run by hand. Until the table exists a saved sheet shows Claim type and Care setting editable and blank, as for a sheet never checked (the Gross SGD stays locked to the saved fees), with a logged warning; a completed Check still returns its result and logs a warning that the values could not be remembered; and Reset demo skips the table and goes on.

## Provisioning from the environment

`bin/provision.php` sets a site up from environment variables, so a fresh volume comes back configured. It runs from the command line as the web server user (it refuses to run as root), prints nothing, and exits 0 on success or skips, 1 when a step failed. Run it with `php bin/provision.php --site=default`. The key is never logged or printed.

What one run does, in order:

1. Registers the module, runs `table.sql` (safe to repeat) and, on the first run only, enables the module and its background service. After that first run a module an admin switched off stays off.
2. Stores the settings below. The integration key is stored encrypted.
3. Adds the residency field: a `TEXT` column on `patient_data` and a text row in the demographics layout, when the stored residency field is the one the variables ask for. An existing column or row is never changed. This is schema work done at run time, the same statement the layout editor issues, because the field name is configurable.
4. Nothing at provisioning for the menu: the "OmniSyn Settings" entry under Modules is added by the module on every page load, whether the check is on or off, for users with admin / manage_modules.
5. With `OMNISYN_SEED_DEMO=1` only: the synthetic band codes together with the code lists (MOH TOSP procedures, service codes, diagnoses, prices and two fee-sheet categories; see below), then the residency map entries and sixteen synthetic patients.
6. With `OMNISYN_SEED_DEMO=1` only: the demo role-map entries, then three demo login users (see "Demo users").

With no `OMNISYN_*` variable set at all, a run changes nothing and writes one log line. An invalid value (a URL that fails the settings page rules, an unknown ACL group, a bad token) is skipped and the other settings still apply. Each run writes exactly one log record that lists item names (applied, present, skipped, failed) and never a value.

If the residency field is set to a column the demo patients' insert fills itself (such as `pubpid`, `fname`, `lname`, `DOB` or `sex`), the demo patients are skipped and the report names the skip.

Existing values are never overwritten. The URL, integration id and key are filled when empty or absent. Every other setting is filled only when its row is absent, because a row that exists, even an empty one, is an admin save.

| Variable | Meaning | Format | Default | Effect |
|---|---|---|---|---|
| `OMNISYN_BASE_URL` | OmniSyn base URL | https URL (http only for localhost), no credentials, query or fragment; trailing `/` removed | none | Stored as `base_url`. |
| `OMNISYN_INTEGRATION_ID` | Integration id | non-empty text | none | Stored as `integration_id`. |
| `OMNISYN_INTEGRATION_KEY` | Integration key | non-empty text; only a trailing newline is removed | none | Stored encrypted as `integration_key`. |
| `OMNISYN_ROLE_MAP` | ACL group to role mapping | entries `ACL group title=CLINIC_CLERK` or `=CLINIC_DOCTOR`; the group must exist | none | Stored as `role_map`. One bad entry refuses the whole value. |
| `OMNISYN_TOSP_CODE_TYPE` | Code types that hold TOSP codes | comma-separated code-type keys; only letters, digits, underscores, commas and spaces are accepted | `CPT4` (once any variable is set) | Stored as `tosp_code_types`. |
| `OMNISYN_RESIDENCY_FIELD` | Patient field holding residency | letters, digits and underscores | `citizenship` | Stored as `residency_field_id`; drives the column and layout row (step 3). |
| `OMNISYN_RESIDENCY_MAP` | Residency text to code | entries `VALUE=SC`, `PR`, `EP` or `MDW` | `Singaporean=SC` and `Permanent Resident=PR` | Stored as `residency_map`. |
| `OMNISYN_PATIENT_TOKEN_OVERRIDES` | Fixed tokens for chosen patients | entries `PID=TOKEN`, token `SYN-...` or `OEMR-...` | none | Stored as `patient_token_overrides`. |
| `OMNISYN_KILL_SWITCH` | Start with the check off | `1`, `true`, `yes` or `on` (any case) is on; anything else is off | unset | Seeds an absent `enabled` row only, see below. |
| `OMNISYN_SEED_DEMO` | Seed synthetic demo data and demo users | exactly `1` | unset | Steps 5 and 6, including the code lists. Any other value seeds nothing. There is no separate variable for the code lists. |
| `OMNISYN_DEMO_PASSWORD` | Password of the demo users | any non-blank text | `demo` | Read while seeding (`OMNISYN_SEED_DEMO=1`, when a demo user is created); stored only as a hash, never logged. With `OMNISYN_DEMO_LOGIN_PICKER=prefill` the web process also reads it and publishes it on the login page (see "Demo login picker"). |
| `OMNISYN_DEMO_LOGIN_PICKER` | Demo account dropdown on the login page | exactly `1` (username only) or `prefill` (also the password), case-sensitive and not trimmed; anything else is off | unset | Read by the web process, not by provisioning; also needs `OMNISYN_SEED_DEMO=1`. See "Demo login picker". |

List variables take entries separated by a newline, a literal backslash and n, or a semicolon; blank entries are ignored.

The kill switch variable is the inverse of the settings page label. The page checkbox "Turn the OmniSyn check on (kill switch)" turns the check on when ticked, while `OMNISYN_KILL_SWITCH=1` keeps it off. The variable only seeds an absent `enabled` row: with the row absent, a truthy value stores off; otherwise the check starts on when the URL, id and key are all stored; an `enabled` row that already exists is never changed, whatever the variable says. To switch a running site off, use the settings page.

Demo seed (`OMNISYN_SEED_DEMO=1`): adds the codes `1B 1C 2B 2C 3A 3B 4A 5A 5B 7C MSP` of type CPT4 (no fee) where missing, the code lists described under "Code lists" below, and sixteen patients with pubpid `SYN-P01` to `SYN-P16` (first name `Synthetic`, last name the `Pxx` suffix), the same patients, ages and residencies as the OmniSyn demo database: P01 38, P02 32, P03 56, P04 78, P05 68, P06 29, P07 44 (`Permanent Resident`), P08 41 (`Employment Pass`), P09 7, P10 35, P11 72, P12 31 (`Migrant Domestic Worker`), P13 58, P14 61, P15 44 and P16 34; the others are `Singaporean`. Ages are the age on the day the patient is created. The four residency texts are added to the stored residency map where the text is absent (`Employment Pass=EP`, `Migrant Domestic Worker=MDW`, plus the two defaults); an entry you set is never replaced. Their token overrides (`pid` to `SYN-Pxx`) are added where that pid has none and the token is not used by another pid; each token that is not added is reported as `token_override.<pubpid>` skipped. An existing patient with the same pubpid is never modified, so the ages drift as time passes (the module syncs the computed age to the shared OmniSyn patient, so after a birthday it changes that patient); "Reset demo" repairs this. No encounter, billing line or patient diagnosis is seeded; the ICD10 rows are code-list entries. Synthetic data only. See `docs/CLERK_PARITY.md` for which clerk scenarios of the OmniSyn demo can be done again from the fee sheet.

### Code lists

Part of the same demo seed (`OMNISYN_SEED_DEMO=1`), added by the same step as the band codes with one insert-if-missing rule, so the fee sheet shows real descriptions instead of `OmniSyn demo code 1B`. Each part is added only where the row is missing; an existing code, price, diagnosis or category is never changed or deleted.

- 2,115 MOH TOSP procedure codes and 5 `OSD-*` demo procedure codes, type CPT4 (the default `tosp_code_types`). The band is the first token of the text, for example `[3A] BREAST, ...`, and the short text is `TOSP 3A`.
- 23 `OS-*` outpatient service codes, type HCPCS (not a TOSP code type, so a line with one is not sent as `tosp_codes`).
- 50 ICD10 diagnoses in `icd10_dx_order_code` (skipped with a report entry when the table is absent).
- A standard-level price (`prices`) for each code this run adds that has a fee (41 in the data).
- Two fee-sheet categories (`superbill` list options): `omn_tosp` and `omn_svc`.
- A fee overlay (`data/catalogue/fee_overlay.json`, kept apart from the dump files so their counts and SHA-256 stay valid): the nine TOSP codes that demo scenarios add and that the dump leaves without a fee (`SA701B SA702B SA704B SA705B SA706B SA710B SA711B SA702R SA804B`) get a fee (the scenario gross of the dump's priced twin code of the same band; a demo list price, not a MediSave cap, and the check never reads it). It is applied on every provisioning, so a stack seeded earlier is repaired: `codes.fee` and the standard price are set only where the code has no fee and no standard price, and the category only where it is empty; a fee an admin set (0.00 included) is never changed, and a re-run writes nothing. Reported as `codes.fees`. `SITE-LOCAL-1` stays unpriced.
- The code types CPT4, HCPCS and ICD10 are switched on when they are off, and the report names each one it changed. This is the only change to an existing row. A site that has no such code type gets that part skipped and reported, never an error.

The report entries are `codes` (the CPT4 codes: band codes and TOSP codes), `codes.hcpcs`, `codes.icd10`, `codes.prices`, `codes.fees`, `codes.superbill` and `codes.activate.<KEY>`. The code writes of one run are one database transaction, so a failure leaves no partial list; the demo seed is then recorded as failed by class name and the patients are not seeded in that run.

The check sends a catalogue procedure code as its TOSP band (see `docs/MAPPING.md`), because the OmniSyn engine prices bands.

Provenance: the TOSP list is the public MOH TOSP 2026 schedule (updated 1 Jun 2026) of procedure codes and their rankings, as in the OmniSyn repository's `tosp_procedures.csv`. The `OSD-*` and `OS-*` codes and every fee are invented for the demo; fees are not official MOH or insurer figures. ICD-10 descriptions are the standard short and long titles. The module ships no CPT descriptors (the CPT4 type slot is only named). This is synthetic demo data only. The TOSP list comes from public Ministry of Health information, shipped with the module as reference data.

The data is in `data/catalogue/*.json` (rows exactly as written). `data/catalogue/manifest.json` records the source dump's file name, its SHA-256 and the row counts. The dump itself is not committed. `php scripts/build_catalogue.php <dump> <output dir>` rebuilds the files from the dump byte for byte; it is a developer tool and is never run at provisioning.

## Demo users

### WARNING: demo accounts with a known password

The demo users and their default password `demo` exist only when `OMNISYN_SEED_DEMO` is exactly `1`; without it nothing here is created. `demo` is a publicly known credential. Never create these accounts on a production install, on a stack that holds real data, or on one reachable from an untrusted network. `OMNISYN_DEMO_PASSWORD` overrides the default (provisioning reads it only while seeding, hashes it with the site's configured algorithm, and never stores it in plain text, logs or reports it; the one exception is `OMNISYN_DEMO_LOGIN_PICKER=prefill`, which publishes it on the login page, see "Demo login picker"). Provisioning never modifies an existing user, on a re-run or otherwise; its only write to an existing demo user is adding the `OmniSyn Fee Sheet` group described below, and only the admin-run "Reset demo" button restores marked demo users (see "Reset demo"): a user that already exists is not modified, and changing `OMNISYN_DEMO_PASSWORD` later does not change an existing password. To lock a demo account, set it inactive or delete it. The demo logins stop working after the site's password expiry (`password_expiration_days`, grace time included) counted from their creation, because OpenEMR has no forced-change-at-first-login flag and this feature leaves the expiry setting alone. `demo_clerk` and `demo_billing` are in the stock `Clinicians` group so the fee sheet opens (stock Front Office and Accounting have no `encounters/coding` access). They are NOT fee-sheet-only: in a stock install `Clinicians` grants write access to patient medical data, encounter authorization, coding and notes, drugs and the gacl log. `Clinicians` is deliberately left out of the role map. The demo role map also maps `Administrators` to CLINIC_DOCTOR, but only on a fresh deploy whose stored role map is absent or empty, so every member of `Administrators` becomes a CLINIC_DOCTOR for the OmniSyn check there. A site that already has any role map entry never gets that mapping added, because an admin may have left it out deliberately.

| Username | Name | ACL groups | OmniSyn role |
|---|---|---|---|
| `demo_clerk` | Demo Clerk | Front Office, Clinicians, OmniSyn Fee Sheet | CLINIC_CLERK (through Front Office) |
| `demo_doctor` | Demo Doctor | Physicians | CLINIC_DOCTOR (through Physicians) |
| `demo_billing` | Demo Billing | Accounting, Clinicians | CLINIC_CLERK (through Accounting) |

The group `OmniSyn Fee Sheet` is created by provisioning (with `OMNISYN_SEED_DEMO=1`) and has one ACL that grants only `acct/bill` (return value `view`), the check the fee-sheet option and code search endpoints make, which neither `Front Office` nor `Clinicians` passes. The grant is not limited to those endpoints: core calls `aclCheckCore('acct', 'bill')` with no return value on other pages too, and `view` only blocks checks that ask for `write`. Members of the group can therefore also open the other pages whose `acct/bill` check asks for no return value: payment deletion in `interface/patient_file/deleter.php`, the receipt view of `front_payment.php` (recording a payment needs `write`, which the group lacks), `ub04_form.php` (it opens on `acct/bill`; every POST action in `ub04_dispose.php` needs `acct/bill` `write`, which the group lacks) and, when the ClaimRev Connect module is installed, its pages with a plain `acct/bill` check such as `payment_advice_post.php`. That is the unavoidable footprint of `acct/bill`. It is narrower than the stock `Accounting` group, which also carries EOB entry, discounting and financial reporting. It is added to `demo_clerk` only (at creation, by "Reset demo", and by provisioning for an existing `demo_clerk`), is never mapped to an OmniSyn role, and does not change `Clinicians` or the role map. For an already seeded `demo_clerk` every provisioning run adds the group, only when the user still carries the demo marker and exactly one row has that name; no group is ever removed, a user that is not a marked demo user, or that has no ACL group at all (reported `access.<username>.no_groups`, like the seeder's `.no_groups`), is not touched, and a group an admin already tuned keeps its ACL (only a missing ACL is added).

The users are placed in the first active facility. Passwords are written by the module directly with the core hashing class, so the site's password strength rules are not applied and no global setting is changed.

Role map: the entries `Front Office=CLINIC_CLERK`, `Physicians=CLINIC_DOCTOR`, `Accounting=CLINIC_CLERK` and `Administrators=CLINIC_DOCTOR` are added to the stored role map when that group title has no entry and the group exists. This applies even when a role map is already stored, but an existing entry is never replaced, even when it differs. The exception is `Administrators=CLINIC_DOCTOR`, which is added only when the stored role map is absent or empty. The existing `admin` user is not created or changed; only its group `Administrators` gets the mapping.

A user whose group or the facility is missing is skipped and named in the report. If the groups cannot be assigned to a newly created user, the rows just created for it are removed and the user is reported as failed. A stored role map that is not a plain JSON object of strings is left alone and reported as skipped.

## Reset demo

### WARNING: destructive action

The button exists only with the flag `OMNISYN_SEED_DEMO=1`: the settings page shows a "Reset demo" section only when `OMNISYN_SEED_DEMO` is exactly `1` in the web container's environment (byte for byte: `1 ` or ` 1` is off, unlike provisioning, which trims). The compose file passes `OMNISYN_SEED_DEMO` to the `openemr` service by bare name. The endpoint `public/reset_demo.php` checks the flag again on every request and answers 404 without it. It accepts POST only, with the session's CSRF token and the words `RESET DEMO` typed into the confirmation field.

Who may use it: the same users as the settings page (ACL `admin` / `manage_modules`).

What it does, in one database transaction: it finds the demo patients (pubpid, first name and last name all equal a catalogue entry, byte for byte), deletes them and the rows that depend on them (hard deletes, except `documents`, which are flagged deleted and keep their files, as core does), removes the module's queued events and sync rows for them and the stale demo token overrides, runs the demo seed again (CPT4 band codes, the sixteen demo patients, the residency map entries, their token overrides, and the code lists), and restores the three demo accounts. Afterwards it sets their ACL groups and adds missing demo role-map entries (an entry you set is never replaced). The reset never deletes or changes a code, price, diagnosis or category: the code lists are codes, not patient data, so they are only added again where missing (inside the same transaction, so a failure rolls the whole reset back). The reported figure `codes_added` is the number of code rows the seed added (band codes plus code list codes); prices, diagnoses, categories and activations are not counted in it. It then writes one audit event `demo-reset` that holds counts only, and shows a report of counts: no names, ids or passwords.

Tables deleted from (each bound to the matched patient ids): `addresses`, `amc_misc_data`, `amendments`, `amendments_history`, `ar_activity`, `ar_session`, `batchcom`, `billing`, `care_team_member`, `care_teams`, `categories_to_documents`, `ccda`, `claims`, `clinical_plans`, `clinical_rules`, `clinical_rules_log`, `contact`, `contact_address`, `contact_relation`, `contact_telecom`, `dated_reminders`, `document_templates`, `documents`, `documents_legal_detail`, `drug_sales`, `employer_data`, `erx_ttl_touch`, `external_encounters`, `external_procedures`, `form_encounter`, `form_vital_details`, `forms`, `gprelations`, `history_data`, `immunization_observation`, `immunizations`, `insurance_data`, `issue_encounter`, `lbf_data`, `lbt_data`, `lists`, `lists_medication`, `lists_touch`, `medex_outgoing`, `medex_recalls`, `notification_log`, `oe_faxsms_queue`, `omnisyn_encounter_panel`, `omnisyn_outbox`, `omnisyn_patient_sync`, `onetime_auth`, `onsite_documents`, `onsite_portal_activity`, `onsite_signatures`, `openemr_postcalendar_events`, `patient_access_onsite`, `patient_birthday_alert`, `patient_care_experience_preferences`, `patient_data`, `patient_history`, `patient_reminders`, `patient_review_request`, `patient_statements`, `patient_tracker`, `patient_tracker_element`, `patient_treatment_intervention_preferences`, `payments`, `person`, `person_patient_link`, `pnotes`, `prescriptions`, `pro_assessments`, `questionnaire_response`, `report_itemized`, `rule_patient_data`, `shared_attributes`, `task`, `therapy_groups_participant_attendance`, `therapy_groups_participants`, `transactions`, `uuid_registry`, `voids`, and `form_*` data tables of the patients' visit forms (rows with `id` = the form id, and, for tables that group several rows under one `form_id` such as `form_clinical_notes`, rows with that `form_id`; only the demo patients' own rows when the table has a `pid` column).

`oe_faxsms_queue` (FaxSMS module table, deleted by its `patient_id` column; a fax assigned to a demo patient carries that patient's phone numbers and fax image, so it would be left as stale patient-linked data; the table or column is skipped when the module or its patient-column upgrade is absent) is covered like the others. Left alone on purpose (audit logs are kept): `api_log`, `audit_master`, `direct_message_log`, `extended_log`, `log`, `log_comment_encrypt`, `payment_processing_audit`. Not purged for a stated reason: `phone_numbers` (its `foreign_id` is the owner id of an insurance company or pharmacy record, not a patient key, so a delete by patient id could remove another owner's row; a patient's contact numbers are stored in `contact_telecom`), `era_auto_post_claim` (only references a claim), `notes` (keyed by document id; documents are only flagged deleted) and `procedure_order` (a demo patient with orders makes the reset refuse). The patients' contact data is purged: `contact` rows with `foreign_table_name` `patient_data` and `foreign_id` equal to the patient id, their `contact_address`, `contact_telecom` and `contact_relation` rows, the `addresses` rows only they use, relations from other contacts that target the patient, and `person_patient_link` rows (linked by `patient_data.id`). A `person` record (with its own contact rows and the relations that target it) is deleted only when every `person_patient_link` it has is to a demo patient and no contact that is neither a demo patient's nor its own relates to it; a person that a real patient or another contact still uses is left. `form_vital_details` has no patient key (its `form_id` is the `form_vitals` id) and is deleted by the demo patients' vitals form ids before the `form_vitals` rows. A `documents` row is flagged deleted and its `foreign_id` set to 0 so a patient that later gets the same id does not inherit it; the file stays on disk. Every other table that holds a demo patient's chart, portal, reminder, tracker or billing rows is purged too, because the re-seeded patients reuse the old patient ids and would otherwise inherit leftovers. Also left: document files on disk; the remote OmniSyn service; the login sessions and MFA registrations of the demo users. Real patients and users are never touched. If a catalogue patient id is held by a record that is not a demo patient, or a demo patient has an `eye_mag`, `physical_exam` or `procedure_order` visit form or any procedure order, the reset refuses before it writes anything.

Patient ids are not stable: core gives a new patient `MAX(pid) + 1` (there is no sequence), so the new demo patients get fresh ids when other patients were added after them, and the same ids again when the demo patients held the highest ids. Do not rely on either. The OmniSyn tokens (`SYN-Pxx`) stay the same. Anything outside the module that remembers a demo patient id, such as a bookmark or an open chart tab, may break or may show the new patient with that id. A row in one of the left-alone tables above that is keyed to an old demo id is not removed, so when the id is reused it shows on the new patient; clear those rows by hand if you created any.

Demo user marker: a user counts as a demo user when its `info` field is the module's demo label and its username is a catalogue username (exactly one row must match). An administrator who sets that label on a real user that has a demo username opts that user in: the reset then resets its password and profile.

Passwords: a missing demo user is created again; a user with the demo marker gets `active=1`, the catalogue profile and groups, its password reset to `OMNISYN_DEMO_PASSWORD` (or `demo` when unset), its password history and failed-login counters cleared. A user with a demo name but no demo marker is skipped and never modified. Reset restarts the password expiry window. Not as a demo user: while you are logged in as `demo_clerk`, `demo_doctor` or `demo_billing`, even with admin rights, the reset is refused (409); log in as a different administrator.

Atomicity: the patient delete, the new seed, the user rows, the role map and the settings are committed together or rolled back together. The ACL groups are written afterwards by core's ACL layer, outside that transaction. If that step fails the report shows "users whose groups could not be set" and you press Reset again. Core's automatic query audit rows are written on their own connection, so a rolled-back run can still leave `log` rows. Two resets at once are refused (a database lock); the second gets a 409.

This is not `OMNISYN_RESET_VOLUMES`: it does not wipe volumes or reinstall OpenEMR.

## Demo login picker

### WARNING: a convenience for demo stacks only

With `OMNISYN_DEMO_LOGIN_PICKER` set, the OpenEMR login page shows a "Demo accounts" dropdown that lists the demo users `demo_clerk`, `demo_doctor` and `demo_billing`. Choosing one fills the username field; you still press the normal Login button. The module changes nothing in core files, the login request or who may log in.

- `OMNISYN_DEMO_LOGIN_PICKER=1` fills the username only and focuses the password field. No password is sent to the browser; the page notes that the password is the demo password of the stack (`demo` unless `OMNISYN_DEMO_PASSWORD` was set).
- `OMNISYN_DEMO_LOGIN_PICKER=prefill` also fills the password field. This PUBLISHES the demo password to anyone who can open the login page. Use it only on a stack that holds no real data and is not reachable from an untrusted network.
- `OMNISYN_SEED_DEMO=1` must also be set in the web container, otherwise the picker is off. Any other picker value, or an unset one, is off and the login page is unchanged. The compose file passes these variables to the `openemr` service by bare name, which also puts `OMNISYN_DEMO_PASSWORD` into the web server's environment when you set it.
- `OMNISYN_DEMO_LOGIN_PICKER` must be exactly `1` or `prefill`: it is case-sensitive and not trimmed (`Prefill` or ` 1` is off), unlike `OMNISYN_SEED_DEMO`, which is trimmed.
- The compose file hands `OMNISYN_DEMO_PASSWORD` to the web (`openemr`) container even in mode `1`, so it is visible there to `phpinfo()`, `getenv()` and any module, although the picker never reads it in mode `1`. It is needed in the web container only for `prefill`; do not set it there otherwise.
- The picker lists only users that exist, are active and carry the demo marker, and only from the fixed demo catalogue; other users are never listed. If none exist, nothing is shown.
- The picker is absent until the module is enabled (the provisioning run enables it on first boot, so the first page load before that has no picker). A module an admin switched off shows no picker.
- `OMNISYN_DEMO_PASSWORD` changed later does not change an existing demo user's password, so `prefill` can then fill a wrong password.

## Deploying with Docker

**Primary way: one self-contained file.** `docker/docker-compose.yml` brings up a complete demo stack with no second file: MariaDB, the stock OpenEMR image with this module directory bind-mounted read-only into it, and the one-shot `omnisyn-provision` service. It is a proof-of-concept stack with the production example's default passwords (change `MYSQL_ROOT_PASS`, `MYSQL_PASS` and `OE_PASS` before real use; synthetic data only). Ports default to 8080 and 8443 (`HTTP_PORT`, `HTTPS_PORT`). The stack uses the OpenEMR 8.6.0 image pinned by digest in `docker/docker-compose.yml`. It differs from the image named in `docker/production/docker-compose.yml`. The walkthrough capture (provisioning, the fee sheet panel and every group) ran end to end against it on 2026-12-25.

```bash
export OMNISYN_BASE_URL OMNISYN_INTEGRATION_ID OMNISYN_INTEGRATION_KEY   # set these in your shell: <set in your shell>
cd interface/modules/custom_modules/oe-module-omnisyn/docker
docker compose -p omnisyn up --detach
docker compose -p omnisyn wait omnisyn-provision   # only when a script must know it finished
```

**Add to an existing stack.** If you already run OpenEMR with compose, use the override `docker/compose.provision.example.yml` instead. It adds only the one-shot sidecar, `omnisyn-provision`. It uses the same image and volumes as your `openemr` service, waits until `openemr` is healthy (so OpenEMR's own auto-configure has finished), runs `bin/provision.php` as the `apache` user, and exits. A failing sidecar does not stop `openemr`, and `restart: on-failure:3` limits a persistent failure to three retries.

```bash
export OPENEMR_IMAGE=<the image your openemr service uses>
export OMNISYN_BASE_URL OMNISYN_INTEGRATION_ID OMNISYN_INTEGRATION_KEY   # set these in your shell: <set in your shell>
docker compose -f docker-compose.yml -f interface/modules/custom_modules/oe-module-omnisyn/docker/compose.provision.example.yml up --detach
```

(That override command is for the existing-stack case; the single file needs no `-f`.)

Do not add `--wait` to this command: compose reports an error ("container omnisyn-provision exited (0)") once the one-shot sidecar has finished, even though provisioning succeeded. `openemr` has its own healthcheck, so `docker compose up --detach --wait mysql openemr` still works for the main services. When a script must know the sidecar finished, run `docker compose wait omnisyn-provision` (it returns the sidecar's exit code) or read `docker compose logs omnisyn-provision` and its exit code.

**Sidecar user id.** The sidecar bypasses the `openemr` image entrypoint, so the `apache` user has not adopted `HOST_UID` and `HOST_GID`; it was verified only with the default uid 1000. On a host with another uid, do not use the sidecar; run the script inside the running `openemr` container instead: `docker compose exec -u apache openemr php /var/www/localhost/htdocs/openemr/interface/modules/custom_modules/oe-module-omnisyn/bin/provision.php` (pass the `OMNISYN_*` variables with `-e NAME` for each one). Adding `HOST_UID` or `HOST_GID` to the sidecar is not enough.


### Resetting the volumes on deploy

`OMNISYN_RESET_VOLUMES` is a token, not a switch. Unset or empty: nothing is ever wiped. Set to any value: when the `mysql` or `openemr` container starts, before its main process, it compares the value with the one recorded in the file `.omnisyn-reset-token` inside the volume. If they differ, the volume is emptied and the value is recorded; if they are equal, nothing happens. So restarts, crash restarts and redeploys with the same value keep the data, and changing the value resets. The first start with a value on a volume that has no marker also resets it, once.

```bash
OMNISYN_RESET_VOLUMES=$(date +%s) docker compose -p omnisyn up --detach --force-recreate
```

**`always` (demo redeploys).** With `OMNISYN_RESET_VOLUMES=always`, each volume (database, sites, logs) is wiped whenever its container is newly created, so every redeploy that recreates the containers returns to the seeded state. A plain `docker restart` or a crash restart of the same container does not wipe, because the container records that it has started in the file `/.omnisyn-container-seen` in its own writable layer (not in a volume); a recreated container has no such file. The container prints `omnisyn: resetting <volume> (new container)`. The value `always` is stored as the volume marker, so switching later to a token value resets once more. The redeploy must recreate the containers, otherwise nothing is wiped: run `docker compose -p omnisyn up --detach --force-recreate` with no service names, so both `mysql` and `openemr` are recreated. This is for demos only: every such redeploy irreversibly deletes the data, with no backup.

After changing `OMNISYN_RESET_VOLUMES`, recreate BOTH `mysql` and `openemr`: run `docker compose up --detach --force-recreate` with no service names. Each container wipes its own volume independently, so recreating only one leaves the database and the sites folder out of step (for example a fresh database with an old sites folder).

An existing demo user that has no ACL group at all (left by a crash between creating the user and assigning its groups) is reported as `user.<name>.no_groups` (skipped); it is not repaired or modified.

- A changed token deletes, irreversibly and for this compose project only: the database (`databasevolume`), the OpenEMR sites folder (`sitevolume`, restored from the image's pristine copy so OpenEMR installs itself again as on a new volume) and the files in the log volume (`logvolume01`; its directories stay). There is no backup step. The container prints one line per volume, `omnisyn: resetting <volume> (token changed)` (or `(new container)` for `always`), and never the value. A volume that is not a mounted volume at the expected path is not touched.
- Leaving the same value set is safe: it resets nothing a second time. A platform can use the commit sha of the deploy as the value, so every new commit starts clean.
- The wipe happens in the `mysql` and `openemr` services of `docker/docker-compose.yml` only. The override `docker/compose.provision.example.yml` does not reset anything, and neither does a stack you run yourself.
- WARNING: a changed token means irreversible data loss. Do not set it on a stack that holds anything you want to keep.

- A key passed as a compose environment variable is visible through `docker inspect` and in `/proc` inside the sidecar. Prefer an `--env-file` kept outside the repository, or a secret store, and limit who can run `docker inspect` on the host.
- Variables are passed by bare name under `environment:`, so compose copies the values from your shell or from an `--env-file` you keep outside the repository. No value belongs in a committed file.
- The module directory must be present inside the container at `/var/www/localhost/htdocs/openemr/interface/modules/custom_modules/oe-module-omnisyn`: bind-mount it, or `COPY` it into a derived image. The development-easy stack already bind-mounts the repository.
- The sidecar runs on every `docker compose up`, not on a bare container restart. State lives in the database volume, so only a fresh volume needs it.
- Re-running is safe: nothing that exists is overwritten, no row is duplicated. A module an admin disabled after the first run stays disabled, and a changed value in the settings page is kept even if the variable differs. The `provisioned` row in `omnisyn_settings`, written last on the first run, is what makes an admin's later disable permanent; a module that is registered but disabled before that row was written is enabled by the next run.
- The key never appears in an exception trace because the image's CLI runs with `zend.exception_ignore_args=On` (checked in the flex image's `/etc/php85/php.ini`). The provisioner also logs only item names and exception class names. If you run a different image, keep that setting On.
- Enabling the module in Manage Modules also applies steps 2 and 3, but only when the variables reach the web server process, which php-fpm usually prevents. The script is the supported path.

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

The settings page keeps its key and the salt encrypted in the database. The salt is created once, when its row is absent. A salt row that cannot be read or decrypted is never replaced (that would change every token and reference); the module then reports itself as off until it is repaired. If the module tables are missing or the settings cannot be read, the module is treated as disabled and the page loads normally. The module reads environment variables only at provisioning (`bin/provision.php`, see below), never while serving requests, and never writes a key to disk in plain text.

## Security

- The base URL is admin-trusted: only a user with module management rights can set it. It must be https (http only for localhost), without credentials, query or fragment. The host must be a plain ASCII name (letters, digits, dots, hyphens) or an IP literal in brackets: percent escapes, non-ASCII characters (including Unicode dots), backslashes, control characters and IPv6 zone ids are refused. Link-local IP literals are refused: 169.254.0.0/16, fe80::/10, the AWS IPv6 metadata address `fd00:ec2::254`, and IPv6 forms that embed a link-local IPv4 address: IPv4-mapped (`::ffff:0:0/96`, such as `::ffff:169.254.169.254`), IPv4-translated (`::ffff:0:0:0/96`), NAT64 (`64:ff9b::/96`), 6to4 (`2002::/16`) and IPv4-compatible (`::a.b.c.d`). A bracketed IPv6 literal that cannot be parsed is refused. Numeric IPv4 spellings (decimal such as `2852039166`, hex such as `0xa9fea9fe`, octal such as `0251.0376.0251.0376`, and a trailing dot) are read as inet_aton does, and a numeric host that cannot be read is refused. DNS names are not resolved, so a name that resolves to a link-local address is not caught. This is a known and accepted risk (decided 2026-12-12): the setting is admin-only, and a connect-time address check in the HTTP client was left out of this proof of concept. Loopback and private addresses are accepted on purpose, because on-premise and local test servers use them; point the module only at a host you trust.
- The module sends requests only to the configured host and sends nothing while the kill switch is off.
- If the module is enabled in Manage Modules but fails to start (tables missing, settings or key store unreadable), it fails closed: no script, button or request. The cause is logged, and an admin who opens the settings page sees a warning that the module failed to start instead of the form.

## Saved fee sheet toolbar

When the encounter has saved fee lines (billing rows that are active and are not diagnoses), the toolbar shows:

- Gross SGD as the sum of the saved fees, locked (read only); if the saved fee is missing or malformed the field stays editable and blank, and the Check asks for the amount;
- Claim type and Care setting as last stored by a Check, locked;
- no Demo scenario dropdown.

The stored values are the LAST CHECKED ones, kept in `omnisyn_encounter_panel` (one row per encounter, written after every completed Check). A sheet saved before this feature, or never checked, has editable blank selects, and the first Check stores them. A new sheet (no saved lines) behaves as before.

Limitation: the locked Gross SGD is the sum at load time. If the clerk edits a fee line and presses Save, the Save-time check still posts the old gross until the sheet is reloaded. Workaround: save, reopen the sheet, then Check. To change a locked Claim type or Care setting, delete the saved lines, save and reopen: the sheet is new again and the next Check overwrites the stored row.

Limitation: the stored Claim type and Care setting are whatever the last Check posted, not what was saved. If the clerk hand-edits them after a Check, or a Check was skipped, the stale value is locked on the saved sheet and is sent to OmniSyn on every later Check. The only way back to editable fields is to deactivate or delete the saved fee lines. An encounter whose lines are billed counts as saved, so there is no way out in the UI for it.

Demo reset: the reset removes the `omnisyn_encounter_panel` rows of the demo patients, but the reset report and the audit counts do not include them.

## Fields the clerk can type

Because OpenEMR has no source for `claim_type`, `care_setting` or `gross_sgd`, the toolbar offers inputs for them. They are sent as entered after enum or range validation (a number is normalised, so 007.50 is sent as 7.5), and are never computed. `gross_sgd` is parsed as a JSON number, so a value with more than about 15 significant digits would not round-trip exactly; amounts of normal precision are unaffected. `gross_sgd` is required for every claim type except `ONCOLOGY` and scheme `CDL`, which price from line items (a blank claim type is not exempt, and a workplace accident (except on a `WORK_INJURY` claim) or CDMP with a chronicity still needs it). When the clerk leaves it blank, the module does not call OmniSyn: the panel shows "Enter the gross amount", Save is held until an amount is entered and checked, and nothing is queued, because nothing failed. `0` is an amount and is sent. A typed value that is not a number, is negative or is above the limit is not sent, so it gets the same message plus the note that the value was not valid. If OmniSyn still answers 400 for a missing gross, the panel shows the same message and the event is not queued; any other 400 is still shown as "not checked" with a contract fault (see "OmniSyn's 400 message" below). There is no "save without checking" override.

### OmniSyn's 400 message

Only an HTTP 400 other than the missing-gross answer may show OmniSyn's own text. `OmniSynClient::errorMessage` cleans it (format characters removed, whitespace collapsed, capped at 300 characters), and the badge shows it escaped. It is never logged or stored. The validate request is not resent for that answer, but a skipped event is queued in the outbox like any other skipped check.

The module cannot check whether OmniSyn's text repeats patient data. Integrators should confirm with OmniSyn that its 400 text never contains patient data, because the text reaches the clerk's browser and any cache on the way.

### Optional claim facts (More OmniSyn fields)

Under the three inputs, a closed "More OmniSyn fields" section lets the clerk type optional claim facts that the validate API already accepts: screening, exclusion, panel specialist, named doctor, enrolled clinic, approved e-LOG amount; scheme and CDMP chronicity; referral source, service and scan type; accident flag, status, reference, days since accident, service type, MC days and light duty days; service class and other payer paid; admission reference; and oncology line rows (type, amount, optional code and drug code). Scheme and CDMP chronicity are always shown; the other groups show only for the claim types they apply to; the set of keys, their enums, pick-lists and bounds all come from one catalog (`src/Mapping/ClerkFieldCatalog.php`), and each bound names its contract source. A value is sent as typed, except that a number is normalised (007.50 is sent as 7.5): "not given" is left out, "no" is sent as `false`, `0` is sent as `0`, nothing is computed or defaulted. A value that fails its rule is dropped with a note and never echoed. The module has no input for names, free text or line-item drug names. The reference fields (accident, admission, line code, drug code) are checked in two layers. The accident and admission references must start with one of three agreed prefixes (`PA-ACC-`, `WICA-`, `OMN-EP-ADM-`) and also pass nine structural rules; line item code and drug code have no agreed prefix and get the structural rules only, which is best effort. The rules stop values with 8 or more digits, exactly 7 digits ending in a letter, and fragmented digits, but not every NRIC or phone number with letters inserted. Residual risks: a person's name after an allowed prefix with a digit still passes, 7-digit prefixed values (for example PA-ACC-123-4567 and PA-ACC-8123-A-456) still pass, and the prefixes are fixed in code. A reference without an allowed prefix, or with 8 or more digits, is refused. The rule list, examples and residual risks are in the Identity guard section of `docs/MAPPING.md`. In 7 probes against the OmniSyn demo API on 2026-12-14 the server did not refuse the name-like values, so do not rely on its PHI scan as a second line of defence; details in `docs/CLERK_PARITY.md`. See `docs/MAPPING.md` for the rule of every key.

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

An optional test is skipped unless all three variables are set in the shell: `OMNISYN_BASE_URL`, `OMNISYN_INTEGRATION_ID`, `OMNISYN_INTEGRATION_KEY`. Only the provisioning script reads them (see "Provisioning from the environment"); nothing that serves a request does.

## Demo scenario dropdown (fee sheet)

On a demo stack (`OMNISYN_SEED_DEMO=1`), the toolbar of a synthetic `SYN-Pxx` patient carries a "Demo scenario" dropdown. It offers the scenarios of that patient from `data/demo_scenarios.json`: every workbook scenario except S41 (47 of 48; S41 needs identity fields the module refuses by design) and the presets ERR-15, ERR-18, ERR-25 and UNPRICED. Every entry has a fee step in `docs/omnisyn/walkthrough/capture/scenarios.json` and is a copy of it (keep the two in step; `DemoScenarioDataParityTest` checks it), so none is dropdown-only. Choosing one adds its code lines through the fee sheet's own code search and fills the toolbar. It sends nothing to OmniSyn by itself, and it is not shown for other patients or without the seed flag. A scenario whose claim type, care setting or extra key is not known to the toolbar is dropped and logged. The core form adds a diagnosis line without a description, so the dropdown carries the stored ICD10 description of each diagnosis code in `codes[].description` of the option's `data-fill` JSON. It is the long description core saves on Save, read from `icd10_dx_order_code`. It is an empty string for CPT4 and HCPCS codes and for a diagnosis code that is not stored. The dropdown writes it as text into the line's empty description cell after the reload. Display only: nothing extra is posted. A code that is not in the table shows its code only.

**Two prices, on purpose.** The codes table keeps the catalogue price of each code (`data/catalogue/`), which is one price for a code that several scenarios share. A scenario's Gross is the amount it claims (`panel.gross`, unchanged). Before this change the saved fee-sheet fees and Gross drifted apart for 18 of the 51 scenarios (a desync). Now a code entry of `data/demo_scenarios.json` may carry an optional `fee`, a plain decimal with at most two decimals and above zero, and the dropdown fill writes it into the price input of the matching fee-sheet line (type and code), overwriting an earlier price of the same code. Core then saves the line fee as price times units (1), so the saved non-diagnosis lines add up to the scenario's Gross. The line keeps the scenario amount and the codes table keeps the catalogue price; they intentionally differ. The fee is never sent to OmniSyn (the request body carries no price) and `omnisyn_gross_sgd` still carries `panel.gross`.

- 17 scenarios carry a `fee`: S05, S06, S08, S20, S23, S25, S28, S34, S35, S37, S38, S40, S43, S44, S45, S46 and S48. For a single-code scenario the fee is its Gross. The other scenarios have no `fee` because their catalogue prices already add up to Gross.
- UNPRICED is the deliberate exception and has no `fee`: its code is site-local with no published price, and a priced line would contradict what the scenario tests (the engine answer UNPRICED).
- S28 split is an assumption: the workbook gives only the total 4200 (Combined Gastroscopy plus Colonoscopy with Polypectomy), not a per-line amount. SA710B keeps its catalogue price 2200 and OSD-2B-POLYP carries the rest, 2000.
- A user without the `acct/disc` or `acct/bill` right has core ignore the posted price, so the line falls back to the codes-table price; the demo clerk has the right.
- The walkthrough screenshots and `observed.json` still show the old fee column for those 17 scenarios until someone runs a recapture (out of scope here); a recapture records the new amounts.


## Demo scenarios

The scenario-by-scenario comparison with the OmniSyn clerk screens (reproducible, partial, gap) is in `docs/CLERK_PARITY.md`. A step-by-step walkthrough with input and output screenshots for the main scenarios is in `docs/omnisyn/walkthrough/README.md` at the repository root (`../../../../docs/omnisyn/walkthrough/README.md`).

Rows are filled only by running the demo API. Anything not run says so. The first row comes from `OmniSynIntegrationTest` run against the demo host with synthetic data; the other rows come from the same test class and `OmniSynFailOpenLiveTest`. The fail-open row covers the client outcome only, not the badge in a browser.

| Scenario | Patient token used | Expected status | Observed status | Date |
|---|---|---|---|---|
| Cleared with no corrections | SYN-P01 (fixture `scenario_s01`) | CLEARED | CLEARED, settlement total/corp/cash matched the fixture | 2026-12-12 |
| Advisory | SYN-P01 or SYN-P06 (reference scenario S03, fixture `scenario_s03_advisory`) | ADVISORY | ADVISORY, 2 corrections, settlement total/corp/cash matched the fixture | 2026-12-12 |
| Blocked | SYN-P01 or SYN-P06 (reference scenario S02, fixture `scenario_s02_blocked`) | BLOCKED | BLOCKED, blocking count matched the fixture | 2026-12-12 |
| Referred | SYN-P01 or SYN-P06 (reference scenario S38, fixture `scenario_s38_referred`) | REFERRED | REFERRED | 2026-12-12 |
| Unpriced | SYN-P01 (reference probe X18, code `9Z`, fixture `scenario_x18_unpriced`) | UNPRICED | UNPRICED, medisave and cash null (the live run returned it) | 2026-12-12 |
| Server unreachable (fail open) | none (closed local port, no credentials) | not checked | Skipped outcome (NETWORK_ERROR or TIMEOUT), no exception; the browser badge was not exercised | 2026-12-12 |

## Asset URLs

Every static asset URL the module emits carries `h=<first 12 hex characters of the file's sha256>`, so a redeploy that changes a file also changes its URL and a browser or CDN cache keyed on the full URL cannot serve the old copy. The build counter `v` is kept where the module builds the URL itself; the settings page uses the hash as its `v` value. A file that cannot be read gets the counter alone and a warning in the log.
