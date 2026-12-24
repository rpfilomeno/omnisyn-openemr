# OmniSyn field mapping

Source of truth: `docs/omnisyn/openapi.json` v0.1.0. Every key of the claims validate body and the patient PUT body is listed below, once per body that has it. A key marked "sent as omitted" is not set at all (a clerk-entered key is omitted the same way when its entry is empty or invalid): the module never sends `null`, `0`, an empty string or a default for a field it has no source for.

A key that exists in both bodies has one row per body.

Fees are never read for the request. The patient printout reads saved fee-sheet fees, the facility and the patient name from OpenEMR for its own response only (see the README); none of them is part of any body below. The printout writes every amount in one format: a whole amount has no decimals, any other has at least two decimals, digits are never rounded, no thousands separator.

| Key | Body | Source in OpenEMR |
|---|---|---|
| `patient_token` | validate | `PatientTokenFactory`: salted HMAC of site id and pid (or an admin pid-to-token override). The pid itself is never sent. |
| `claim_type` | validate | Optional clerk entry on the OmniSyn panel, sent exactly as entered after enum validation; otherwise omitted. |
| `care_setting` | validate | Optional clerk entry on the OmniSyn panel, sent exactly as entered after enum validation; otherwise omitted. |
| `gross_sgd` | validate | Clerk entry on the OmniSyn panel, sent after range validation; a number is normalised (007.50 is sent as 7.5), and a typed value always wins. When blank, and the claim is not `ONCOLOGY` or scheme `CDL`, the sum of price times units of the posted non-diagnosis lines (integer cents, billed rows count) is sent as the total only, never a line price; a typed value that is rejected sends nothing (no fallback to the sum); all prices empty on counted lines sends `0`; with no such line, an unreadable price, or an overflowing or out-of-range sum, nothing is sent and OmniSyn's HTTP 400 text is shown. |
| `service_date` | validate | Date part (`Y-m-d`) of the encounter row date. Omitted if it is not a valid date. |
| `admission_token` | validate | Optional clerk entry in the "More OmniSyn fields" part of the OmniSyn panel: a reference of upper-case letters and digits in segments joined by single hyphens (at most 64 characters), starting with an agreed prefix and passing the rules (a) to (k) of "Identity guard". Sent as typed, never computed or defaulted; an empty entry or one that fails its rule is omitted (a failed one shows a note). |
| `primary_diagnosis` | validate | The diagnosis code (code only, no description) when the sheet holds exactly one distinct diagnosis code that matches the pattern; otherwise omitted. |
| `facility_id` | validate | `FacilityTokenFactory`: salted HMAC of site id and the encounter facility id (same value as the token `facility` claim). |
| `episode_token` | validate | sent as omitted |
| `tosp_codes` | validate | Fee-sheet lines whose code type is named in the `tosp_code_types` setting, in line order. A line whose code row has the short text `TOSP <band>` (every seeded TOSP procedure code) is sent as that band, because the engine prices bands; any other code, for example a band code itself, is sent unchanged. Omitted if the setting is empty, if a code fails the `Code` pattern (that code is dropped with a note), or if there are more than 20 (never truncated, a note is shown). |
| `scheme` | validate | Optional clerk entry in the "More OmniSyn fields" part of the OmniSyn panel: one of `CDMP`, `CDL`. Sent as typed, never computed or defaulted; an empty entry or one that fails its rule is omitted (a failed one shows a note). |
| `cdmp_chronicity` | validate | Optional clerk entry in the "More OmniSyn fields" part of the OmniSyn panel: one of `SINGLE`, `COMPLEX`. Sent as typed, never computed or defaulted; an empty entry or one that fails its rule is omitted (a failed one shows a note). |
| `diagnosis_on_chronic_list` | validate | sent as omitted |
| `at_enrolled_clinic` | validate | Optional clerk entry in the "More OmniSyn fields" part of the OmniSyn panel: yes/no choice (`true` or `false`). Sent as typed, never computed or defaulted; an empty entry or one that fails its rule is omitted (a failed one shows a note). |
| `line_items` | validate | Optional clerk rows (oncology only) on the OmniSyn panel: each row has a `type` (`CDL_DRUG`, `NON_CDL_DRUG`, `SERVICE`), an `amount` (0 to 100000000) and optionally a `code` and `drug_code` (reference rule, see "Identity guard"). At most 50 rows. A row that fails its rule is omitted with a note. The module never copies fee-sheet amounts or sums rows; with no rows the key is omitted. |
| `cancer_type` | validate | sent as omitted |
| `active_primaries` | validate | sent as omitted |
| `active_primaries` | PUT | sent as omitted |
| `maf_applied_sgd` | validate | sent as omitted |
| `cdl_drawn_month` | validate | sent as omitted |
| `cancer_services_drawn_year` | validate | sent as omitted |
| `service_class` | validate | Optional clerk entry in the "More OmniSyn fields" part of the OmniSyn panel: one of `SURGICAL`, `SPECIALIST`. Sent as typed, never computed or defaulted; an empty entry or one that fails its rule is omitted (a failed one shows a note). |
| `other_payer_paid_sgd` | validate | Optional clerk entry in the "More OmniSyn fields" part of the OmniSyn panel: an amount from 0 to 100000000, same rule as the gross amount. Sent as typed after normalising the number (007.50 is sent as 7.5), never computed or defaulted; an empty entry or one that fails its rule is omitted (a failed one shows a note). |
| `accident_flag` | validate | Optional clerk entry in the "More OmniSyn fields" part of the OmniSyn panel: one of `NO`, `WORKPLACE`, `NON_WORKPLACE`. Sent as typed, never computed or defaulted; an empty entry or one that fails its rule is omitted (a failed one shows a note). |
| `accident_ref` | validate | Optional clerk entry in the "More OmniSyn fields" part of the OmniSyn panel: a reference of upper-case letters and digits in segments joined by single hyphens (at most 64 characters), starting with an agreed prefix and passing the rules (a) to (k) of "Identity guard". Sent as typed, never computed or defaulted; an empty entry or one that fails its rule is omitted (a failed one shows a note). |
| `accident_date` | validate | sent as omitted |
| `accident_status` | validate | Optional clerk entry in the "More OmniSyn fields" part of the OmniSyn panel: one of `UNCONFIRMED`, `CONFIRMED`, `DISPUTED`, `DISMISSED`. Sent as typed, never computed or defaulted; an empty entry or one that fails its rule is omitted (a failed one shows a note). |
| `accident_confirmed` | validate | sent as omitted |
| `condition_type` | validate | sent as omitted |
| `first_visit_date` | validate | sent as omitted |
| `days_since_accident` | validate | Optional clerk entry in the "More OmniSyn fields" part of the OmniSyn panel: a number from 0 to 36500. Sent as typed after normalising the number (007.50 is sent as 7.5), never computed or defaulted; an empty entry or one that fails its rule is omitted (a failed one shows a note). |
| `mc_days` | validate | Optional clerk entry in the "More OmniSyn fields" part of the OmniSyn panel: a whole number from 0 to 366. Sent as typed after normalising the number (007.50 is sent as 7.5), never computed or defaulted; an empty entry or one that fails its rule is omitted (a failed one shows a note). |
| `light_duty_days` | validate | Optional clerk entry in the "More OmniSyn fields" part of the OmniSyn panel: a whole number from 0 to 366. Sent as typed after normalising the number (007.50 is sent as 7.5), never computed or defaulted; an empty entry or one that fails its rule is omitted (a failed one shows a note). |
| `mom_ireport_ref` | validate | sent as omitted |
| `employer_log_ref` | validate | sent as omitted |
| `named_doctor` | validate | Optional clerk entry in the "More OmniSyn fields" part of the OmniSyn panel: yes/no choice (`true` or `false`). Sent as typed, never computed or defaulted; an empty entry or one that fails its rule is omitted (a failed one shows a note). |
| `valid_referral` | validate | sent as omitted |
| `referral` | validate | Optional clerk entry in the "More OmniSyn fields" part of the OmniSyn panel: one value of a closed pick-list (the contract referral sources plus `PRIVATE_GP_NON_CHAS`). Sent as typed, never computed or defaulted; an empty entry or one that fails its rule is omitted (a failed one shows a note). |
| `screening` | validate | Optional clerk entry in the "More OmniSyn fields" part of the OmniSyn panel: yes/no choice (`true` or `false`). Sent as typed, never computed or defaulted; an empty entry or one that fails its rule is omitted (a failed one shows a note). |
| `symptom_code` | validate | sent as omitted |
| `procedure_intent` | validate | sent as omitted |
| `exclusion` | validate | Optional clerk entry in the "More OmniSyn fields" part of the OmniSyn panel: yes/no choice (`true` or `false`). Sent as typed, never computed or defaulted; an empty entry or one that fails its rule is omitted (a failed one shows a note). |
| `exclusion_active` | validate | sent as omitted |
| `exclusion_active` | PUT | sent as omitted |
| `mcaf_signed` | validate | sent as omitted |
| `approved_log_sgd` | validate | Optional clerk entry in the "More OmniSyn fields" part of the OmniSyn panel: an amount from 0 to 100000000, same rule as the gross amount. Sent as typed after normalising the number (007.50 is sent as 7.5), never computed or defaulted; an empty entry or one that fails its rule is omitted (a failed one shows a note). |
| `payer_order` | validate | sent as omitted |
| `use_public_scheme` | validate | sent as omitted |
| `scan_type` | validate | Optional clerk entry in the "More OmniSyn fields" part of the OmniSyn panel: one value of a closed pick-list (`PLAIN_XRAY`, `MRI`, `CT`). Sent as typed, never computed or defaulted; an empty entry or one that fails its rule is omitted (a failed one shows a note). |
| `service` | validate | Optional clerk entry in the "More OmniSyn fields" part of the OmniSyn panel: one value of a closed pick-list (`SCAN`, `CONSULT`). Sent as typed, never computed or defaulted; an empty entry or one that fails its rule is omitted (a failed one shows a note). |
| `service_type` | validate | Optional clerk entry in the "More OmniSyn fields" part of the OmniSyn panel: one value of a closed pick-list of service types the engine recognises. Sent as typed, never computed or defaulted; an empty entry or one that fails its rule is omitted (a failed one shows a note). |
| `benefit_type` | validate | sent as omitted |
| `panel_specialist` | validate | Optional clerk entry in the "More OmniSyn fields" part of the OmniSyn panel: yes/no choice (`true` or `false`). Sent as typed, never computed or defaulted; an empty entry or one that fails its rule is omitted (a failed one shows a note). |
| `panel_provider` | validate | sent as omitted |
| `pa_policy_id` | validate | sent as omitted |
| `pa_policy_id` | PUT | sent as omitted |
| `secondary_pa_policy_id` | validate | sent as omitted |
| `claim_as_chronic` | validate | sent as omitted |
| `encounter_ref` | validate | `EncounterRefFactory`: salted HMAC of site id, pid and the encounter number. |
| `age` | PUT | Whole years from the patient date of birth at check time. The date of birth is never sent or stored by the module. The core helper returns month strings for infants, so a small calculator is used. |
| `residency` | PUT | The patient field chosen on the settings page, mapped through the admin value map to SC, PR, EP or MDW. No field or no mapping means no call is made. |
| `gen_tier` | PUT | sent as omitted |
| `pchi_band` | PUT | sent as omitted |
| `chas_tier` | PUT | sent as omitted |
| `hsg_enrolled` | PUT | sent as omitted |
| `medisave_active` | PUT | sent as omitted |
| `medisave_balance` | PUT | sent as omitted |
| `cdmp_used_ytd` | PUT | sent as omitted |
| `scan_used_ytd` | PUT | sent as omitted |
| `flexi_used_ytd` | PUT | sent as omitted |
| `chas_used_ytd` | PUT | sent as omitted |
| `guardian_msv` | PUT | sent as omitted |
| `employer_plan` | PUT | sent as omitted |
| `corp_blocked` | PUT | sent as omitted |
| `personal_policy` | PUT | sent as omitted |
| `policy_start` | PUT | sent as omitted |
| `pa_policy_secondary_id` | PUT | sent as omitted |
| `last_same_procedure_date` | PUT | sent as omitted |
| `msv_month_used` | PUT | sent as omitted |
| `msv_month_start` | PUT | sent as omitted |

## Billed lines

The fee sheet posts an already billed line (`bill[n][billed]` set) as hidden `code_type`, `code` and `mod` plus display text, with no units and no justification. A line with no units would be sent with a made-up default, so billed lines are not read: a partly billed sheet is checked on its unbilled lines only. This is a documented limit, not a claim that billed lines are outside the encounter.

## Line item keys

A line item entry may carry only `type`, `amount`, `code` and `drug_code`. The free text keys of the contract (drug name, cancer type and indication) are never sent: the guard (`BodyAllowList::SENDABLE_LINE_ITEM`) refuses a body that has them, while `BodyAllowList::LINE_ITEM` stays the full contract copy.

## Identity guard

Two layers apply.

Layer 1, an agreed prefix allow-list, for the accident reference and the admission reference only: the value (case-sensitive) must start with `PA-ACC-`, `WICA-` or `OMN-EP-ADM-` and have at least one more character after the prefix. The list is fixed in code (`ClerkFieldCatalog::REFERENCE_PREFIXES`).

Layer 2, nine structural rules, lettered (a) to (k) with (e) and (f) left out (the letters of the others are kept), for those two references and also for line item code and drug code:

- (a) No NRIC or FIN shape (S, T, F, G or M, seven digits, a letter, in any case) anywhere in the value.
- (b) Not made only of digit segments totalling 7 or more digits.
- (c) Upper-case letters and digits in segments of 1 to 16 characters joined by single hyphens, 64 characters at most. Mixed-case, dot, colon, underscore and space values are refused.
- (d) No run of 7 or more consecutive digits.
- (g) At least one digit, so a bare name is refused.
- (h) A letters-only segment has at most 8 letters.
- (i) At most 7 digits in all.
- (j) A value with exactly 7 digits that ends in a letter (once everything that is not a letter or digit is removed) is refused.
- (k) A value with 7 or more digits whose longest run of consecutive digits is 2 or less is refused.

The surviving rules are (a), (b), (c), (d), (g), (h), (i), (j) and (k); (e) and (f) were removed and their letters are intentionally not reused.

Why there is no rule (e) or (f): each is subsumed by a rule that is kept. The token pattern (the shape that rule (c) states) allows only hyphen separators, so once the hyphens are stripped an NRIC shape has exactly 7 digits ending in a letter, which (j) refuses; with 8 or more digits, (i) refuses it, so (e) could never change an answer. Rule (f) would refuse adjacent digit-only segments that total 8 or more digits, and that already means 8 or more digits in all, which (i) refuses.

What rules (i) to (k) actually stop: values with 8 or more digits in all, values with exactly 7 digits ending in a letter, and 7 or more digits split into runs of at most 2. They do not stop every NRIC or phone number with letters inserted. For example a value with 6 digits and letters between them passes these rules.

Seven-digit values also still pass for the prefixed references: for example PA-ACC-123-4567 and PA-ACC-8123-A-456 are accepted, because the prefix list is not a check on the digits. Line item code and drug code have no agreed prefix, so for them the guard is structural best effort only. These still pass there: any value with 7 or fewer digits that is not ruled out above, including a run of 3 or more digits (for example AB-123-4567 has 7 digits in runs of 3 and 4, and passes).

Residual risk for the references: a person's name placed after an allowed prefix with at least one digit (for example PA-ACC-TAN-AH-KOW-1) still passes structurally, because the module cannot tell a name from a reference. The prefixes are fixed in code, so a site that needs another prefix cannot use it until the code changes. Follow-up proposed: make the prefix list a module setting.

Live finding, 2026-12-14, against the OmniSyn demo API with synthetic values only: the server did not refuse name-like references. It answered HTTP 200 CLEARED for accident reference PA-ACC-TAN-AH-KOW-1, PA-ACC-123-4567 and WICA-AH-KOW-2, and for admission reference OMN-EP-ADM-TAN-1; it answered HTTP 200 ADVISORY ERR-23 for oncology line drug code JOHN-DOE-1 and AB-123-4567. So in these 7 probes on 2026-12-14 the server did not refuse the name-like values, and its PHI scan is not relied on: this guard is the only one, and closing the gap needs an agreed vocabulary with OmniSyn. The probe list, what the demo database stored and its cleanup are in the Live evidence section of [CLERK_PARITY.md](CLERK_PARITY.md); it is 7 probes, not an exhaustive test of the server scan.

False-rejection cost: any accident or admission reference that does not start with an allowed prefix is refused, as is any reference (or line item code) with 8 or more digits in total (for example WICA-2024-0099 or OMN-EP-ADM-2026-0001), and any letters-only segment longer than 8 letters. The clerk then sees the dropped-value note and the field is not sent. The references in the demo fixtures all pass.

## Event body

The events body has exactly four keys: a constant kind, the encounter reference, a skip reason enum value and the time of the skip.

## Derived identifiers

All three tokens use HMAC SHA-256 keyed by an install-generated salt kept encrypted at rest. Prefixes are `OEMR-`, `ENC-` and `FAC-`.
