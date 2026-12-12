# Plan: OmniSyn module auto-setup (fresh volume comes back configured)

Branch: `feat/omnisyn-auto-setup`. Module root `M` = `interface/modules/custom_modules/oe-module-omnisyn/`.
Read first: `docs/architecture/README.md`, `interface-and-forms.md` (layout_options), `compliance.md` is NOT touched.

## 1. Goal and non-goals

**Goal.** After `docker compose down -v && docker compose up` a stack that has the module directory and the `OMNISYN_*` env vars comes back with: the module registered, installed and enabled; settings stored (key encrypted); the residency field present on the demographics layout; the Modules menu link present; and, only when asked, synthetic demo codes and patients. All of it idempotent, safe on every start, silent-skip when env is missing, never overwriting an admin-set value, never logging or echoing the key.

**Non-goals.** No change to check/fail-open/runtime behaviour. No change to core files (`standard.json`, `docker/development-easy`, `docker/production`, `docker/binary`, `openemr.sh`, `sql/`, core `version.php`). No new ACL. No real names, real keys or real URLs written anywhere. No env reads at runtime (only provisioning). No Doctrine Migrations. Demo data never created without `OMNISYN_SEED_DEMO=1`.

## 2. Design

### 2.1 Where one-time setup runs (the chicken-and-egg)
OpenEMR loads a module bootstrap only when `modules.mod_active=1` (`src/Core/ModulesApplication.php`), so the module cannot enable itself. Decision:

- **A. CLI entry `M/bin/provision.php`** (CLI only; returns silently when `PHP_SAPI !== 'cli'`). It does the same bootstrap as `bin/console` (site from `--site`, default `default`; `$ignoreAuth`, `$sessionAllowWrite`, `require interface/globals.php`; runs as the web user, `RootCliGuard` in globals refuses root), then builds `ServiceFactory::provisioner()` and calls `run()`. Site is read with Symfony `ArgvInput`, not `$argv`. No echo. The single outermost superglobal write (`$_GET['site']`, as in `bin/console`) lives only here, see risk R1.
- **B. `ModuleManagerListener` on `enable`** also runs the settings + layout steps (2, 3) so a manual Module Manager enable picks env up. It never runs step 1 or 5, never alters the returned status, never throws (see 2.5). Note: php-fpm usually clears env, so on a web enable this normally finds no env and skips quietly; it is a convenience, not the Docker path.
- **C. Docker.** `M/docker/compose.provision.example.yml`: a one-shot sidecar `omnisyn-provision`, same image and volumes as the `openemr` service (`volumes_from: [openemr]`, image via `${OPENEMR_IMAGE:?}`), `depends_on: openemr: condition: service_healthy`, `restart: on-failure`, `entrypoint: []`, command `su-exec apache php /var/www/localhost/htdocs/openemr/interface/modules/custom_modules/oe-module-omnisyn/bin/provision.php`. Env is passed by bare name (`environment: [OMNISYN_BASE_URL, ...]`), so values come from the shell or an out-of-repo `--env-file`; no value is in any file. It runs on every `compose up`, after OpenEMR's own auto-configure (the healthcheck gates on it). Rejected: wrapping/patching `openemr.sh` (forbidden, core), a Docker entrypoint wrapper (same), a boot-time hook inside the module (cannot run while disabled), core `openemr:zfc-module` commands alone (would re-enable a module an admin disabled, and do not notify `ModuleManagerListener`, so the background service row stays inactive).
- `M/docker/README.md` section (in module README) states: the module directory must be present at the path above (bind mount, or `COPY` into a derived image; the dev-easy stack already bind-mounts the repo).

### 2.2 Classes (all `declare(strict_types=1)`, final, constructor-injected, namespace `OpenEMR\Modules\OmniSyn\Provision` unless noted)
- `EnvVar` (backed enum): the only file containing `OMNISYN_` literals. Cases: BASE_URL, INTEGRATION_ID, INTEGRATION_KEY, ROLE_MAP, TOSP_CODE_TYPE, RESIDENCY_FIELD, RESIDENCY_MAP, PATIENT_TOKEN_OVERRIDES, KILL_SWITCH, SEED_DEMO.
- `EnvReader` (interface): `get(EnvVar): ?string` (null when unset or blank after trim) and `anySet(): bool`. `ProcessEnvReader` is the only class that calls `getenv()`. Tests use a fake.
- `Provisioner`: orchestrates `run()` (steps 1,2,3,5) and `runSettings()` (steps 2,3, for the listener). Returns `ProvisionReport` and emits exactly ONE PSR-3 record per call (names only, see 2.5).
- `ProvisionReport` / `Step` (enum) / `Outcome` (enum Applied, AlreadyPresent, Skipped, Failed): per setting key / step results; carries no values.
- `ModuleRegistry` (interface) + `QueryUtilsModuleRegistry`: `isRegistered()`, `register()` (mirrors `InstModuleTable::register`: `modules` row with `type`=custom, `mod_active`=0, plus `module_acl_sections` row; name from `info.txt`), `runTableSql()` (core `SQLUpgradeService` over `M/table.sql`, throw on error, no output; then `sql_run=1`, `sql_version` from `M/version.php` as `InstallModule` does), `activate()` (`mod_active=1`), `isActive()`.
- `BackgroundServiceSwitch` (namespace `OpenEMR\Modules\OmniSyn`): the `UPDATE background_services SET active=? WHERE name='OmniSynOutbox'` extracted from `ModuleManagerListener::setService`; used by the listener and by step 1. Listener behaviour unchanged.
- `SettingsApplier`: step 2. Reads raw rows through `SettingsStore`, writes through `SettingsRepositoryInterface::save` (key encrypted there). Uses `SettingsRules`.
- `Settings\SettingsRules` (new, request-free): the url guard, field-id / code-type regexes, residency line, override line, role check, currently private in `Web\SettingsValidator`. `SettingsValidator::parse` is refactored to delegate with byte-identical behaviour (rejected: building a fake `Request` from env; rejected: duplicating the URL guard).
- `ResidencyLayoutProvisioner` + `LayoutStore` (interface) / `QueryUtilsLayoutStore`: step 3.
- `DemoSeeder` + `CodeStore` / `DemoPatientStore` (interfaces) with QueryUtils/`PatientService` implementations; `ClockInterface` injected: step 5.
- `ServiceFactory::provisioner()` is the composition root. Group titles come from `AclExtended::aclGetGroupTitleList` via a `\Closure` as in `settingsController()`.
- `Bootstrap::addMenuItem(MenuEvent): MenuEvent` (step 4).

### 2.3 Env input formats (conversion owned by `SettingsApplier`)
Lists are separated by a newline, a literal backslash-n, or `;`. Blank entries ignored. An invalid entry invalidates the whole setting (same all-or-nothing as the form).

| Env | Format | Stored in `omnisyn_settings` |
|---|---|---|
| BASE_URL | URL, trimmed, trailing `/` removed, must pass `SettingsRules` url guard | `base_url` |
| INTEGRATION_ID | non-empty string, trimmed | `integration_id` |
| INTEGRATION_KEY | non-empty, only trailing newline stripped | `integration_key` (encrypted via `SettingsRepository`) |
| ROLE_MAP | `ACL group title=CLINIC_CLERK` or `=CLINIC_DOCTOR` entries; group must exist in the ACL group list | `role_map` JSON object |
| TOSP_CODE_TYPE | comma list of code-type keys, form regex | `tosp_code_types`; default from the brief: `CPT4` |
| RESIDENCY_FIELD | `[A-Za-z0-9_]+` | `residency_field_id`; default: `citizenship` |
| RESIDENCY_MAP | `VALUE=SC\|PR\|EP\|MDW` entries | `residency_map` JSON object; default: `Singaporean=SC` and `Permanent Resident=PR` |
| PATIENT_TOKEN_OVERRIDES | `PID=TOKEN`, token `(SYN\|OEMR)-...` per `SettingsRules` | `patient_token_overrides` JSON object |
| KILL_SWITCH | truthy = `1,true,yes,on` (case-insensitive); anything else falsy | see 2.4 |
| SEED_DEMO | exactly `1` | step 5 only |

### 2.4 Enabled flag vs kill switch (decision)
`OMNISYN_KILL_SWITCH` truthy means "the check stays OFF" (`enabled=0`); this is the inverse of the UI label "Turn the OmniSyn check on (kill switch)" and README must say so in one sentence. The env only ever seeds an absent row:
- `enabled` row present (even `0`): untouched, whatever the env says.
- row absent, kill switch truthy: write `enabled=0`.
- row absent, kill switch not truthy, and base_url, integration_id and key are all non-empty in storage after step 2: write `enabled=1`.
- otherwise no row written (module reads as off); outcome `Skipped`.
Emergency kill on a running site is done in the settings page, not by env (see O2).

### 2.5 Idempotency, safety and logging rules (all steps)
- Check before write. Optional settings (tosp, residency field/map, overrides, role map, enabled): applied only when the row is **absent**; a present row, even empty, is an admin save (the form writes every row) and is left alone. Credentials (base_url, integration_id, key): applied when absent **or empty**. The key's presence is judged on the raw stored row (non-empty), never by decrypting, so an unreadable stored key is not overwritten.
- If no `OMNISYN_*` variable is set at all, steps 2, 3 and 5 do nothing (defaults are not written either); one log line.
- An invalid env value: that setting is skipped, others continue.
- Exactly one log record per `run()` / `runSettings()`, level info (warning if any Failed), message fixed, context = setting/step names grouped as applied / present / skipped / failed. Never a value, never the Throwable object (traces can carry the key as an argument): log the exception class name only.
- Catches name specific types (`SqlQueryException`, `CryptoGenException`, `\RuntimeException`), never `\Throwable`; a failed step is reported `Failed` and the next step still runs. `\Error` propagates.
- Salt: `SettingsRepository::load()` is called once first so the salt row exists exactly as in the normal bootstrap; an unreadable salt is never replaced (existing rule).
- Exit code of `bin/provision.php`: 0 on success or skips, 1 if any step Failed.
- Queries only through `QueryUtils`, multi-line SQL in `<<<'SQL'` nowdocs. No audit events are queued (no new "write happened" event type); core insert paths used for patients write their own.

### 2.6 Step designs
1. **Register/install/enable (first run only).** Order: register if absent (`mod_active=0`); run `table.sql` every run (guarded, idempotent); then **only if the provisioned marker is absent**: `activate()`, `BackgroundServiceSwitch(1)`, write marker row `provisioned` in `omnisyn_settings` last. Marker present means an admin may have disabled the module on purpose: never re-enable. A half-finished first run (no marker) completes on the next start.
3. **Residency field.** Looked up in core: `citizenship` is NOT a core DEM field and not a `patient_data` column (`sql/database.sql`), so it must be created. Module needs only: `patient_data.<field>` column holding the raw text that matches a residency-map key (`PatientFactsReader` selects the column if `QueryUtils::listTableFields('patient_data')` has it). For the field id that step 2 stored or already holds equal to the env-effective value: (a) if the column is missing, add it as `TEXT` exactly as `interface/super/edit_layout.php::addOrDeleteColumn` does (guarded by a column-existence check); (b) if no `layout_options` row with `form_id='DEM'` and that `field_id` exists, insert one: `data_type` = text (2), `uor`=1, `title` "Citizenship", `source`='F', other columns defaults of the table; `group_id` = the group of the core DEM field `language`, falling back to the lowest DEM group; `seq` = max(seq) in that group + 1 (all computed by query, none hard-coded). Never edits an existing layout row.
4. **Menu.** `Bootstrap` registers a `MenuEvent::MENU_UPDATE` listener **independent of the enabled flag** (an admin needs the link to turn the check on; the existing Script/Style listeners stay gated). It appends one child to the top-level item with `menu_id` `modimg` ("Modules"): label `xlt('OmniSyn Settings')`, url `/interface/modules/custom_modules/oe-module-omnisyn/public/settings.php`, `acl_req` `["admin","manage_modules"]` (same check as `mayManage`), `global_req` empty. If `modimg` is absent the listener does nothing. Pattern: `oe-module-dorn` `addCustomModuleMenuItem`.
5. **Demo seed (only `OMNISYN_SEED_DEMO=1`).**
   - Codes: resolve the CPT4 id from `code_types` where `ct_key='CPT4'` (never hard-coded; absent means Skipped with one note). For each of `1B 2B 2C 3A 3B 4A 5A 5B MSP` insert into `codes` (`code`, `code_type`, `code_text` synthetic "OmniSyn demo code <code>", `active`=1, no fee) only when no row with that code and type exists.
   - Patients: profiles from the brief, age in years: P01 38 Singaporean; P03 56; P06 29; P07 44 Permanent Resident; P09 7; P10 35; P13 58. P03, P06, P09, P10, P13 get "Singaporean" (O3). `pubpid` = `SYN-Pxx` is the stable marker; created through `PatientService` (uuid, pid, events) with synthetic name `Synthetic` / `Pxx`; `DOB` = run date minus the age, computed so the module's own `AgeCalculator` returns exactly that age on the run date including 29 February; the value goes in the column named by the effective `residency_field_id`. An existing patient with that `pubpid` is never modified (ages therefore drift over time, accepted).
   - Overrides: merge `pid => SYN-Pxx` into `patient_token_overrides` only where that pid has no entry and the token is not already used by another pid; all other entries kept. Written through `SettingsRepository::save`.
   - Anything skipped (no CPT4 type, column missing, validator refusal) is named in the single log record and in the `ProvisionReport`; the CLI exit code stays 0 for skips.

### 2.7 Docker verification (orchestrator, end to end)
Use a throwaway worktree stack (`openemr-cmd worktree add`; project name and port offset from `openemr-cmd worktree list`, not assumed). The module is already in the container because dev-easy bind-mounts the repo at `/var/www/localhost/htdocs/openemr`. Export dummy synthetic `OMNISYN_*` values in the shell (not in any file), `docker compose -p <project> -f <dev-easy compose> -f M/docker/compose.provision.example.yml down -v`, then `up --detach --wait`. Then run the SQL checks in the acceptance list, run the provisioner a second time (`docker compose run --rm omnisyn-provision`), and diff table checksums. Check `docker compose logs` for the key value (must be absent).

## 3. Acceptance criteria (observable; tester writes tests from these alone)

Setup of every DB-backed criterion: a database where the module's tables exist (or not, as stated), `OMNISYN_*` supplied through a fake `EnvReader` where the test builds `Provisioner`, or real env for the CLI. "Run twice" means: run, snapshot the listed tables, run again, snapshots equal.

**Step 1: register/enable**
1. With no `modules` row for `oe-module-omnisyn`, `run()` leaves exactly one row with `mod_directory='oe-module-omnisyn'`, `type=0`, `mod_active=1`, `sql_run=1`, one `module_acl_sections` row for it, the four `omnisyn_*` tables, and `background_services.active=1` for `OmniSynOutbox`.
2. A second `run()` changes no row in `modules`, `module_acl_sections`, `background_services`, `omnisyn_settings` (checksum equal).
3. With the module present, `mod_active=0` set by an admin, and the `provisioned` marker present, `run()` leaves `mod_active=0` and `background_services.active` as it was.
4. With a registered module but no marker (interrupted first run), `run()` completes enable and writes the marker.
5. `ModuleManagerListener::moduleManagerAction('enable', ...)` returns the status it was given, still sets the service active, and with no env set writes nothing to `omnisyn_settings` beyond what existed; with a fake env set it applies steps 2 and 3 but never touches `modules`.

**Step 2: settings**
6. With env set (url `https://...` valid, id, key, role map, residency map, overrides) and an empty store: `base_url`, `integration_id`, `role_map`, `residency_map`, `patient_token_overrides` rows hold exactly the converted values in the formats of 2.3 (JSON objects for maps); `integration_key` has `is_encrypted=1` and its stored text differs from the plaintext; `SettingsRepository::load()` returns the plaintext key and the parsed maps.
7. Defaults: with at least one `OMNISYN_*` set and TOSP / residency field / residency map env unset, the rows read `CPT4`, `citizenship`, and a map equal to `{"Singaporean":"SC","Permanent Resident":"PR"}`. With no `OMNISYN_*` set at all, `omnisyn_settings` is unchanged and nothing but one log line is produced.
8. Never overwrite: for each setting, pre-store a different value (for optional settings an empty string counts as set; for the credential trio a non-empty value), run with env set to other valid values: stored values unchanged. An empty stored `base_url`/`integration_id`/`integration_key` is filled.
9. Enabled flag, four cases on an empty store, each with a valid trio: kill switch unset gives `enabled=1`; `OMNISYN_KILL_SWITCH` in `1,true,YES,On` gives `enabled=0`; with only url and id (no key) no `enabled` row is written; with a pre-stored `enabled=0` and a valid trio and no kill switch the row stays `0`; with a pre-stored `enabled=1` and kill switch truthy it stays `1`. Falsy values (`0`, `false`, `no`, `off`, empty) are not kill switches.
10. Validation: `OMNISYN_BASE_URL` set to `http://example.test` (non-localhost http), to a URL with credentials, a query, `https://169.254.169.254`, or `file:///x` is not stored; other settings still apply; `enabled` is not set to 1 because the trio is incomplete. Same for a role map naming a non-existent ACL group, a role other than CLINIC_CLERK/CLINIC_DOCTOR, a residency line with code other than SC/PR/EP/MDW, a token override with a bad token, a TOSP value with punctuation other than commas.
11. Parity: for every accepted/refused case in 10, the same text pushed through the settings form (`SettingsValidator`) gives the same verdict (`SettingsValidatorTest` must still pass unchanged).
12. Secrets: with a distinctive key value, no log record from any `run()` (success, invalid-URL, forced DB failure) contains the key, and no log context contains a Throwable object; the key never appears in stdout/stderr of `php bin/provision.php`; the CLI prints nothing at all to stdout.
13. Exactly one log record per `run()` and per `runSettings()`, including the no-env case and the all-already-present case; context lists names only (no env value, no URL, no id).
14. Missing env never fails: `php bin/provision.php` with no `OMNISYN_*` exits 0; with a half-set env (url only) exits 0 and stores the url only.
15. Runtime guarantee kept: only `ProcessEnvReader` calls `getenv`; only `EnvVar` contains `OMNISYN_`; no other file under `M/src` or `M/bin` reads env; no `$_GET/$_POST/$_REQUEST/$_ENV/$GLOBALS` or `filter_input` in `M/src`; `Bootstrap` and `ServiceFactory::settings()` never reference `EnvReader`.

**Step 3: residency layout field**
16. On a stock database (no `citizenship` column, no DEM layout row): after `run()` with env set, `patient_data` has a `citizenship` column and `layout_options` has exactly one row `form_id='DEM', field_id='citizenship'` with `data_type=2`, `group_id` equal to the group of DEM `language`, `seq` greater than every other `seq` in that group. Run twice: both tables unchanged by the second run, still one layout row.
17. Column present but no layout row: only the row is added. Layout row present (any group/seq) but no column: only the column is added, the row is untouched.
18. With a stored `residency_field_id` that differs from the env-effective one, step 3 changes nothing.
19. `PatientFactsReader::read($pid, 'citizenship')` returns the value stored in that column for a patient (existing `PatientFactsReaderTest` shape).

**Step 4: menu**
20. Dispatching `MenuEvent::MENU_UPDATE` with a menu containing the `modimg` item, after `Bootstrap::subscribeToEvents()`, adds exactly one child labelled "OmniSyn Settings" with the settings URL and `acl_req` `["admin","manage_modules"]`; a menu without `modimg` is returned unchanged; dispatching twice on a fresh menu each time adds one child each time. This holds with the enabled flag both `true` and `false`; with `false` there are still zero Script/Style filter listeners (`KillSwitchTest` unchanged).
21. `interface/main/tabs/menu/menus/standard.json` is byte-identical to master (`git diff master -- interface/main/tabs/menu/menus/standard.json` empty).
22. In a logged-in admin session the main nav Modules menu shows the entry and it opens the settings page with HTTP 200; a user without `admin/manage_modules` does not see it.

**Step 5: demo seed**
23. `OMNISYN_SEED_DEMO` unset or not exactly `1`: no row added to `codes` or `patient_data`; no override written.
24. With `1`: `codes` holds exactly one row per code `1B 2B 2C 3A 3B 4A 5A 5B MSP` with `code_type` equal to `SELECT ct_id FROM code_types WHERE ct_key='CPT4'`; pre-existing rows with the same code and type are not duplicated or changed; if CPT4 is not in `code_types`, no codes are written and the report says Skipped.
25. `patient_data` holds exactly one patient per `pubpid` `SYN-P01, SYN-P03, SYN-P06, SYN-P07, SYN-P09, SYN-P10, SYN-P13`. With `FakeClock` on several dates (including 29 February and a birthday date) `AgeCalculator->years(DOB)` is 38, 56, 29, 44, 7, 35, 58 respectively; the residency column reads `Singaporean` for P01 and `Permanent Resident` for P07; and `PatientAttributeMapper` (with the stored map and field) returns body `residency` `SC` / `PR` for them and no SetupIssue for any of the seven.
26. Overrides: after seeding, `patient_token_overrides` contains `<pid of SYN-Pxx>: "SYN-Pxx"` for all seven; an override that existed for another pid, or for one of these pids with another token, is unchanged.
27. Run twice: `codes`, `patient_data` and `omnisyn_settings` row counts and checksums equal after the second run; no duplicate pubpid.
28. Names and values are synthetic: no patient field outside `fname, lname, pubpid, DOB, sex`, the residency column and system columns is set.

**Docker / end to end**
29. After `down -v` and `up` with env values exported in the shell, `SELECT mod_active, sql_run FROM modules WHERE mod_directory='oe-module-omnisyn'` returns `1,1`; `omnisyn_settings` has the rows of criteria 6, 7, 9 with `is_encrypted=1` on `integration_key`; `layout_options` has the DEM `citizenship` row; the fee sheet page loads with the module's script (kill switch not engaged).
30. Re-running the sidecar leaves checksums of `modules`, `omnisyn_settings`, `layout_options`, `codes`, `patient_data` equal.
31. `grep -r` of the committed files (module, docker example, README) for the exported env values finds nothing; `docker compose logs` finds the key value nowhere; the example compose file contains only bare variable names under `environment`.
32. Sidecar failing or absent does not stop the `openemr` service (service stays healthy with the sidecar's `command` set to a failing program).

**Gates:** `openemr-cmd psr12-report`, `phpstan` (no new baseline entries), `rector-dry-run`, `php-parserror`, `codespell`, `phpunit-isolated`, `unit-test`, `services-test` all green; every PHP file has the license header and `declare(strict_types=1)` (except `bin/provision.php`, which must also carry both).

## 4. File ownership

Engineer may edit (all under `M/`): `bin/provision.php`; `src/Provision/**`; `src/Settings/SettingsRules.php`; `src/Web/SettingsValidator.php` (delegation only, behaviour identical); `src/Bootstrap.php`; `src/ServiceFactory.php`; `src/BackgroundServiceSwitch.php`; `ModuleManagerListener.php`; `README.md`; `docker/**` (example compose + notes). `table.sql`, `cleanup.sql`, `version.php` only if the plan needs it (it should not; flag to orchestrator first).
Engineer must not edit: anything under `tests/**`, `docs/`, `.claude/**`, core `src/`, `library/`, `sql/`, `interface/main/**`, `docker/development-easy|production|binary|flex|release/**`, `openemr.sh`, evaluator configs (`phpstan.neon.dist`, `.phpstan/**`, `phpunit*.xml`, `rector*.php`, etc.). Engineer writes no tests (tester owns them); existing tests are not modified.
Tester may edit: `tests/Tests/Isolated/Modules/OmniSyn/**` and `tests/Tests/Services/Modules/OmniSyn/**` (new fakes under `Support/`, new tests, acceptance tests in `acceptance/` hidden from the engineer). Tester must not touch product source. Required tester edit to existing guards (see R1/R2): narrow `ModuleStaticChecksTest` so that `getenv` is allowed only in `src/Provision/ProcessEnvReader.php`, `OMNISYN_` only in `src/Provision/EnvVar.php`, and `$_GET` only in `bin/provision.php`; keep every other assertion and add the allow-list as explicit assertions (so a new reader elsewhere still fails). DB tests must back up and restore `modules`, `module_acl_sections`, `background_services`, `layout_options`, `codes`, `patient_data` rows and drop the `citizenship` column they created, in the style of `OmniSynDbTestCase`.

## 5. Test plan
- **Isolated (no DB):** `Provisioner` with `FakeEnvReader`, `InMemorySettingsStore`/`InMemorySettingsRepository` (exist in `Support/`), fake `ModuleRegistry`, `LayoutStore`, `CodeStore`, `DemoPatientStore`, `FakeClock`, `SpyLogger`: criteria 2-4, 6-15, 17-18, 23-28 (logic), run-twice equality on the fakes. `SettingsRules` table tests plus the parity test against `SettingsValidator`. Bootstrap menu test with a real `EventDispatcher` (20). Static checks (15, 21).
- **DB-backed (`tests/Tests/Services/Modules/OmniSyn`):** QueryUtils implementations against real tables: 1, 5, 16, 17, 19, 24-27; each runs the provisioner twice and compares row dumps of the touched tables. `ModuleManagerListenerTest` stays green unchanged.
- **Manual / orchestrator:** 22, 29-32 via the stack in 2.7.

## 6. Invariants at risk

| Invariant | Risk | Guard |
|---|---|---|
| Strict types, native types, no `mixed`, PHPStan 10, no baseline | new array-heavy parsing | typed DTOs/enums; PHPStan gate |
| Core must not name module classes | menu, listener, provisioner | all code stays in the module; core only dispatches events; no `use` of module classes from core |
| Constructor injection, `Request`, `OEGlobalsBag`, no superglobals | CLI entry, env | `EnvReader`, `ArgvInput`, one documented `$_GET['site']` in `bin/` (R1) |
| No direct output; QueryUtils; SQL nowdocs | CLI, new SQL | one PSR-3 record; no echo in `src`; `bin/` prints nothing |
| Schema changes via sql_upgrade only | step 3 adds a column to core `patient_data` at runtime | same DDL the core layout editor issues, existence-guarded, field id validated by the identifier regex; flagged as O1 |
| Catch must rethrow / no getMessage / report skipped clinical data | provisioner catches DB errors | specific exception types only, class name logged, skips named in the log record and report |
| Audit events for writes in a transaction | patient insert | no module-queued audit events; core insert path used outside any module transaction |
| Fail-open check behaviour | settings changes | no runtime code path changed; enabled stays default off when trio incomplete; `KillSwitchTest`, `CheckController*Test` unchanged |
| Secret handling (key never logged) | exception traces carry arguments | never log Throwable objects in provisioner; criterion 12 |
| Admin-set values never overwritten | re-run on every start | rules in 2.5, criteria 3, 8, 9, 18 |
| Existing module guards (no env at runtime) | `getenv` and `OMNISYN_` now exist in the module | narrow allow-list, not a removal (R1) |
| Clinical data writes | demo patients | only with `OMNISYN_SEED_DEMO=1`, synthetic only, existing patient never modified |
| ACL | menu link | `acl_req` admin/manage_modules; settings page still gated by `mayManage` |

## 7. Risks and open questions (user decides)

- **R1. Existing guards conflict.** `ModuleStaticChecksTest` forbids `getenv`, `OMNISYN_` literals and `$_GET` anywhere in the module. The feature needs each once. Plan: tester narrows each to a single allow-listed file. Confirm this policy change is acceptable (the README line "never reads environment variables at runtime" is reworded to "only at provisioning, never while serving requests").
- **R2. Listener on web enable** usually sees no env (php-fpm `clear_env`), so it skips quietly; the CLI/sidecar path is the real one.
- **R3. Sidecar uid.** The sidecar bypasses the image entrypoint, so `apache` may not have adopted `HOST_UID`; on hosts with uid != 1000 file ownership under `sites/` logs may mismatch. Fallback: `docker compose exec -u apache openemr php .../bin/provision.php`. To be checked in 2.7.
- **R4. Sidecar runs on `compose up`, not on a bare container restart.** Idempotent state lives in the DB volume, so only a fresh volume needs it.
- **O1.** Step 3 issues DDL on `patient_data` from module code at runtime (mirroring the layout editor) instead of through `table.sql` upgrade directives, because the field id is env-configurable. Alternative: a fixed `citizenship` column and layout row in `table.sql` via `#IfMissingColumn` / `#IfNotRow2D` (always applied on module install for everyone). Which?
- **O2.** `OMNISYN_KILL_SWITCH` only seeds an absent `enabled` row; it never turns off a running site. Should it instead force `enabled=0` on every start (contradicts "never overwrite an admin value")? Recommended: no.
- **O3.** The brief gives a citizenship only for P01 (Singaporean) and P07 (Permanent Resident). The plan gives the other five "Singaporean" so their patient check does not stop at "residency not recorded". Confirm, or name other values.
- **O4.** Demo codes carry no fee (the fee sheet price is typed by the clerk; `gross_sgd` has no OpenEMR source). Confirm no price list is wanted.
- **O5.** Defaulting `tosp_code_types` to `CPT4` makes every CPT4 code on a sheet go out as `tosp_codes`; an admin who saved it empty is respected (row present), but a never-saved site now sends them. Confirm.
- **O6.** Demo patients keep their original DOB, so ages drift as the volume ages; reseed needs a fresh volume.
