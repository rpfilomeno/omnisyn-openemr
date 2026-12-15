# Plan: omnisyn-seed-code-lists

Branch `feat/omnisyn-seed-code-lists`. PR title `feat(omnisyn): seed the MOH TOSP, OmniSyn service and diagnosis code lists`. Not breaking (no public signature changes; new constructor parameters are optional and trailing, on module-internal classes).

Source data: `OmniSyn_OpenEMR_Codes.sql` (external attachment, 2,347 lines). Facts below marked "dump" are counted from that file, never typed from memory.

## 1. Goal and non-goals

**Goal.** With a new opt-in flag, provisioning adds the OmniSyn code lists to an OpenEMR site so the fee sheet shows real descriptions: the MOH TOSP 2026 procedures and the five OmniSyn demo procedure codes (type CPT4), the 23 `OS-*` outpatient service codes (type HCPCS), the 50 ICD10 diagnoses (`icd10_dx_order_code`), standard-level prices for codes that carry a fee, and the two `superbill` categories `omn_tosp` and `omn_svc`. It is idempotent and never changes or deletes a row that already exists. In addition, a fee-sheet line whose code is a catalogue procedure is sent to OmniSyn as its TOSP band, because the OmniSyn engine only knows bands (see 2.5); without that the seeded codes would be pickable but unpriced.

**Non-goals.** No walkthrough work (hand-off in section 3 only). No change to the band codes `1B..MSP` or their placeholder text; Reset demo does not touch codes. No CQM value sets (`valueset`, `valueset_oid`). No schema change, no `sql/` change, no `version.php` bump. No runtime execution of a `.sql` file. No full ICD-10-CM / CPT load. No change to OmniSyn (the other repo).

## 2. Design

### 2.1 Decisions on the dump's parts

| Part | Decision | Why |
|---|---|---|
| 2,115 TOSP + 5 `OSD-*` codes (CPT4) | Seed, insert-if-missing by (code, code_type) | The purpose of the task. CPT4 is the default `tosp_code_types`, so no setting change. |
| 23 `OS-*` codes (HCPCS) | Seed | The scenarios without `tosp_codes` need fee-sheet lines. HCPCS is not in `tosp_code_types`, so these lines are never sent as `tosp_codes` (correct: the dump notes say "no tosp_codes on payload"). |
| 50 ICD10 rows | Seed into `icd10_dx_order_code`, insert-if-absent keyed on `formatted_dx_code` with `active = 1`, as the dump does | Fixes the S33 "no ICD10 rows" gap. If the table is absent, skip and report. |
| Prices | `prices` row (`pr_id` = `codes.id`, `pr_selector` '', `pr_level` 'standard') only for a code this run inserted and whose fee is not null | The fee sheet reads `prices`. Never for a pre-existing code. Values are synthetic demo fees, not MOH caps; docs must say so. |
| `superbill` list_options `omn_tosp`, `omn_svc` | Insert-if-absent (titles and seq as in the dump) | Pick-list grouping. |
| `code_types.ct_active` | Set to 1 only for CPT4, HCPCS, ICD10, and only when currently 0; each change reported by name | Codes of an inactive type are invisible in the fee sheet. This is the one write to an existing row and is needed for the feature; it is reported, never silent. VALUESET and OID are dropped (no value sets seeded). |
| `valueset` (66) and `valueset_oid` (24) | **Drop** | The module does not read them. They are CQM tables used by quality-measure reporting; seeding rows there is unrelated to this module and carries compliance risk. |
| Dump's "delete own rows first" | **Drop** | Conflicts with "existing values are never overwritten": an admin's edit to a code or price would be destroyed on every run. |
| Band codes `1B..MSP` | Keep as is | Existing docs, tests and Reset demo (`DemoPatients::CODES`, `DemoResetService::missingCodes`) depend on them. They do not collide with TOSP codes (different strings). |

### 2.2 Flag

New env var `OMNISYN_SEED_CODES`, exact value `1` (trimmed, same rule as `OMNISYN_SEED_DEMO` in provisioning), declared in `EnvVar` only. It is separate from `OMNISYN_SEED_DEMO`: (a) about 2,200 rows should not appear implicitly on every demo stack; (b) the existing DB tests for the demo seed count rows and expect "a refused demo seed writes nothing"; an implied catalogue would break them; (c) the TOSP list is useful without demo users or patients. It runs as its own provisioning step after settings and layout, before the demo step. It does not depend on the residency field. The compose files pass the variable by bare name like the others. The walkthrough stack sets both flags.

### 2.3 Reset demo

Unchanged. Codes are not patient data; Reset never deletes or re-seeds the catalogue. `DemoSeeder` is not modified, so Reset's seeding (which runs inside a transaction) does not gain 2,200 rows of work.

### 2.4 Implementation (all under `interface/modules/custom_modules/oe-module-omnisyn/`)

New:
- `data/catalogue/tosp.json`, `services.json`, `icd10.json`, `manifest.json`. Rows carry exactly what the seeder writes (code, text, short text, fee or null, superbill; ICD rows carry dx_code, formatted code, short and long text). `manifest.json` records the dump's file name, its sha256, and the per-file row counts. The dump itself is **not** committed (361 KB of executable SQL, external provenance); the manifest is the audit trail.
- `scripts/build_catalogue.php`: one-off converter, `php scripts/build_catalogue.php <dump path> <out dir>`, reads the dump's `INSERT ... VALUES` tuples and `SELECT ... FROM DUAL` ICD rows and writes the JSON deterministically (sorted by code, stable key order). Rerunning on the same dump gives byte-identical files. It is a dev tool, not loaded at runtime. It is kept so the data is reproducible.
- `src/Provision/Catalogue/CatalogueDataset.php` (+ small readonly DTOs `CatalogueCode`, `CatalogueDiagnosis`): loads and parses the JSON with `JSON_THROW_ON_ERROR` into typed objects (parse, do not validate downstream); the data directory path is injected.
- `src/Provision/Catalogue/CatalogueStore.php` (interface) and `QueryUtilsCatalogueStore.php`: `existingCodes(int $typeId): array<string, true>` (one `SELECT code FROM codes WHERE code_type = ?` per type, not 2,120 existence queries), `insertCode(...)` returning the new id, `insertPrice(...)`, `hasTable('icd10_dx_order_code')`, `diagnosisExists(string $formatted)`, `insertDiagnosis(...)`, `superbillExists/insertSuperbill`, `activateCodeType(string $key): bool`. QueryUtils only, SQL in `<<<'SQL'` nowdocs.
- `src/Provision/Catalogue/CatalogueSeeder.php`: injected `CatalogueStore`, `CatalogueDataset`, `CodeStore` (for `typeId`), `ResetTransaction` (to run the writes in one transaction, so a failure leaves no partial list; reuse the existing `QueryUtilsResetTransaction`). Returns a `ProvisionReport` under `Step::Demo` with names `catalogue.<part>` and outcomes Applied, AlreadyPresent or Skipped (a missing code type or ICD table is Skipped, not a failure). Counts go into the single provisioning log record as names only, no values.
- `src/Mapping/TospBandResolver.php` (interface) and `QueryUtilsTospBandResolver.php`: see 2.5.

Modified:
- `src/Provision/EnvVar.php` (case `SEED_CODES`), `src/Provision/Provisioner.php` (new optional trailing `?CatalogueSeeder $catalogue = null`, same pattern as `$access`; step runs only when set and flag is `1`), `src/ServiceFactory.php` (wiring for provisioner and the mapper), `bin/provision.php` only if it enumerates steps, `src/Mapping/FeeSheetMapper.php` and its construction, `README.md`, `docs/MAPPING.md`, `docs/CLERK_PARITY.md`, docker compose files (pass `OMNISYN_SEED_CODES`).
- No new `Step` enum case (tests may enumerate it); use `Step::Demo` names.

Performance: one existing-codes read per type, then inserts inside one transaction. Expected about 2,200 inserts; if a single transaction proves slow, batch multi-row `INSERT ... VALUES (...),(...)` in chunks (chunk size a named constant). The criterion below caps the run time.

### 2.5 TOSP band translation (the part with a real risk)

Finding: the OmniSyn engine looks tosp codes up by band in `ref.tosp_cap` (`code = ANY(codes)`; keys are `1A..7C` and `MSP`) and records a cap gap for anything else. `ref.tosp_procedure` (real code to band) exists but is not used by the check path. `FeeSheetMapper` today sends the fee-sheet code verbatim. So a picked `SA701B` or `OSD-2B-POLYP` would reach the engine as an unknown code. The dump stores the band in `code_text_short` (`TOSP 3A`), evidently for this purpose.

Design: for a line whose code type is in `tosp_code_types`, the mapper sends the band when the line's `codes` row has `code_text_short` exactly matching `TOSP (1A|1B|1C|2A|2B|2C|3A|3B|3C|4A|4B|4C|5A|5B|5C|6A|6B|6C|7A|7B|7C|MSP)` (the allowed set is derived from the bands present in the dataset, not typed twice: a test compares). Otherwise the code is sent unchanged, so band codes (`1B`, text without `TOSP`) and sites with their own codes behave exactly as before. Resolution is one batched read per check, through the injected resolver; no resolver (null) means today's behaviour. Order, duplicates, the 20-code limit and the code-pattern drop are unchanged. MAPPING.md row for `tosp_codes` is updated accordingly.

Rejected alternatives: send real codes and ask OmniSyn to resolve them (other repo, out of scope, and not what the engine does today); rewrite the fee-sheet code in the `billing` table (alters the clinical record); seed only band codes with better descriptions (does not deliver the real TOSP list the user asked for).

**If the user prefers not to touch the mapper**, drop 2.5 and criteria 14 to 17: the codes then seed and browse fine but a real TOSP line is unpriced by the check, and the walkthrough must keep using band codes for priced scenarios. See open question 1.

### 2.6 Provenance and licence (README and a `data/catalogue/README.md`)

State: the TOSP list is the public MOH TOSP 2026 schedule (updated 1 Jun 2026) of procedure codes and their rankings (as in the OmniSyn repo's `tosp_procedures.csv`); the five `OSD-*` and 23 `OS-*` codes and all fees are invented for the demo; ICD-10 descriptions are the standard short and long titles; the data is synthetic demo data only, fees are not official MOH or insurer figures; the module redistributes no CPT descriptors (the type slot is only named CPT4). Whether redistributing the MOH list inside a GPL repo is acceptable is open question 2.

## 3. Hand-off for the later walkthrough plan (not planned here)

After this lands the whole walkthrough (`docs/omnisyn/walkthrough`, PR #12 on `rpfilomeno/docs-omnisyn-test-walkthrough`, plus the unfinished class P) must be redone: old screenshots show `OmniSyn demo code 1B` text. Changes that plan must pick up:
- Stack: needs `OMNISYN_SEED_CODES=1` alongside `OMNISYN_SEED_DEMO=1`, on a fresh volume (the current walkthrough stack has the dump loaded by hand: its rows are what the seeder will find "present" and skip; reset the volume so the shipped path is what gets screenshotted).
- Scenarios with `tosp_codes` in the OmniSyn fixtures (S01-S08, S18, S21-S23, S25-S30, S42; bands from `scenarios_43.json`): use a catalogue code of that band (any code whose `code_text_short` is `TOSP <band>`; the `OSD-*` demo codes exist for 1C, 2B, 3B, MSP) instead of the band code. Valid only if 2.5 ships; otherwise keep band codes.
- Scenarios whose payload has no `tosp_codes` (S09-S17, S19, S20, S24, S31-S33, S44-S48 per the fixtures): use the `OS-*` HCPCS lines the dump's `code_text_short` names (e.g. `OS-WI-CONS`, `OS-ACC-PROC`, `OS-ONC-PEMB`, `OS-CDMP-CX`), not CPT4 lines. They are not sent as `tosp_codes`; fees only help the sheet total; claim type and other fields still come from the OmniSyn panel.
- S33 can now carry a diagnosis. The dump has `K80.20`, the fixture says `K80.2`; the module sends the code only and the engine compares exact strings, so S33 may still answer ADVISORY ERR-21. Re-record, do not assume it clears. CLERK_PARITY.md S33 row must be re-examined.
- Scenarios with exactly one ICD line send `primary_diagnosis` only when it matches the module's pattern; `W19.XXXA`-style codes and multiple ICD lines send none.
- Screenshots of fee-sheet code search and pick lists must be retaken; `superbill` categories `OmniSyn - surgical (TOSP) scenario codes` and `OmniSyn - outpatient service codes` are new.

## 4. Acceptance criteria

All DB criteria run against a fresh database after `bin/provision.php --site=default` with `OMNISYN_SEED_CODES=1`, unless stated. `<dump>` is the attachment path; expected counts are recomputed from it by the tester, not trusted from this plan.

1. Without the flag (unset, `0`, `1 ` untrimmed is accepted like SEED_DEMO, `true`), provisioning writes no row to `codes`, `prices`, `icd10_dx_order_code` or `list_options` and the report has no `catalogue.*` entry. With `OMNISYN_SEED_DEMO=1` alone the result is identical to before this change (existing tests stay green unmodified).
2. With the flag: `SELECT COUNT(*) FROM codes c JOIN code_types t ON t.ct_id=c.code_type WHERE t.ct_key='CPT4' AND c.code NOT IN ('1B','1C','2B','2C','3A','3B','4A','5A','5B','7C','MSP')` equals the number of CPT4 tuples in `<dump>` (2,120 as the orchestrator counted). Same for HCPCS (23 `OS-*`) and, on an install with no pre-existing diagnoses, `icd10_dx_order_code` rows added equals the 50 ICD tuples.
3. Row spot checks equal the dump byte for byte (code, `code_text`, `code_text_short`, `fee`, `superbill`, `active=1`): `SA701B` (text begins `[3A] BREAST, DUCTAL LESIONS`, short `TOSP 3A`, fee NULL), `OSD-2B-POLYP`, `OS-ONC-PEMB`, `OS-WI-PROC`; and a sample of at least 20 rows chosen by the tester spread across the file. ICD: `K80.20` has `formatted_dx_code` `K80.20`, `short_desc` and `long_desc` as in the dump.
4. `prices` has exactly one row `(pr_selector='', pr_level='standard')` per newly inserted code with a non-null fee and none for codes without fee; the count equals the number of such tuples in `<dump>` (the orchestrator counted 41 prices in total in the dump run); `pr_price` equals `fee`.
5. `list_options` has `superbill` rows `omn_tosp` and `omn_svc` with the dump's titles; the `fee`-bearing codes carry the matching `superbill` value.
6. `code_types.ct_active` is 1 for CPT4, HCPCS and ICD10 afterwards and no other `code_types` row changed. If a type was already 1 the report says present; a type changed from 0 appears in the report by key.
7. Idempotent: running provisioning a second time leaves the row counts of `codes`, `prices`, `icd10_dx_order_code`, `list_options` identical and the report marks every `catalogue.*` item AlreadyPresent.
8. Never overwrite or delete: before the run insert a CPT4 code `SA701B` with text `Admin text` and fee 1.23 (and its price row), an HCPCS code `OS-WI-CONS` with a different text, an ICD row `K80.20` (active) with a different `short_desc`, and a `superbill` option `omn_tosp` with title `Mine`. After the run those rows are unchanged, no second `prices` row exists for `SA701B`, and all other catalogue rows are present. Rows not in the catalogue (for example a site's own `99213` CPT4 code) are unchanged and the total number of rows outside the catalogue is unchanged.
9. A site without a CPT4 type, or without the ICD table, gets the other parts, no exception, and a Skipped report entry naming the part. A failure in the middle (injected store exception) leaves the `codes`, `prices` counts unchanged (one transaction) and is reported as failed by class name only; the other provisioning steps still run.
10. Reset demo (`DemoResetService`) leaves the catalogue rows untouched: counts of the four tables identical before and after a reset, and its result figures (including `codesMissing`) are unchanged.
11. The provisioning run with the flag on a fresh stack finishes the catalogue step in under 60 seconds on the compose stack (measured by the orchestrator; if it fails, batching per 2.4 is required, not a higher limit).
12. Reproducibility: `php scripts/build_catalogue.php <dump> <tmp dir>` twice yields byte-identical files, and they are byte-identical to the committed `data/catalogue/*.json`; `manifest.json` holds the dump's sha256 (`sha256sum <dump>`), and its row counts equal the counts of the three data files.
13. No `valueset` or `valueset_oid` row is added by any run (counts equal before and after), and `ct_active` of VALUESET and OID is unchanged.
14. (If 2.5 ships.) A fee-sheet check whose lines are CPT4 `SA701B` and CPT4 `OSD-2B-POLYP` sends `tosp_codes` `["3A","2B"]` (order kept); a line `1B` (a band code) is sent as `1B`; a CPT4 line `99213` (no `TOSP` short text) is sent as `99213`; an HCPCS `OS-WI-CONS` line is not in `tosp_codes`.
15. (If 2.5 ships.) The check sends nothing but the bands for catalogue lines: the request body still passes the module's allow-list and the existing mapping tests give identical output for inputs without catalogue codes.
16. (If 2.5 ships.) With no resolver rows (empty `codes` for the type) the mapper output equals today's output for every input in the existing mapper tests.
17. (If 2.5 ships.) The set of bands the resolver accepts equals the set of `TOSP <band>` values found in `data/catalogue/tosp.json` plus nothing else.
18. Docs: README lists `OMNISYN_SEED_CODES` in the variable table and the provisioning steps with the provenance and "synthetic demo data only" statement; MAPPING.md `tosp_codes` row describes the band translation (if shipped); CLERK_PARITY.md S33 note mentions ICD rows are now seeded. Compose files pass `OMNISYN_SEED_CODES` by bare name (the existing static compose test must still pass).
19. Quality gates pass (section 6): phpstan with no new baseline entries, phpcs, rector (no change), `php -l`, codespell, isolated and DB suites for the module green.

## 5. File ownership

Engineer may edit (all under `interface/modules/custom_modules/oe-module-omnisyn/` unless noted): `src/**`, `data/**` (new), `scripts/**`, `docs/**` (not `docs/evidence`), `README.md`, `docker/**`, `bin/provision.php`; plus its own new unit tests for new classes as new files only. Must not read `acceptance/` or tester fixtures. Must not edit existing tests, fixtures, `phpstan*`, `.phpstan/**`, `phpunit*.xml`, `rector*.php`, `CLAUDE.md`, `AGENTS.md`, `.claude/**`, `.github/**`, `sql/**`, `version.php` of core, `sites/**`, `public/assets/**`.

Tester may edit only: `tests/**` (isolated tests under `tests/Tests/Isolated/Modules/OmniSyn/`, DB tests under `tests/Tests/Services/Modules/OmniSyn/`, fixtures under `tests/**/fixtures/`, held-out tests under `acceptance/`). The tester reads `<dump>` to build its own expected-value fixture (counts, sample rows) and writes no product file. If an existing test breaks because of an intended change (for example a doc-row text test for MAPPING.md, or an enumeration of `EnvVar` cases), the engineer reports it and the tester updates it; the engineer never does.

Planner wrote only `docs/work/omnisyn-seed-code-lists/plan.md`. `npm run check:lane -- --role <role> --base <sha>` governs each round. JSON data files under `data/` are product paths (they are not matched by the test-path globs).

## 6. Gates (orchestrator only; I have not run any of this)

Docker needs `sudo -n`; `openemr-cmd` is not installed, so use compose directly.
- Isolated: preferred `sudo -n docker compose -f docker/development-easy/docker-compose.yml up --detach --wait` then `sudo -n docker compose -f docker/development-easy/docker-compose.yml exec openemr /root/devtools <cmd>` for `phpunit-isolated`, `psr12-report`, `phpstan`, `rector-dry-run`, `php-parserror`, `codespell`, `unit-test`, `services-test`, `api-test` (the commands behind the `openemr-cmd` aliases in AGENTS.md). Fallback if the stack does not start: `sudo -n docker run --rm -v "$PWD":/app -w /app <a php 8.4 cli image with composer and vendor present> composer phpunit-isolated` (and `composer phpstan`, `composer phpcs`, `composer rector-check`, `composer php-syntax-check`), stating which gates could not be run. PHPStan must run on the full tree.
- DB-backed module tests: run the module's `ProvisionDbTestCase`-based tests in that stack (`vendor/bin/phpunit --filter OmniSyn` in the container). Criterion 11 and an end-to-end check need a **fresh** volume: use the module compose project (`omnisyn-walkthrough` currently has the dump pre-loaded, so it is not valid for criteria 2, 7 and 11; run a new project name or its volume reset option described in the compose header with `OMNISYN_SEED_DEMO=1 OMNISYN_SEED_CODES=1`), then run the SQL checks of criteria 2 to 8 and 13 through the mysql container.
- Manual, not a gate: log in as `demo_clerk`, open a fee sheet, search `breast` under CPT4 and `K80` under ICD10, and confirm descriptions and the two categories show. Not verified in the plan: fee-sheet search and browse with these codes in the UI.
- Dump check (orchestrator): `grep -c` the tuple counts in `<dump>` and compare to `manifest.json`; `sha256sum <dump>` equals the manifest.

## 7. Invariants at risk

- Strict types, PHPStan 10, no baseline entries: new files declare `strict_types`, DTOs typed, JSON parsed into typed objects, no `@var`. Guard: phpstan gate and the existing `everySrcFileDeclaresStrictTypes` static test.
- QueryUtils and nowdoc SQL: all SQL in `QueryUtilsCatalogueStore` and `QueryUtilsTospBandResolver` through QueryUtils in `<<<'SQL'`. Guard: review plus `noDirectOutputInSrc` and the sql-lint hook.
- Core/module boundary: the module writes core tables through QueryUtils as `QueryUtilsCodeStore` already does; core is not edited and names no module class. Guard: `git diff --stat` outside the module dir must be empty except `docs/work/`.
- Environment seam: `OMNISYN_` strings only in `EnvVar` (existing static test). The new variable never reaches the web request path.
- No exception text to users and catch rules: the step reports exception class names only; catches that can catch `\Error` rethrow (the `Provisioner::attempt` pattern is reused, not extended).
- Clinical data skipped on write must be reported: skipped parts and codes already present are reported by item name. These are reference lists, not patient data; no patient row is touched.
- Schema: none. `v_database` not touched.
- Compliance output: no C-CDA/FHIR/QRDA change. Value sets are deliberately not seeded.
- Privacy/PHI guard: the engine payload changes only the `tosp_codes` values to bands (non-PHI); `PhiGuardTest` and `BodyAllowList` must stay green.
- Existing demo behaviour: Reset demo and the demo seed are untouched; criteria 1 and 10.

## 8. Risks and open questions

Questions for the user (recommendation first):
1. Ship the band translation (2.5)? **Recommend yes**: without it the seeded TOSP codes are pickable but the live check cannot price them. It is a small, backwards-compatible change to what the module sends. If no, the walkthrough keeps band codes for priced scenarios.
2. Is redistributing the MOH TOSP list (about 2,115 rows) in this repo acceptable? **Recommend yes with the provenance statement** (public schedule, synthetic fees); the alternative is to keep the JSON outside the repo, which defeats reproducible provisioning. The user must confirm the licence status.
3. Separate flag `OMNISYN_SEED_CODES` (recommended) or fold into `OMNISYN_SEED_DEMO`? Recommended separate for the reasons in 2.2.

Risks:
- Volume: about 2,200 rows and a roughly 400 KB JSON load per provisioning run; mitigated by one read per type, one transaction and the time criterion. Every re-run still reads the dataset and the existing codes (cheap).
- The fee-sheet CPT4 pick list gains 2,120 rows; search is by text so it should be fine, but the code-type browse UI is unverified.
- Collisions: an existing site code with the same string is skipped and reported, so its text and price remain, but then a band-translation lookup uses that site's `code_text_short`; if it lacks `TOSP <band>` the code is sent verbatim (no worse than today). A real CPT4 code sharing a string with `OS-`/`OSD-`/TOSP strings is not expected (none of those strings is numeric).
- `ct_active` switch: an admin who deliberately disabled CPT4, HCPCS or ICD10 gets it re-enabled when the flag is set. Documented and reported; alternative is to skip activation and report only, which leaves the lists invisible.
- Price semantics: `prices` standard level only, synthetic fees; the 13 TOSP codes with a fee in the dump are demo values and the README must not present them as MOH data.
- ICD10 table absent or a site with a full ICD-10-CM load: skip or insert only the missing active codes; `K80.20` vs fixture `K80.2` mismatch stays visible in the walkthrough.
- ICD insert uses `revision = 0` and `valid_for_coding = '1'` as in the dump; a site with a different revision scheme may show duplicates in code search if its own row has `active = 0`. Accepted and documented.
- The existing tests that may need a tester update if the engineer touches them: any test that enumerates `EnvVar` cases or checks README/MAPPING text. The engineer reports these instead of editing.
- Existing walkthrough stack (`omnisyn-walkthrough`) already holds the dump's rows; it must be recreated before any verification of this feature.
