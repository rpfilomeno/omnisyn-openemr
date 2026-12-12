# OmniSyn field mapping

Source of truth: `docs/omnisyn/openapi.json` v0.1.0. Every key of the claims validate body and the patient PUT body is listed below, once per body that has it. A key marked "sent as omitted" is not set at all: the module never sends `null`, `0`, an empty string or a default for a field it has no source for.

A key that exists in both bodies has one row per body.

| Key | Body | Source in OpenEMR |
|---|---|---|
| `patient_token` | validate | `PatientTokenFactory`: salted HMAC of site id and pid (or an admin pid-to-token override). The pid itself is never sent. |
| `claim_type` | validate | Optional clerk entry on the OmniSyn panel, sent exactly as entered after enum validation; otherwise omitted. |
| `care_setting` | validate | Optional clerk entry on the OmniSyn panel, sent exactly as entered after enum validation; otherwise omitted. |
| `gross_sgd` | validate | Optional clerk entry on the OmniSyn panel, sent exactly as entered after range validation. The module never sums fee lines. |
| `service_date` | validate | Date part (`Y-m-d`) of the encounter row date. Omitted if it is not a valid date. |
| `admission_token` | validate | sent as omitted |
| `primary_diagnosis` | validate | The diagnosis code (code only, no description) when the sheet holds exactly one distinct diagnosis code that matches the pattern; otherwise omitted. |
| `facility_id` | validate | `FacilityTokenFactory`: salted HMAC of site id and the encounter facility id (same value as the token `facility` claim). |
| `episode_token` | validate | sent as omitted |
| `tosp_codes` | validate | Fee-sheet lines whose code type is named in the `tosp_code_types` setting, in line order. Omitted if the setting is empty, if a code fails the `Code` pattern (that code is dropped with a note), or if there are more than 20 (never truncated, a note is shown). |
| `scheme` | validate | sent as omitted |
| `cdmp_chronicity` | validate | sent as omitted |
| `diagnosis_on_chronic_list` | validate | sent as omitted |
| `at_enrolled_clinic` | validate | sent as omitted |
| `line_items` | validate | sent as omitted. A per-line type (drug or service) has no OpenEMR source and the module does not copy amounts. |
| `cancer_type` | validate | sent as omitted |
| `active_primaries` | validate | sent as omitted |
| `active_primaries` | PUT | sent as omitted |
| `maf_applied_sgd` | validate | sent as omitted |
| `cdl_drawn_month` | validate | sent as omitted |
| `cancer_services_drawn_year` | validate | sent as omitted |
| `service_class` | validate | sent as omitted |
| `other_payer_paid_sgd` | validate | sent as omitted |
| `accident_flag` | validate | sent as omitted |
| `accident_ref` | validate | sent as omitted |
| `accident_date` | validate | sent as omitted |
| `accident_status` | validate | sent as omitted |
| `accident_confirmed` | validate | sent as omitted |
| `condition_type` | validate | sent as omitted |
| `first_visit_date` | validate | sent as omitted |
| `days_since_accident` | validate | sent as omitted |
| `mc_days` | validate | sent as omitted |
| `light_duty_days` | validate | sent as omitted |
| `mom_ireport_ref` | validate | sent as omitted |
| `employer_log_ref` | validate | sent as omitted |
| `named_doctor` | validate | sent as omitted |
| `valid_referral` | validate | sent as omitted |
| `referral` | validate | sent as omitted |
| `screening` | validate | sent as omitted |
| `symptom_code` | validate | sent as omitted |
| `procedure_intent` | validate | sent as omitted |
| `exclusion` | validate | sent as omitted |
| `exclusion_active` | validate | sent as omitted |
| `exclusion_active` | PUT | sent as omitted |
| `mcaf_signed` | validate | sent as omitted |
| `approved_log_sgd` | validate | sent as omitted |
| `payer_order` | validate | sent as omitted |
| `use_public_scheme` | validate | sent as omitted |
| `scan_type` | validate | sent as omitted |
| `service` | validate | sent as omitted |
| `service_type` | validate | sent as omitted |
| `benefit_type` | validate | sent as omitted |
| `panel_specialist` | validate | sent as omitted |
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

The line items array is sent as omitted, so none of its entries is ever emitted. The guard still enforces a closed key list for entries, copied from the contract.

## Event body

The events body has exactly four keys: a constant kind, the encounter reference, a skip reason enum value and the time of the skip.

## Derived identifiers

All three tokens use HMAC SHA-256 keyed by an install-generated salt kept encrypted at rest. Prefixes are `OEMR-`, `ENC-` and `FAC-`.
