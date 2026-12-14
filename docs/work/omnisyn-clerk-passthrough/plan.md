# Plan: OmniSyn clerk pass-through fields (phase 2)

Branch `feat/omnisyn-clerk-passthrough` (stacked on PR 9). Module: `interface/modules/custom_modules/oe-module-omnisyn` (called "the module" below). Test root: `tests/Tests/Isolated/Modules/OmniSyn/` (called "T").

## 1. Goal and non-goals

**Goal.** Let a clerk type, on the existing OmniSyn panel of the fee sheet, the optional claim facts that the OmniSyn validate API already accepts and prices but the module never sends (screening, exclusion, scheme, referral, accident facts, COB and e-LOG amounts, admission link, oncology line amounts). Each value is validated against a closed rule per key, sent exactly as entered, and left out when empty. Result: the P and G scenarios in `docs/CLERK_PARITY.md` that are only blocked by missing keys become reproducible from OpenEMR, and the matrix says so with evidence.

**Non-goals.**
- No computing, defaulting, summing or inferring of any value (the module still never sums fee lines, never turns "not given" into 0 or false).
- No identity or free text on the wire: `patient_name`, `nric`, phones, names, `screening_label`, `injury_description`, line-item `drug_name`/`cancer_type`/`indication` stay refused.
- OUT of scope, not touched: the patient-attribute PUT (guardian limit, tier, usage, `mcaf_signed`, `exclusion_active`, `pa_policy_id`) and the e-LOG request and variance pre step (S22, S26, S08/ERR-14 fix). They need patient-record or OmniSyn-side actions; stay G/R-with-note as today.
- The claim_type `SOC` question stays an open item in `CLERK_PARITY.md`; the module's claim type list is unchanged.
- No new endpoint, no change to auth/ACL, tokens, outbox schema, `ResultPresenter` result logic, or `sql/`.

## 2. Design

### 2.1 Key decisions (source: missing-key column of `docs/CLERK_PARITY.md`, contract `packages/contracts/src/claims.ts` in the reference repo, copied into `docs/omnisyn/openapi.json`)

Rule: a key becomes enterable only if a P/G row of the matrix lists it as missing. Everything else is deferred, so the surface stays small and each key has a scenario that proves it.

| Key | Decision | Rule (bounds come from the contract, never invented) |
|---|---|---|
| `screening`, `exclusion`, `panel_specialist`, `named_doctor`, `at_enrolled_clinic` | include | tri-state boolean: not given / yes / no; wire text `true`/`false`; "no" is sent as `false`, "not given" is omitted |
| `scheme` | include | enum from the contract's modelled schemes (CDMP, CDL) |
| `cdmp_chronicity`, `service_class`, `accident_flag`, `accident_status` | include | enum, values from the contract enums (`CDMP_CHRONICITIES`, `SERVICE_CLASSES`, `ACCIDENT_FLAGS`, `ACCIDENT_STATUSES`) |
| `referral`, `service`, `scan_type`, `service_type` | include | closed pick-list (see 2.2); `referral` list = contract `VALID_REFERRAL_SOURCES` plus any other value used by a fixture |
| `accident_ref`, `admission_token` | include | `Token` pattern from the contract plus the identity guard (2.3) |
| `days_since_accident` | include | non-negative number up to the contract max |
| `mc_days`, `light_duty_days` | include | whole number up to the contract max |
| `other_payer_paid_sgd`, `approved_log_sgd` | include | amount, same rule as the existing `gross_sgd` (`AmountInput` range from the contract) |
| `line_items` (ONCOLOGY) | include, narrowed | rows of `type` (enum `LineItemType`), `amount` (amount rule), optional `code` / `drug_code` (Token + guard); max rows from the contract. `drug_name`, `cancer_type`, `indication` refused (free `Label` text). Whether the engine still prices S31 without drug names is proven live, not assumed (open question 1) |
| `valid_referral`, `diagnosis_on_chronic_list`, `claim_as_chronic`, `use_public_scheme`, `payer_order`, `benefit_type`, `symptom_code`, `procedure_intent`, `condition_type`, `accident_date`, `first_visit_date`, `accident_confirmed`, `mom_ireport_ref`, `employer_log_ref`, `episode_token`, `cancer_type`, `active_primaries`, `maf_applied_sgd`, `cdl_drawn_month`, `cancer_services_drawn_year`, `pa_policy_id`, `secondary_pa_policy_id`, `mcaf_signed`, `exclusion_active` | defer | no P/G scenario lists them as missing; adding them later is one catalog row |
| `screening_label`, `injury_description`, `patient_name`, `nric`, `as_of` | refuse | free text, identity, or server-owned |

### 2.2 Code structure (all new classes `final`, `declare(strict_types=1)`, namespace `OpenEMR\Modules\OmniSyn\Mapping`)

- `ClerkFieldCatalog`: the single table of enterable keys: wire key, kind (tri-state, enum, token, pick-list, amount, whole number, number), allowed values or bounds, UI group (claim types it applies to), label text. Every bound or enum value carries a comment naming its contract source. Module-owned keys (`patient_token`, `encounter_ref`, `facility_id`, `tosp_codes`, `primary_diagnosis`, `service_date`, `claim_type`, `care_setting`, `gross_sgd`) are not in it and can never be overwritten by it.
- `ClerkFieldParser`: boundary parser. Input: the two request arrays `omnisyn_extra` (key to string) and `omnisyn_lines` (list of rows). Output: `ClerkFields` plus notes. It follows the existing `grossInput` style: whole numbers become `int`, decimals `float`, no exponent, no sign, no whitespace inside; anything else is dropped with `FeeSheetMapper::NOTE_PASSTHROUGH_DROPPED` (existing text reused; one note per dropped value, never the value). An unknown key in the posted array is dropped with the same note.
- `ClerkFields`: readonly value object; its constructor re-checks every entry against the catalog, so a snapshot built by hand cannot carry an unvalidated value. Parse once at the edge, trust after.
- Wiring: `CheckController` reads `$request->request->all('omnisyn_extra')` and `all('omnisyn_lines')` (Symfony `Request`, no superglobals); `SnapshotFactory::fromPost` and `FeeSheetSnapshot` get one new trailing optional `ClerkFields` parameter (default empty), so existing callers and tests keep working and it is not a breaking change; `FeeSheetMapper::map` copies the values to the body after its own keys, then calls `BodyAllowList::assertValidate`.
- `BodyAllowList`: `VALIDATE` (full contract copy) stays as is, so `docs/omnisyn/openapi.json` sync tests keep passing. Add a narrower module-side constant for sendable line item keys (`type`, `amount`, `code`, `drug_code`); `assertValidate` checks line items against it, so a line item carrying `drug_name` fails with `DisallowedFieldException` even though the contract allows it. `LINE_ITEM` stays the contract copy.

### 2.3 PHI guard

Token-alphabet fields can still carry an identifier, so the catalog applies an identity guard to clerk-typed values only (module-derived tokens such as the HMAC hex of `encounter_ref` are not checked). The full rule text is in `docs/MAPPING.md`, section "Identity guard"; this is the summary.

- Layer 1, prefix allow-list: `accident_ref` and `admission_token` only (`PREFIXED_KEYS`) must start, case-sensitively, with `PA-ACC-`, `WICA-` or `OMN-EP-ADM-` (`REFERENCE_PREFIXES`) and have at least one more character.
- Layer 2, nine structural rules (a) to (k), with (e) and (f) removed as subsumed by (j) and (i): applied to those two keys and also to line item `code` and `drug_code`, which have no agreed prefix and so get structural rules only (best effort).
- Pick-list keys accept only listed values, so they cannot carry identity.
- Residual risks: a name after an allowed prefix with at least one digit (for example `PA-ACC-TAN-AH-KOW-1`) passes; values with 7 or fewer digits pass, including `PA-ACC-123-4567` for references and `AB-123-4567` for line codes; the prefix list is fixed in code (a module setting is a proposed follow-up); references such as `WICA-2024-0099` are refused (8 or more digits).
- The server-side PHI scan is not relied on: 7 live probes on 2026-12-14 did not get a PHI refusal for name-like values (see `docs/CLERK_PARITY.md`, Live evidence). This guard is the only one. Fixture `accident_ref` and `admission_token` values must pass the guard (criterion 1).

### 2.4 UI (template `templates/omnisyn/toolbar.html.twig`, `public/js/omnisyn-fee-sheet.js`, `public/css/omnisyn.css`)

- Under the existing three controls, a `<details class="omnisyn-more">` with summary "More OmniSyn fields" (closed by default). Inside, one `<fieldset>` with a `<legend>` per group, each carrying a `data-claim-types` attribute generated from the catalog (the catalog is the only source of which claim types show which group). Groups: General (screening, exclusion, panel specialist, named doctor, approved e-LOG), CDMP/scheme, Specialist outpatient (referral, service, scan type, named doctor), Accident (flag, status, reference, days since, service type, MC days, light duty days), COB (service class, other payer paid), Pre/post (admission token), Oncology (line rows with add/remove buttons).
- Progressive disclosure is DOM only: the JS shows the General group always and the others whose `data-claim-types` contains the selected claim type (empty selection shows General only). A hidden group is also `disabled`, so its values are not posted. The JS decides nothing else.
- Accessibility: every control has a `<label for>`; groups are fieldset/legend; tri-state is a native `<select>` (Not given / Yes / No); amounts are `<input type="text" inputmode="decimal">` (not `type=number`, so the typed text reaches the server unchanged); add/remove buttons are `<button type="button">` with accessible names; no `name` attribute on any control (so nothing is posted to the fee sheet itself), same as today.
- i18n: labels, legends, summary and tri-state words through `xlt`/`xla`; option values through `attr`; enum codes shown as the raw code like the existing claim type list. CSRF unchanged: the same `csrf_token_form` field on the same `check.php` POST.
- Wire names, fixed so tester and engineer agree without seeing each other's code: `omnisyn_extra[<contract key>]` = string (booleans `true`/`false`, numbers as typed decimal text, enums and codes literally); `omnisyn_lines[<n>][type|amount|code|drug_code]`. Empty string means "not given". Existing `omnisyn_claim_type`, `omnisyn_care_setting`, `omnisyn_gross_sgd` are unchanged.
- XSS: all labels and options are rendered by Twig escaping from catalog constants; the JS builds rows with DOM APIs and `textContent`, never `innerHTML` with clerk text. The status area still receives only the server fragment.

### 2.5 Idempotency, retry and presentation

- `IdempotencyKeyFactory::forValidate` hashes the canonical JSON of the final body, so the key follows the body automatically: the same entries give the same key, a changed entry gives a new key. The body is built once per request, and the existing unknown-patient re-sync retry reuses that same body (no re-mapping). Not changed.
- The `CHECK_SKIPPED` outbox event body has exactly four keys (kind, encounter_ref, reason, occurred_at) and never carries the validate body, so there is nothing to drift on retry. This plan keeps it that way; the new fields must not leak into the event.
- `ResultPresenter` and `result_panel.html.twig` keep showing the API answer unreinterpreted. Only `ResultPresenter::toolbar()` may change, to pass the catalog to the toolbar template.

### 2.6 Docs

`docs/MAPPING.md`: every included key moves from "sent as omitted" to a row naming its rule; the "Line item keys" section says the narrowed set. `README.md`: one paragraph. `docs/CLERK_PARITY.md`: the "What the module sends" paragraph, the "Live evidence" section gets a new "Pass-through live run" subsection, and rows are reclassified by the rule in 2.7. `SOC` open item unchanged.

### 2.7 Reclassification rule

A row moves to R only if both hold: (a) the offline equivalence test (criterion 2) passes for it, and (b) the new live mode (criterion 9) matched its recorded expectation in the same session. Offline-equal but live-divergent becomes P with `liveDivergence` recorded (as UNPRICED does). Rows that still need an unsendable key or an out-of-scope action stay G with the reason. Nothing is reclassified on static analysis alone.

### Rejected alternatives
- Send the whole fixture payload from a hidden/debug path: bypasses the allow-list and the PHI guard.
- Free-text inputs validated by regex only: identity can fit any regex; pick-lists and typed values are safer.
- Gate keys server-side by claim type: would make the module decide validity; the API is the authority (it answers 422/advisories itself).
- One generic JSON textarea: no accessibility, no typing, no review.
- Add a patient-attribute editor now: separate PHI and ACL decision.

## 3. Acceptance criteria

Criteria 1 to 8 run offline in the throwaway container. Test inputs are the posted wire shapes in 2.4 sent through `Symfony\Component\HttpFoundation\Request`-built arrays and the real `FeeSheetPostParser`, `ClerkFieldParser`, `SnapshotFactory`, `FeeSheetMapper`, `BodyAllowList`.

1. **Sendable key list.** The set of enterable keys is exactly the "include" rows of 2.1 (derive from this plan, not from code). `BodyAllowList::VALIDATE` still equals the contract key list in `docs/omnisyn/openapi.json` (existing sync test stays green). Every value that appears in `reference.json` for an included key is accepted (token guard included).
2. **Offline equivalence.** For every scenario in `acceptance/parity/reference.json` of class P or G, except S41 and ERR-28 (identity, by design), build the posted wire entries a clerk would enter (bill rows for the CPT lines and one ICD line for the diagnosis code, panel values, `omnisyn_extra`, `omnisyn_lines`) and run the real chain. The resulting body, minus `service_date`, `facility_id`, `encounter_ref`, equals the fixture payload with these declared exceptions only: S31 without line `drug_name` and `cancer_type`; S33 and S35 `primary_diagnosis` is the code part only. Equality is on keys and on exact values and types (`2000` stays int, `false` stays false). Scenarios whose class is R still pass the existing test (criterion 10).
3. **No default, no compute.** With all new fields empty the body is byte-identical (canonical JSON) to the body built today for the same snapshot. A tri-state left "not given" never appears in the body; "no" appears as `false`; an amount of `0` appears as `0`; an empty amount never appears.
4. **Negative per key.** For each included key, each of the following yields a body without that key and exactly one `NOTE_PASSTHROUGH_DROPPED` note per dropped value, and no exception: an enum value outside the list, a boolean text other than `true`/`false`, a negative number, `1e3`, `12abc`, a value above the contract max, a decimal for a whole-number key, a Token with a space or `/`, an empty-after-trim value is simply omitted with no note, a pick-list value not in the list. Notes never contain the offending value.
5. **Identity refused.** `accident_ref` and `admission_token` set to an NRIC-shaped value (e.g. `S1234567A`, any case) or to `91234567` are dropped. A posted `omnisyn_extra[patient_name]`, `[nric]`, `[screening_label]`, `[injury_description]`, `[patient_token]`, `[encounter_ref]`, `[tosp_codes]` is dropped with the note and never reaches the body. A line item row with `drug_name`, `cancer_type` or `indication` makes `BodyAllowList::assertValidate` throw `DisallowedFieldException` when put directly into a body, and the parser drops such row keys with the note. `patient_name` and `nric` remain absent from `BodyAllowList::VALIDATE` and `PATIENT`; the existing PHI schema sweep test stays green.
6. **Retry and idempotency.** For identical request input the canonical JSON and `IdempotencyKeyFactory::forValidate` result are identical across two runs; changing any one pass-through value changes the key. In a controller-level test with an unknown-patient first answer, both `validate` calls receive an equal body. A skipped-check outbox event built after a check with pass-through fields has exactly the keys `kind`, `encounter_ref`, `reason`, `occurred_at` and none of the pass-through values.
7. **Answer shown unreinterpreted.** For one fixed API outcome, `ResultPresenter::present` output is identical whether the request carried pass-through fields or not, and the module adds no status words of its own (existing presenter tests unchanged and green).
8. **Toolbar render.** Rendering `toolbar.html.twig` with stub translation filters (the way the existing Twig render tests do): no control has a `name` attribute; every control has a `<label for>` that matches its `id`; every group is a `fieldset` with a non-empty `legend`; each group's `data-claim-types` is the catalog's list; labels pass through the translation filter (stub marks each translated string and none is bare); with a hostile string injected as a catalog label in the test, the HTML contains it escaped.
9. **Live run, module-built bodies.** The runner (`acceptance/parity/parity-runner.mjs`) has a new mode, usable with `--include-degraded`, in which each scenario's body comes from the module's real mapper (PHP run in a throwaway `openemr/openemr:latest` container, emitting JSON of id to body), not from the fixture. Its report lists, per scenario, the body sent, whether it equals the fixture payload under criterion 2's rules, and whether status, error codes and settlement match the recorded expectation. Precondition: demo usage rows cleared first (user approved; see risk 6). Pass: every P/G scenario that is offline-equal and not in an accepted-divergence list either matches live or is recorded as `liveDivergence` in `reference.json`; S41, ERR-28 are not sent. The runner self-test (`selftest.mjs`) covers the new mode offline with a fake emitter and a fake API and passes (`node selftest.mjs`, exit 0).
10. **Matrix consistency.** `ParityMappingTest` (updated by the tester to the new sendable set, `sendable_keys` in `reference.json` per 2.1) passes: every id has one matrix row; class and missing keys agree with the fixture; a row is R only per 2.7; the doc intro lists the new sendable keys.
11. **Docs.** `docs/MAPPING.md` has exactly one validate row per contract key as today, and no included key still reads "sent as omitted". Deferred and refused keys still do. A test greps this.
12. **Existing suite.** The full set under T (isolated PHPUnit) passes in the throwaway container except tests the tester has deliberately updated for the changed sendable set (listed in the tester's output). Net assertion count does not drop.
13. **Static checks the orchestrator runs where possible.** `php -l` on every changed PHP file exits 0; `npm run lint:js` exits 0 for the changed JS if node tooling is available. phpstan, phpcs and rector are not available in the throwaway container (see section 6).

## 4. File ownership

Engineer may edit (module root `interface/modules/custom_modules/oe-module-omnisyn/`):
- `src/Mapping/**` (new `ClerkFieldCatalog`, `ClerkFieldParser`, `ClerkFields`; edits to `FeeSheetSnapshot`, `SnapshotFactory`, `FeeSheetMapper`, `BodyAllowList`)
- `src/Web/CheckController.php`, and `src/Web/ResultPresenter.php` only the `toolbar()` method
- `templates/omnisyn/toolbar.html.twig`, `public/js/omnisyn-fee-sheet.js`, `public/css/omnisyn.css`
- `docs/MAPPING.md`, `docs/CLERK_PARITY.md`, `README.md`
- its own new unit tests only in a new directory `tests/Tests/Isolated/Modules/OmniSyn/Clerk/`; it must not read or edit anything under `acceptance/`.

Tester may edit: `tests/Tests/Isolated/Modules/OmniSyn/acceptance/**` (including `parity/reference.json`, `parity-runner.mjs`, `selftest.mjs`, a new PHP body emitter and new acceptance tests) and `tests/Tests/Isolated/Modules/OmniSyn/Support/**`. It must not edit product source, docs, or `Clerk/`.

Off limits to both: `phpunit*.xml`, `phpstan*`, `.phpstan/**`, `phpcs.xml.dist`, `rector*.php`, `eslint.config.mjs`, `.github/**`, `.claude/**`, `AGENTS.md`, `CLAUDE.md`, `sql/**`, `version.php`, `sites/**`, `swagger/**`, anything under `src/` outside the module, and the running containers `omnisyn-openemr-zmoegx-*`, `omnisyn-demo-z49e2n-*`.

Order:
1. Engineer: catalog, parser, value object, allow-list narrowing, controller/snapshot/mapper wiring (contracts first). Tester in parallel from this plan: criteria 1 to 8, 10, 11 and the runner mode.
2. Engineer: template, JS, CSS, MAPPING.md, README.
3. Orchestrator: gates, lane checks, throwaway-container run of T.
4. Tester (or orchestrator with the tester's tooling): live run (criterion 9) after clearing usage rows.
5. Orchestrator hands the tester's raw live report (not narrative) to the engineer for the docs-only reclassification of `CLERK_PARITY.md`; tester then updates `reference.json` classes to match; criterion 10 re-run.
6. Critic.

## 5. Invariants at risk

- **PHI / zero-identity payload** (module rule, `BodyAllowList`): new free-form-looking inputs. Guarded by closed catalog, pick-lists, token identity guard, narrowed line item keys, criteria 4 and 5, existing sweep test.
- **Strict types and no `mixed`**: parser reads `array<array-key, mixed>` from the request; narrow with `is_string`/`is_array` at the boundary, no casts, no `@var`. Every new file starts with `declare(strict_types=1)`.
- **Request input via Symfony `Request`**: only `$request->request->all(...)`/`getString`; no superglobals, no `filter_input()`.
- **No direct output, Twig only**; XSS: Twig escaping and DOM `textContent` (criterion 8).
- **PHPStan level 10, no baseline entries**: cannot be run here; the critic must read for array-shape and narrowing issues; the orchestrator runs it on the dev stack if one is available.
- **Core/module boundary**: all changes are inside the module; nothing in `src/`, `library/`, `interface/` core names a module class.
- **Catch rule**: the parser must not catch `\Throwable`; the value object throws `\InvalidArgumentException`, the parser prevalidates so it does not need to catch.
- **Clinical data skipped on write must be reported**: a value that fails validation is dropped with a note shown in the panel (the existing notes path), never silently.
- **Compliance output (FHIR/C-CDA)**: not touched.
- **Conventional commits / breaking change**: new constructor and method parameters are trailing, optional, on `final` classes, so no `!`. If the engineer makes any parameter required, that is a breaking change and must be reported.
- **ACL/CSRF**: `RequestGuard::denyCheck` path unchanged; criterion 12 keeps the existing guard tests.

## 6. Risks and open questions

Verification limits (stated, not hidden): there is no host PHP. Isolated tests run in a throwaway container from `openemr/openemr:latest` (PHP 8.5; `composer require phpunit/phpunit:^11` into `/tmp/t`; the worktree copied to `/tmp/w`; `vendor` symlinked from `/var/www/localhost/htdocs/openemr/vendor`; a bootstrap that maps `OpenEMR\Modules\OmniSyn\` and `OpenEMR\Tests\` to the copy before `vendor/autoload.php`; example bootstrap at `/tmp/claude-1000/-home-ubuntu-orca-workspaces-omnisyn-openemr-piranha/e6058fb9-dfc1-4e0a-9027-55b15d55fa29/scratchpad/boot.php`). Not verifiable: the panel in a real browser (JS behaviour, disclosure, focus order; criterion 8 covers markup only; Selenium needs the dev stack, which the orchestrator would have to bring up), PHPStan, PHPCS, Rector, the DB-backed suites, and the e-LOG pre step. A JS unit test is possible only if jsdom already exists in `node_modules`; otherwise the JS is checked by lint and review only.

1. **Risk: drug names.** S31 may price differently without `drug_name`/`cancer_type`. If the live run shows a divergence, S31 stays P/G with that reason. Open question for the user: allow a closed drug/cancer-type pick-list (needs a reviewed list), or accept S31 as not reproducible?
2. **Risk: open Code keys.** `referral`, `service`, `scan_type`, `service_type` are open `Code` in the contract but a pick-list here. Values outside the list (for example an ERR-36 "unlisted referral" demo) cannot be entered. Open question: allow a typed Code with the identity guard instead?
3. **Risk: retry-body drift.** None found today (events carry no body); guarded by criterion 6 so a later change cannot add it.
4. **Risk: stale hidden values.** A group hidden by a claim type change is disabled and not posted; a clerk may not notice a value they typed earlier is no longer sent. Mitigation: values are kept in the DOM but not sent; the status area already lists the claim type used. Acceptable? (UI-only, not browser-verified.)
5. **Risk: guard false positives.** The digit-run rule could reject a legitimate reference (for example an accident reference with a long number). Criterion 1 proves the fixture values pass; real-world formats are unknown. Open question: confirm accident/admission reference formats with OmniSyn.
6. **Live run hazards.** The OmniSyn demo API database keeps usage rows (PA, WICA and oracle-replay draws) that make S36, S44 to S46, S48 diverge on a rerun. The user approved clearing them for runs; the orchestrator does that, and a backup file exists in the scratchpad directory named above. Only the orchestrator touches that DB; sub-agents and the runner never touch the deployed containers `omnisyn-openemr-zmoegx-*` or `omnisyn-demo-z49e2n-*` directly except through the API calls the runner already makes. The e-LOG pre step (S22, S26) is not exercised.
7. **Matrix semantics.** ERR-25 is graded BLOCKED in the fixture but the API returns REFERRED; the UNPRICED preset prices now. Both are fixture/API questions, unchanged here; the new run may confirm or clear them. Open question: update the fixture expectation or leave it flagged?
8. **Open items kept as is:** claim_type `SOC` vs `SOC_OUTPATIENT`; the patient-attribute PUT; e-LOG; the guardian signature (ERR-14 fix); a clerk Replay button.
