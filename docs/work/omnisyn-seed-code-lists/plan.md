# Plan: omnisyn-seed-code-lists

Branch `feat/omnisyn-seed-code-lists`. PR title `feat(omnisyn): seed the MOH TOSP, OmniSyn service and diagnosis code lists with the demo seed`. Not breaking: the changed types are module-internal (`CodeStore`, `DemoSeeder`), no public core signature changes.

Source data: `OmniSyn_OpenEMR_Codes.sql` (external attachment, 2,347 lines; "`<dump>`" below). Every count in this plan is counted from that file, never typed from memory.

## 1. Goal and non-goals

**Goal.** One seeding logic. When `OMNISYN_SEED_DEMO` is exactly `1` (trimmed, as today), the existing demo seed also adds the OmniSyn code lists so the fee sheet shows real descriptions: the MOH TOSP 2026 procedures and the five OmniSyn demo procedure codes (CPT4), the 23 `OS-*` service codes (HCPCS), the 50 ICD10 diagnoses (`icd10_dx_order_code`), standard prices for codes with a fee, and the two `superbill` categories. Same entry point (`DemoSeeder::seed`), same report, same flag decision, used by `bin/provision.php` and by Reset demo. Everything is insert-if-missing; an existing row is never changed or deleted. In addition a fee-sheet line whose code is a catalogue procedure is sent to OmniSyn as its TOSP band (2.5), because the engine only knows bands.

**Non-goals.** No `OMNISYN_SEED_CODES` flag and no second seeder. No walkthrough work (hand-off in section 3). No CQM value sets. No schema or `sql/` change, no `version.php` bump. No `.sql` executed at runtime. No full ICD-10-CM or CPT load. No change to the OmniSyn repo. No change to what Reset demo purges.

## 2. Design

### 2.1 Decisions on the dump's parts

| Part | Decision | Why |
|---|---|---|
| 2,115 TOSP + 5 `OSD-*` codes (CPT4) | Seed | The task. CPT4 is the default `tosp_code_types`. |
| 23 `OS-*` codes (HCPCS) | Seed | Fee-sheet lines for scenarios without `tosp_codes`. HCPCS is not a TOSP code type, so they are never sent as `tosp_codes` (as the dump's notes say). |
| 50 ICD10 rows | Insert into `icd10_dx_order_code` keyed on `formatted_dx_code` with `active = 1`, as the dump does; skip and report if the table is absent | Fixes the S33 "no ICD10 rows" gap. |
| Prices | `prices` row (`pr_selector` '', `pr_level` 'standard', `pr_price` = fee) only for a code this run inserted whose fee is not null | The fee sheet reads `prices`. Synthetic demo fees. |
| `superbill` list_options `omn_tosp`, `omn_svc` | Insert if absent (dump's titles and seq) | Pick-list grouping. |
| `code_types.ct_active` | Set to 1 for CPT4, HCPCS, ICD10 only when currently 0, reported by key | Codes of an inactive type are invisible; the one write to an existing row, reported not silent. VALUESET and OID are not touched. |
| `valueset` (66), `valueset_oid` (24) | **Drop** | Not read by the module; CQM tables with compliance weight. |
| Dump's delete-own-rows-first | **Drop** | Conflicts with "existing values are never overwritten". |
| Band codes `1B 1C 2B 2C 3A 3B 4A 5A 5B 7C MSP` | **Keep**, seeded through the same single path (2.4) | Existing docs, tests, OmniSyn fixtures and `DemoPatients::CODES` use them. They keep their text `OmniSyn demo code <code>` and no fee. |

### 2.2 One flag, one entry point

No new environment variable. `Provisioner` already calls `DemoSeeder::seed(...)` only when `OMNISYN_SEED_DEMO` trims to `1`, and `DemoResetService` calls the same method; the catalogue is a part of `seed()`. `Provisioner` is not modified (no extra constructor parameter, no extra step). The code step runs inside `seed()` before the patients part and keeps the existing rule that a refused run (residency field is a reserved column) writes nothing at all, codes included. The one catalogue decision point is `DemoSeeder::seedCodes`. The codes step does not depend on the residency field.

### 2.3 Reset demo

Reset runs `DemoSeeder::seed` inside its single transaction, so it re-runs the codes step: insert-if-missing, never delete or overwrite, so the purge list and what Reset deletes are unchanged (codes are not patient data). On a healthy site the re-run is one read per code type plus reads of the other parts, no inserts. If the catalogue was removed by hand, Reset restores the missing rows. A failure in the codes step rolls back the whole reset like any other seeding failure (existing behaviour).

`DemoResetResult::codesAdded` ("Demo codes added" in the result page and `codes_added=` in the audit line) means today "demo codes missing before the seed, hence added". New meaning, same mechanism: **the number of `codes` rows the seed added, band codes plus catalogue codes** (prices, ICD rows, list options and activations are not counted in it; they appear in the seeding report). It is computed from the same entry list the seeder uses: `DemoSeeder::missingCodeCount(): int` (public, read only) replaces `DemoResetService::missingCodes()`, so there is one definition. Without a catalogue (a `DemoSeeder` built without one, as in the existing isolated tests) it equals the band-codes-missing count exactly as today. The class `DemoResetResult`, the Twig template and the audit summary keep their field names and order.

### 2.4 Implementation (under `interface/modules/custom_modules/oe-module-omnisyn/`)

New (helpers used by `DemoSeeder`, nothing wired separately in `Provisioner`):
- `data/catalogue/tosp.json`, `services.json`, `icd10.json`, `manifest.json`. Rows hold exactly what is written (code, text, short text, fee or null, superbill; ICD rows hold dx_code, formatted code, short and long text). `manifest.json` records the dump's file name, sha256 and row counts per file. The dump is **not** committed.
- `scripts/build_catalogue.php <dump> <out dir>`: one-off, deterministic converter (sorted by code, stable keys; reruns are byte-identical). Dev tool, not loaded at runtime.
- `src/Provision/Catalogue/CatalogueDataset.php` plus readonly DTOs (`CodeEntry`: type key, code, text, short text, fee or null, superbill; `DiagnosisEntry`): loads the JSON with `JSON_THROW_ON_ERROR` into typed objects; data directory injected.
- `src/Provision/Catalogue/CatalogueExtras.php` (interface) and `QueryUtilsCatalogueExtras.php`: the non-`codes` tables only (prices, ICD table presence and insert, superbill options, `ct_active`). QueryUtils, SQL in `<<<'SQL'` nowdocs.

Modified:
- `src/Provision/CodeStore.php` and `QueryUtilsCodeStore.php`: keep `typeId` and `exists`; replace `insert(code, typeId, text)` by `insertEntry(CodeEntry, int $typeId): int` (returns the new id, used for the price row) and add `existingCodes(int $typeId): array<string, true>` (one read per type instead of 2,120 existence queries). The band codes are `CodeEntry` objects built from `DemoPatients::CODES` (type `DemoPatients::CODE_TYPE_KEY`, text `'OmniSyn demo code ' . $code`, no fee, empty short text and superbill). This is the single insert path: bands first, then dataset entries, one loop, one rule.
- `src/Provision/DemoSeeder.php`: constructor gets optional trailing `?CatalogueDataset $catalogue = null` and `?CatalogueExtras $extras = null`; `seedCodes` loops over `entries()` (bands, plus dataset codes when a dataset is given), skipping existing codes and inserting the rest; the report keeps the existing item `codes` (Applied if any row was added, AlreadyPresent if none, Skipped when the CPT4 type is missing, exactly as today) and adds `codes.hcpcs` (Skipped when the HCPCS type is missing, other parts continue), `codes.icd10`, `codes.prices`, `codes.superbill` and `codes.activate.<KEY>`, all under `Step::Demo` (no new `Step` case). New public `missingCodeCount()` (2.3). The writes of the catalogue parts that are not `codes` rows run in the same transaction as the code inserts when the seeder is called outside Reset (via the existing `ResetTransaction` seam is not available to the seeder, so the seeder takes the transaction wrapper as another optional trailing `?ResetTransaction`; inside Reset the outer transaction already covers it and `QueryUtils::inTransaction` nests, as the existing reset code relies on).
- `src/Provision/DemoResetService.php`: use `$this->seeder->missingCodeCount()`; remove its private `missingCodes()`; keep `CodeStore` for the refusal check.
- `src/ServiceFactory.php`: construct the dataset, extras and transaction once and pass them to both `DemoSeeder` constructions (provisioner and reset service). No other wiring.
- `src/Mapping/FeeSheetMapper.php` (+ resolver, 2.5), `README.md`, `docs/MAPPING.md`, `docs/CLERK_PARITY.md`. Compose files need no change (the flag is already passed).

Performance: one `codes` read per type, inserts in one transaction (about 2,200 on first run). If one transaction per statement proves slow, use multi-row `INSERT` chunks (chunk size a named constant). Re-runs and Reset re-runs read only.

### 2.5 TOSP band translation (kept as planned)

The OmniSyn engine looks tosp codes up by band in `ref.tosp_cap` (`1A..7C`, `MSP`) and records a cap gap for anything else; `FeeSheetMapper` currently sends the fee-sheet code verbatim, so a real code or an `OSD-*` code would arrive unknown. The dump stores the band as `code_text_short` `TOSP <band>`. For a line whose code type is in `tosp_code_types`, the mapper sends the band when the line's `codes` row has a `code_text_short` that is exactly `TOSP ` plus a band from the set found in `data/catalogue/tosp.json` (single source; not typed twice). Otherwise the code is sent unchanged, so band codes, sites' own codes and the no-resolver case behave exactly as today. A new `TospBandResolver` interface plus `QueryUtilsTospBandResolver` does one batched read per check; it is an optional trailing constructor argument of `FeeSheetMapper` (null = today's behaviour). Order, duplicates, the 20-code limit and the code-pattern drop are unchanged. `docs/MAPPING.md` `tosp_codes` row is updated.

Rejected: ask OmniSyn to resolve real codes (other repo); rewrite the code in `billing` (alters the record); band codes only (does not deliver the list). If the user declines the mapper change, drop 2.5 and criteria 14 to 17 (open question 1).

### 2.6 Provenance and licence (README and `data/catalogue/README.md`)

The TOSP list is the public MOH TOSP 2026 schedule (updated 1 Jun 2026: procedure codes and rankings, as in the OmniSyn repo's `tosp_procedures.csv`); the five `OSD-*` and 23 `OS-*` codes and every fee are invented for the demo and are not MOH or insurer figures; ICD-10 titles are the standard short and long titles; the type slot is only named CPT4 and no CPT descriptors are redistributed; synthetic demo data only.

## 3. Hand-off for the later walkthrough plan (not planned here)

The whole walkthrough (`docs/omnisyn/walkthrough`, PR #12 on `rpfilomeno/docs-omnisyn-test-walkthrough`, plus the unfinished class P) must be redone: old screenshots show `OmniSyn demo code 1B`. The walkthrough plan must pick up:
- Stack: `OMNISYN_SEED_DEMO=1` alone now seeds the lists. Use a fresh volume: the current `omnisyn-walkthrough` stack has the dump loaded by hand, so the seeder would find everything present.
- Scenarios with `tosp_codes` in the OmniSyn fixtures (`scenarios_43.json`: S01-S08, S18, S21-S23, S25-S30, S42): use a catalogue code of the fixture's band (code whose `code_text_short` is `TOSP <band>`; `OSD-*` exist for 1C, 2B, 3B, MSP) instead of the band code. Valid only if 2.5 ships; otherwise keep band codes.
- Scenarios without `tosp_codes` (S09-S17, S19, S20, S24, S31-S33, S44-S48): use the `OS-*` HCPCS lines named in the dump's `code_text_short` notes (e.g. `OS-WI-CONS`, `OS-ACC-PROC`, `OS-ONC-PEMB`, `OS-CDMP-CX`). They are not sent as `tosp_codes`; fees only help the sheet total.
- S33 can carry a diagnosis. The dump has `K80.20`, the fixture `K80.2`; the module sends the code only and the engine compares exact strings, so ADVISORY ERR-21 may remain. Re-record; re-examine the CLERK_PARITY S33 row.
- `primary_diagnosis` is sent only with exactly one distinct ICD line matching the module's pattern.
- Retake fee-sheet search and pick-list screenshots; the two new `superbill` categories are visible.

## 4. Acceptance criteria

DB criteria run on a fresh database after `bin/provision.php --site=default` unless stated. Expected counts are recomputed from `<dump>` by the tester.

1. Flag: with `OMNISYN_SEED_DEMO` unset or any value other than `1` after trimming (`0`, `true`, `yes`, empty), provisioning writes no row to `codes`, `prices`, `icd10_dx_order_code` or `list_options` and the report has no `codes*` entry. With it exactly `1` (also ` 1 `) the catalogue is seeded. There is no `OMNISYN_SEED_CODES` anywhere in the module (grep finds none) and `EnvVar` has no new case.
2. With the flag: `codes` rows of type CPT4 other than the 11 band codes equal the number of CPT4 tuples in `<dump>` (the orchestrator counted 2,120), HCPCS rows equal the `OS-*` tuples (23), and on an install with no matching diagnoses `icd10_dx_order_code` gains one row per dump ICD tuple (50).
3. Spot rows equal the dump byte for byte (code, `code_text`, `code_text_short`, `fee`, `superbill`, `active` 1): `SA701B` (text starts `[3A] BREAST, DUCTAL LESIONS`, short `TOSP 3A`, fee NULL), `OSD-2B-POLYP`, `OS-ONC-PEMB`, `OS-WI-PROC` and at least 20 rows chosen by the tester across the file. `K80.20` has formatted code `K80.20` and the dump's short and long text. The 11 band codes exist exactly once each under CPT4 with text `OmniSyn demo code <code>`, active 1, no fee.
4. `prices` has one row (`pr_selector` '', `pr_level` 'standard', `pr_price` = fee) per code inserted by the run with a non-null fee, none for codes without a fee, and none for the band codes; the count equals the number of such tuples in `<dump>` (41 in the orchestrator's load).
5. `list_options` has `superbill` rows `omn_tosp` and `omn_svc` with the dump's titles; fee-bearing catalogue codes carry the matching `superbill` value.
6. `code_types.ct_active` is 1 for CPT4, HCPCS and ICD10 afterwards; no other `code_types` row changed; a type changed from 0 appears in the report as `codes.activate.<KEY>` Applied.
7. Idempotent for the single seeding path: a second `bin/provision.php` run with the flag leaves the row counts of `codes`, `prices`, `icd10_dx_order_code`, `list_options` and the patient and user counts identical, and every `codes*` report item is AlreadyPresent.
8. Never overwrite or delete: before the run insert CPT4 `SA701B` with text `Admin text` and fee 1.23 plus its price row, HCPCS `OS-WI-CONS` with another text, an active ICD row `K80.20` with another `short_desc`, a CPT4 `1B` with text `Mine`, and a `superbill` option `omn_tosp` titled `Mine`. After the run those rows are unchanged, `SA701B` has exactly one price row, and every other catalogue row is present. Site rows outside the catalogue (for example CPT4 `99213`) are unchanged.
9. Partial and failed runs, single report: a site without a CPT4 type reports `codes` Skipped and still seeds HCPCS and ICD parts and the patients; without the ICD table `codes.icd10` is Skipped; a refused run (reserved residency column) writes no code, price, ICD or list row. An injected store failure in the codes step leaves the `codes` and `prices` counts unchanged (one transaction), is reported as failed by exception class name only through the existing `Provisioner` attempt handling, and the later provisioning steps still run. The seeding produces one report and one log record (names only), as today.
10. Reset demo re-runs the same step: after a Reset on a seeded site the counts of `codes`, `prices`, `icd10_dx_order_code` and `list_options` are identical to before and no catalogue row was deleted or changed (including a row the admin edited, as in 8); the purge list in the README and the tables Reset deletes from are unchanged. If a catalogue code was deleted by hand before the Reset, the Reset restores it and the result's `codesAdded` counts it; with nothing missing `codesAdded` is 0. On a site with only the 11 band codes missing, `codesAdded` is 11 minus those present, as before. The Reset result page row "Demo codes added" and the audit line `codes_added=` keep their labels and positions. On a fresh seeded site Reset finishes without new rows and within the existing reset time.
11. Time: on the module compose stack with a fresh volume and `OMNISYN_SEED_DEMO=1`, the provisioning step that seeds codes adds no more than 60 seconds to the run (orchestrator measures with and without; if exceeded, batching per 2.4 is required, not a higher limit), and a re-run adds no inserts.
12. Reproducibility: `php scripts/build_catalogue.php <dump> <tmp>` twice gives byte-identical files equal to the committed `data/catalogue/*.json`; `manifest.json` holds `sha256sum <dump>` and counts equal to the data files and to the dump.
13. No `valueset` or `valueset_oid` row is added by any run; `ct_active` of VALUESET and OID is unchanged.
14. (If 2.5 ships.) A check with CPT4 lines `SA701B` and `OSD-2B-POLYP` sends `tosp_codes` `["3A","2B"]` in line order; a CPT4 `1B` line is sent as `1B`; a CPT4 `99213` line (no `TOSP` short text) as `99213`; an HCPCS `OS-WI-CONS` line is absent from `tosp_codes`.
15. (If 2.5 ships.) The request body still passes `BodyAllowList`, and every input without catalogue codes maps byte-identically to today's output.
16. (If 2.5 ships.) With no resolver, or a resolver that finds no row, the mapper output equals today's for all existing mapper test inputs.
17. (If 2.5 ships.) The bands the resolver accepts are exactly the `TOSP <band>` values present in `data/catalogue/tosp.json`.
18. Docs: README variable table still lists only `OMNISYN_SEED_DEMO`, whose Effect and the provisioning step 5 text now name the code lists; the "Demo seed" paragraph lists CPT4 band codes, TOSP/OSD codes, `OS-*`, ICD10 rows, prices, superbill categories, the activation of the three code types, and the provenance and "synthetic demo data only" statement; the "Reset demo" section says the demo seed it re-runs includes the code lists, insert-if-missing, never deleted, purge list unchanged, and that "Demo codes added" counts all code rows added; MAPPING.md `tosp_codes` row describes 2.5 (if shipped); CLERK_PARITY.md notes ICD rows are seeded. The README sentence "No encounter, billing line or diagnosis is seeded" stays true (ICD rows are code-list entries, not patient diagnoses): word it so.
19. Gates (section 6) are green, with no new PHPStan baseline entry.

## 5. File ownership

**Engineer** edits (under `interface/modules/custom_modules/oe-module-omnisyn/`): `src/**`, `data/**` (new), `scripts/**`, `docs/**` except `docs/evidence`, `README.md`, `docker/**`, `bin/provision.php`; may add new test files for its new classes. May not edit existing tests, fixtures, `phpstan*`, `.phpstan/**`, `phpunit*.xml`, `rector*.php`, `CLAUDE.md`, `AGENTS.md`, `.claude/**`, `.github/**`, core `sql/**`, `sites/**`, `public/assets/**`. Must not read `acceptance/`.

**Engineer reports, does not fix, existing tests the change breaks.** The tester (and only the tester, and only the files below) updates existing tests; any other existing test that fails is reported by the engineer to the orchestrator first, then added to this list by the orchestrator.

Existing tests the tester must update (all under `tests/Tests/`):
1. Fakes that implement `CodeStore`, because `insert` is replaced by `insertEntry` and `existingCodes` is added: `Isolated/Modules/OmniSyn/Support/RecordingDemoStore.php` and `Isolated/Modules/OmniSyn/Support/ResetWorld.php` (and any other class found by `grep -rl "implements CodeStore"`). Keep their recorded-code lists (`insertedCodes`) semantics so the assertions on band codes still hold.
2. `Services/Modules/OmniSyn/ProvisionDbTestCase.php` and the DB tests that use it (`ProvisionDemoSeedTest`, `ProvisionCliTest`, `DemoResetPatientsDbTest`, `DemoResetDbTestCase`): setup and teardown back up and delete only the 11 band codes (`DEMO_CODES`); with the catalogue seeded in `SEED_DEMO=1` runs they must also remove (or snapshot and restore) the catalogue rows, their prices, the ICD rows and the two `superbill` options so tests stay isolated and `codeCount()`-style before/after comparisons are about the run under test. `ProvisionDemoSeedTest::theElevenDemoCodesAreWrittenOnceEachUnderTheCpt4TypeId` stays valid (it filters on the 11 codes); the "no demo codes" and refusal tests stay valid and must now also assert no price, ICD or `superbill` row.
3. `DemoResetPatientsDbTest` lines asserting `codesAdded` after a second reset (0) stay valid; add the catalogue cases of criterion 10.
4. `Isolated/Modules/OmniSyn/acceptance/DemoResetServiceTest.php` (`count(DemoPatients::CODES) - 1`) and `ParitySeedCatalogueTest.php` build `DemoSeeder` with five arguments and no catalogue: they stay valid unchanged; only add cases where the catalogue is injected.
5. Static and doc tests, only if they fail on the new text: `ModuleStaticChecksTest` (the claim that only listed classes insert rows, if it matches `INSERT` in the new classes), `MappingDocTest` (if it pins the `tosp_codes` row text), and any test that pins the README "Demo seed" or "Reset demo" wording (grep `Demo seed`, `codes_added`, `Demo codes added`).

**Tester** edits only `tests/**` (isolated: `tests/Tests/Isolated/Modules/OmniSyn/`; DB: `tests/Tests/Services/Modules/OmniSyn/`; fixtures under `tests/**/fixtures/`; held-out tests in `acceptance/`). It reads `<dump>` itself to build its expected fixture (counts, sample rows) and writes no product file. New tests from the criteria: seeder (isolated, injected store fakes: never-overwrite, partial skip, report items, `missingCodeCount`), dataset parser and manifest, converter reproducibility, band resolver and mapper (2.5), DB idempotency, never-overwrite, Reset re-run and `codesAdded`. Weakeners (skip/only/todo markers) are forbidden; a test that cannot run is reported, not skipped.

**Planner** wrote only `docs/work/omnisyn-seed-code-lists/plan.md`. `npm run check:lane -- --role <role> --base <sha>` governs each round; JSON under `data/` is a product path.

## 6. Gates (orchestrator only; none run by the planner)

Docker needs `sudo -n`; `openemr-cmd` is not installed.
- Preferred: `sudo -n docker compose -f docker/development-easy/docker-compose.yml up --detach --wait`, then `... exec openemr /root/devtools <cmd>` for `phpunit-isolated`, `psr12-report`, `phpstan` (full tree), `rector-dry-run`, `php-parserror`, `codespell`, `unit-test`, `services-test`, `api-test` (the commands behind the aliases in AGENTS.md). Fallback if the stack will not start: `sudo -n docker run --rm -v "$PWD":/app -w /app <php 8.4 image with composer and vendor> composer phpunit-isolated` (and `composer phpstan`, `phpcs`, `rector-check`, `php-syntax-check`), stating which gates were infeasible.
- DB-backed module tests: `vendor/bin/phpunit --filter OmniSyn` in that container. Criteria 2 to 11 need a **fresh** database: do not use the existing `omnisyn-walkthrough` project (the dump is loaded in it); use a new compose project or reset its volumes, with `OMNISYN_SEED_DEMO=1`, and run the SQL checks through its mysql container. Also run a Reset demo through the settings page or `DemoResetService` and check criterion 10.
- Dump check: `grep -c` tuple counts in `<dump>` equal `manifest.json`; `sha256sum <dump>` equals the manifest.
- Manual, not a gate: as `demo_clerk`, fee-sheet search for `breast` (CPT4) and `K80` (ICD10). Not verified here: fee-sheet search and browse with these codes in the UI.

## 7. Invariants at risk

- Strict types, PHPStan 10, no baseline entries: new files declare `strict_types`, typed DTOs, JSON parsed into typed objects, no `@var`. Guard: phpstan gate, existing `everySrcFileDeclaresStrictTypes` test.
- QueryUtils and nowdoc SQL: all new SQL in `QueryUtilsCodeStore`, `QueryUtilsCatalogueExtras`, `QueryUtilsTospBandResolver`. Guard: review and the sql-lint hook.
- Core/module boundary: only module files change; core tables are written through QueryUtils as `QueryUtilsCodeStore` already does. Guard: `git diff --stat` outside the module dir shows only `docs/work/`.
- Env seam: no new `OMNISYN_` string; the flag decision stays where it is. Guard: `theEnvironmentSeamsAreExactlyTheThreeAllowListedFiles`.
- Reset demo semantics: it still deletes only patient data; it gains a read-mostly codes step. Guard: criterion 10 and the unchanged purge-list tests.
- Exception text and catch rules: the codes step lets exceptions propagate to the existing `attempt` and reset handlers, which log class names only; no new catch that swallows `\Error`.
- Clinical data skipped on write must be reported: skipped parts are reported by item name; these are reference lists, no patient row is touched.
- Audit events: the Reset audit event is still written after commit; `codes_added` keeps its name.
- PHI guard: the engine body changes only `tosp_codes` values to bands; `PhiGuardTest` and `BodyAllowList` stay green.
- Schema: none. Compliance output: none; value sets deliberately not seeded.

## 8. Risks and open questions

Questions (recommendation first):
1. Ship the band translation (2.5)? **Recommend yes**: without it the seeded TOSP codes are pickable but the live check cannot price them. Small and backwards compatible.
2. Redistribute the MOH TOSP list (about 2,115 rows) in this repo with the provenance statement? **Recommend yes**; the user must confirm the licence status.

Risks:
- Reset demo now carries the codes step. Cost on a seeded site is a few reads; a broken or unreadable dataset file would make Reset fail and roll back (so the demo is never left half done). Dataset load is covered by criterion 12 and a parse test.
- First provisioning run adds about 2,200 rows and loads about 400 KB of JSON; mitigated by one read per type, one transaction, criterion 11.
- The fee-sheet CPT4 list gains 2,120 rows; search is text based so it should be fine; browse is unverified.
- `codesAdded` changes meaning from "band codes added" to "code rows added"; on a site seeded before this change the first Reset reports about 2,120 more. Documented in the README.
- Collisions: an existing site code with the same string is skipped and reported present, keeping its text and price; its `code_text_short` then decides the band translation (sent verbatim if it lacks `TOSP <band>`, no worse than today). No catalogue string is a numeric CPT code.
- `ct_active` re-enables a type an admin disabled; documented, reported by key.
- Price semantics: standard level only, synthetic; the README must not present them as MOH data.
- ICD: insert uses `revision = 0` and `valid_for_coding = '1'` as the dump does; a site with a full ICD-10-CM load keeps its rows (keyed on formatted code with `active = 1`); `K80.20` versus fixture `K80.2` stays visible in the walkthrough.
- Test fakes and DB test teardown must be updated by the tester (section 5), or catalogue rows leak between DB tests.
- The existing walkthrough stack must be recreated before verification.
