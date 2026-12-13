# Plan: OmniSyn demo users, roles and role mapping

Branch: `feat/omnisyn-demo-users` (checked out, do not switch). Module root `M` = `interface/modules/custom_modules/oe-module-omnisyn/`.
Read first: `docs/architecture/subsystems.md` (ACL section: access goes through `AclMain`, no bespoke role checks), `docs/work/omnisyn-auto-setup/plan.md` (conventions this plan extends), `M/README.md` "Provisioning from the environment". `compliance.md` is not touched. Full pipeline applies (users, password hashing, ACL).

## 1. Goal and non-goals

**Goal.** After a fresh volume comes up with `OMNISYN_SEED_DEMO=1`, the stack also holds three synthetic login users in stock OpenEMR ACL groups, with the password `demo` (or the value of `OMNISYN_DEMO_PASSWORD`), and the module's `role_map` maps the stock group titles to OmniSyn roles so that the clerk resolves to CLINIC_CLERK, the doctor and the existing admin to CLINIC_DOCTOR, and the billing user to CLINIC_CLERK. All of it idempotent, never modifying an existing user, never overwriting an admin's role-map entry, never logging or reporting the password, and impossible without the demo opt-in.

**Non-goals.** No user, password or role is ever created without `OMNISYN_SEED_DEMO=1`. No new gacl groups, ACOs or ACL rules. No change to core files, core globals (password strength, length, history, expiry stay as they are), `sql/`, or runtime check/fail-open behaviour. No modification of any existing user (including `admin`: it is neither created nor touched, only its group title is mapped). No audit events (see O4). No real names, no real credentials.

## 2. Findings from core (these drive the design)

1. **Stock ARO group titles** (`library/classes/Installer.class.php`, `add_group` calls): `Administrators`, `Clinicians`, `Physicians`, `Front Office`, `Accounting`, `Emergency Login`. So the requested titles are real. "Roles" means these existing groups; no new gacl group is needed for the role *mapping* (`role_map` is title to role).
2. **Fee sheet access is NOT granted to Front Office or Accounting.** The module gate is `AclMain::aclCheckForm('fee_sheet')`, whose registry `aco_spec` is `encounters|coding` (`sql/database.sql`). Stock ACL gives `encounters/coding` to Administrators, Physicians and Clinicians only; Front Office has none, Accounting has only `coding_a`. A clerk only in Front Office would be refused by the module before any role is looked at. Decision: each clerk-role demo user is placed in its office group **plus the stock group `Clinicians`**, which is deliberately left UNMAPPED in `role_map`. Rejected: a new gacl group/ACL for the clerk (invents access rules in core tables, hard to remove); mapping Clinicians to a role (they are not clerks). `RoleResolver` already returns CLINIC_CLERK when a user holds a mapped clerk group and any other mapping; Clinicians unmapped means no ambiguity. Flagged as O1.
3. **Core user creation path.** `AuthUtils::updatePassword(..., $create=true, ...)` (used by `interface/usergroup/usergroup_admin.php`) needs an authenticated admin session, the admin's current password, the `admin/users` ACL, and it enforces the strength/length globals. Stock `secure_password` defaults to on (`library/globals.inc.php`), so `demo` would be refused ("Password not strong enough"). It also calls `die()` on a hash failure. It cannot run from the CLI sidecar and must not be used. `UserService` has no create method.
4. **Safe approach (no global change).** Mirror exactly what `updatePassword` + `usergroup_admin.php` write, through core pieces, in module code: `users` row via `QueryUtils::sqlInsert` (`password` column `NoLongerUsed`, as core does), the hash from core `OpenEMR\Common\Auth\AuthHash::passwordHash` (honours the site's `gbl_auth_hash_algo`), `users_secure` row (`id`, `username`, `password`, `last_update_password`=NOW()), `uuid` from `UuidRegistry::getRegistryForTable('users')->createUuid()`, `facility`/`billing_facility` names from the `facility` row, a `groups` row (`name`, `user`), and ACL via `AclExtended::setUserAro` (creates the ARO object under section `users` and maps the groups). Strength rules are bypassed only because this is a system provisioning path writing a known demo value; no global setting is read or changed.
5. **Forced change at first login: none exists.** `users` and `users_secure` have no must-change flag, and `AuthUtils` has no such branch. The only time-based block is expiry: `checkPasswordNotExpired` compares `users_secure.last_update_password` + `password_expiration_days` (+ `password_grace_time`); the default is 180 days. So demo logins work on first login and keep working until that period (and grace) after creation, then are refused. Not changed; README states it (O5).
6. **`ActorRoleLookup`/`RoleResolver`** read `AclExtended::aclGetGroupTitles(username)` and `users.active=1`. A seeded user therefore needs `active=1` and ARO group membership by title; nothing else.

## 3. Design

All new code in `M/src/Provision/`, namespace `OpenEMR\Modules\OmniSyn\Provision`, `declare(strict_types=1)`, final, readonly where possible, constructor-injected, license header, interfaces plus QueryUtils/core implementations, as in the existing step classes.

- `EnvVar::DEMO_PASSWORD = 'OMNISYN_DEMO_PASSWORD'` (only file with `OMNISYN_` literals). Read through the injected `EnvReader`, and only when `SEED_DEMO` is exactly `1`. Unset or blank gives the default `demo`, a class constant in `DemoUserSeeder` (a documented known credential, see risks). The value is used exactly as `EnvReader::get` returns it.
- `Step::DemoUsers = 'demo_users'`: its own step so a failure here does not hide the existing demo-data step (`attempt()` isolates failures per step). `Provisioner::run()` calls it after `settingsAndLayout` and after the existing `Step::Demo`, only when `SEED_DEMO` is `1`. `runSettings()` (listener) never runs it.
- `PasswordHasher` (interface: `hash(string): string`) + `AuthHashPasswordHasher` (wraps `new AuthHash()`; an empty hash throws `\RuntimeException`, so the step reports Failed instead of dying). Rejected: calling `password_hash` directly (would ignore the site's configured algorithm).
- `DemoUser` (final readonly DTO): `username`, `firstName`, `lastName`, `list<string> groupTitles`, `authorized` (0/1), `calendar` (0/1). `DemoUsers` holds the fixed catalogue below as constants (usernames and titles are fixed values of this feature, not computed).
- `DemoUserStore` (interface): `exists(string $username): bool`; `isUnfinishedDemoUser(string $username): bool` (row exists, `info` equals the marker, and the user has zero ACL group titles); `defaultFacility(): ?DemoFacility` (id, name); `create(DemoUser, DemoFacility, string $passwordHash, string $marker): void`; `assignGroups(string $username, list<string> $titles): void`.
- `QueryUtilsDemoUserStore` implements it. `create` runs `users`, `users_secure` and `groups` inserts inside one `QueryUtils::inTransaction` (all or nothing, so no password row without a user), SQL in `<<<'SQL'` nowdocs, then (after commit) `UuidRegistry` uuid update is part of the insert (uuid generated before the transaction and inserted with the row). `assignGroups` calls `AclExtended::setUserAro($titles, $username, $first, '', $last)` after the commit. Facility: `SELECT id, name FROM facility WHERE inactive = 0 ORDER BY id LIMIT 1` (never hard-coded); `billing_facility_id`/`billing_facility` the same row. `groups.name` is the value the user form posts by default: read from the existing `groups` row of the `admin` user, else the literal `Default`.
- `DemoUserSeeder::seed(): ProvisionReport` per user in catalogue order:
  1. `exists(username)` and not `isUnfinishedDemoUser`: `AlreadyPresent`, nothing written.
  2. `isUnfinishedDemoUser` (a demo-marked row left by a crash between commit and ACL assignment): only `assignGroups`; `Applied`. This is the only case in which an existing user is touched, and only a user this feature created (marker in `users.info`) that has no groups at all.
  3. Otherwise: every group title must exist (injected `\Closure` of known titles, same as `SettingsApplier`); if any is missing or no facility exists: `Skipped` (named `user.<username>`), nothing written (never a user without its groups). Else hash, `create`, `assignGroups`, `Applied`.
  The password is hashed once per run (lazily, only when a user must be created) and never held in a report, log or exception message.
- `DemoRoleMapMerger::merge(): Outcome` (report name `role_map`): loads the stored `role_map` via `SettingsRepositoryInterface::load()`, adds each demo mapping (table below) **only where that group title has no entry and the group exists**, keeps every other entry byte-for-byte, writes via `SettingsRepository::save([KEY_ROLE_MAP => json])` only if something was added. Decision: merge in add-missing-only mode even when the `role_map` row exists (it differs from the "absent only" rule of `SettingsApplier` because the demo opt-in is an explicit request and the stored map cannot express "none"), and never overwrite an admin's entry for the same title, even when it conflicts. Runs before the users step so the env `OMNISYN_ROLE_MAP` (step 2) wins first. Existing entries are reported `AlreadyPresent` per title (`role_map.<title>`), added ones `Applied`.
- `ServiceFactory::provisioner()`: wire the new objects (known titles closure shared with `SettingsApplier`). `Provisioner` gets the two new collaborators in its constructor (existing callers: `ServiceFactory` only; tests construct it, the tester updates them).
- Compose/README: add the bare name `OMNISYN_DEMO_PASSWORD` to `docker/docker-compose.yml` and `docker/compose.provision.example.yml` environment lists.

### Demo catalogue (fixed by this plan)

| Username | Name | ACL groups (titles from Installer) | Role via role_map | authorized | calendar |
|---|---|---|---|---|---|
| `demo_clerk` | Demo Clerk | Front Office, Clinicians | Front Office = CLINIC_CLERK | 0 | 0 |
| `demo_doctor` | Demo Doctor | Physicians | Physicians = CLINIC_DOCTOR | 1 | 1 |
| `demo_billing` | Demo Billing | Accounting, Clinicians | Accounting = CLINIC_CLERK | 0 | 0 |
| `admin` (exists, untouched) | | Administrators | Administrators = CLINIC_DOCTOR | | |

Common columns: `active`=1, `see_auth`=1 (table default, set explicitly), `facility_id`/`facility` from the default facility query, `info` = marker text "OmniSyn demo user", no NPI/license/email. Demo mappings added to `role_map`: `Front Office`, `Physicians`, `Accounting`, `Administrators` only; `Clinicians` is never added.

### Idempotency rules
Identity = `users.username`. Existing user: no column, password, group, active flag or facility touched (sole exception: step 2 above). A run never removes a group or a mapping. Re-run creates nothing and writes nothing (no `settings` save when nothing was added). Changing `OMNISYN_DEMO_PASSWORD` later does not change an existing user's password.

### Logging
Still exactly one record per run (existing `Provisioner::finish`). New labels are names only: `demo_users.user.<username>`, `demo_users.role_map`, `demo_users.role_map.<title>`. Never the password, hash, or an exception object (class name only, existing `attempt()`). `attempt()` catch list already covers DBAL, `RuntimeException`, `CryptoGenException`, `Random\RandomException`; no `\Throwable` catch is added.

## 4. Acceptance criteria

Setup of every DB-backed criterion: stock OpenEMR test database (stock ARO groups and the first active facility), module tables present, a fake `EnvReader` unless the CLI is stated. "Run twice" = run, snapshot the listed tables, run again, snapshots equal.

**Gating**
1. `OMNISYN_SEED_DEMO` unset, `0`, `true` or empty, with `OMNISYN_DEMO_PASSWORD` set: after `run()` there is no row in `users` or `users_secure` for `demo_clerk`, `demo_doctor`, `demo_billing`, no `gacl_aro` object for them, and `role_map` has no demo entry. `runSettings()` never creates them either.
2. `OMNISYN_SEED_DEMO=1` and no `OMNISYN_DEMO_PASSWORD`: all three users exist (criteria below hold with password `demo`).

**Users, per user** (`demo_clerk`, `demo_doctor`, `demo_billing`)
3. `users` has exactly one row per username with `active=1`, `see_auth=1`, `facility_id` equal to `SELECT id FROM facility WHERE inactive=0 ORDER BY id LIMIT 1`, `facility` equal to that row's `name`, `uuid` not null and 16 bytes, `info` equal to the marker, `password` not `demo`. `demo_doctor.authorized=1`; the other two `authorized=0`.
4. `users_secure` has one row with the same `id` and `username`, `last_update_password` not null, `password` non-empty and different from the plaintext; `AuthHash::passwordVerify` (core) of the effective password (`demo`, or the override) against it is true, and of `wrong` false. The stored hash passes `AuthHash::hashValid`.
5. The plaintext password appears in no column of `users`, `users_secure`, `groups`, `omnisyn_settings`, `log`, in no PSR-3 record or context of any `run()` (success, forced DB failure, skipped), in no `ProvisionReport` label, and not in stdout/stderr of `php bin/provision.php`.
6. `AclExtended::aclGetGroupTitles` returns exactly: `demo_clerk` = [Clinicians, Front Office]; `demo_doctor` = [Physicians]; `demo_billing` = [Accounting, Clinicians] (sorted by core).
7. `OMNISYN_DEMO_PASSWORD=Other1!pw` with demo on a fresh DB: password verify passes for `Other1!pw` and fails for `demo`. Unset and blank (spaces only) both give `demo`.
8. Core password globals are not read or changed: `secure_password`, `gbl_minimum_password_length`, `password_history`, `password_expiration_days` rows in `globals` are identical before and after.

**Role mapping**
9. On a store with no `role_map` row: afterwards `role_map` equals `{"Front Office":"CLINIC_CLERK","Physicians":"CLINIC_DOCTOR","Accounting":"CLINIC_CLERK","Administrators":"CLINIC_DOCTOR"}` (key order irrelevant) and has no `Clinicians` key.
10. With the module's real `RoleResolver` + `AclGroupTitleProvider` + the stored `role_map` (through `ActingUserResolver` and `ActorRoleLookup`): `demo_clerk` resolves to CLINIC_CLERK, `demo_doctor` to CLINIC_DOCTOR, `demo_billing` to CLINIC_CLERK, `admin` to CLINIC_DOCTOR. `ActorRoleLookup::currentRole(<id>)` returns the same for each id, and null after `users.active` is set to 0 for that user.
11. Merge: stored `role_map` `{"Physicians":"CLINIC_CLERK","Custom":"CLINIC_DOCTOR"}` before the run: afterwards `Physicians` is still `CLINIC_CLERK`, `Custom` unchanged, and the three other demo titles added. With env `OMNISYN_ROLE_MAP` setting a map on an absent row, that env map is stored first and demo titles are added only where missing. A stored map already holding all four demo titles is not written (no `omnisyn_settings` row changes, `last_update` unchanged).
12. A stored mapping that names a group title that does not exist in the ACL (pre-stored by the test) is left untouched.

**Fee sheet and module access**
13. For each demo user, `AclMain::aclCheckForm('fee_sheet', <username>)` is true (so `OpenEmrAccessGate::mayCheck` allows). `AclMain::aclCheckCore('admin','manage_modules','<username>')` is false for the three demo users (only the admin manages the module).
14. With a fake HTTP client and the module's `CheckController` / `ActingUserResolver` wired with the real role lookup, a check request from the `demo_clerk` session and from the `demo_doctor` session is not refused locally for a missing role (the client receives a call carrying the role CLINIC_CLERK / CLINIC_DOCTOR respectively). The Test connection controller for the `admin` session (Administrators mapped) sends its request instead of the "map your ACL group first" refusal.

**Idempotency**
15. Run twice: `users`, `users_secure`, `groups`, `gacl_aro`, `gacl_groups_aro_map`, `uuid_registry`, `omnisyn_settings` have equal row counts and checksums after the second run; no duplicate username.
16. Pre-create a user `demo_clerk` by hand (different password hash, `active=0`, other group `Accounting`, any `info`): after the run its `users`, `users_secure` and group membership are unchanged byte-for-byte and the report says `AlreadyPresent` for it; the other two are still created. Same for `admin`: not in the report as created, row unchanged.
17. Interrupted run: a `demo_clerk` row with the marker in `info` and no ACL object (created by the test): the run assigns exactly the catalogue groups and changes nothing else; the same row without the marker is left alone; the same marked row that already has any group is left alone.
18. If a catalogue group title is missing from the ACL (test removes a gacl group copy or uses a fake `knownGroups` without it): that user is `Skipped`, no `users` or `users_secure` row is created for it, the others are created, exit code 0. If no active facility exists: all three `Skipped`, nothing written, exit 0.
19. Forced failure inside `create` (the fake store throws `\RuntimeException` after the `users` insert, and, DB-backed, a failing `users_secure` insert): no `users` row remains for that username (transaction rolled back), the report lists it `Failed` with the exception class name only, the next user is still attempted, exit code 1.

**Report and logging**
20. Exactly one log record per `run()`; its context contains names (`demo_users.user.demo_clerk`, `demo_users.role_map`) and never the password, hash, username-password pair or a Throwable object.
21. Static guards (tester updates `ModuleStaticChecksTest` expectations): `OMNISYN_` literals still only in `src/Provision/EnvVar.php` (now including `OMNISYN_DEMO_PASSWORD`); `getenv` only in `ProcessEnvReader`; `$_GET` only in `bin/provision.php`; no `$_GET/$_POST/$_REQUEST/$_ENV/$GLOBALS/filter_input` in `M/src`; the README names `OMNISYN_DEMO_PASSWORD` and contains the warning text below; both compose files list `OMNISYN_DEMO_PASSWORD` as a bare name with no `=`/value; `Bootstrap` and `ServiceFactory::settings()` still never reference `EnvReader`; no module file other than the new store implementation calls `AuthHash`, `AclExtended::setUserAro` or inserts into `users`/`users_secure`.
22. README: a section headed with the word WARNING states, in this order: the demo users and the default password `demo` exist only with `OMNISYN_SEED_DEMO=1`; `demo` is a publicly known credential; never use on a stack that holds real data or is reachable from an untrusted network; `OMNISYN_DEMO_PASSWORD` overrides it; accounts are never changed on re-run; demo logins stop working after the site's password expiry (`password_expiration_days`, grace included); the clerk and billing users also hold the `Clinicians` group so that the fee sheet opens; list of usernames and groups. `docker/docker-compose.yml` header comment repeats the warning in one sentence.

**Docker end to end** (orchestrator, throwaway worktree stack as in the auto-setup plan 2.7; project name and ports from `openemr-cmd worktree list`)
23. `docker compose -f M/docker/docker-compose.yml -p <project> down -v`, then `OMNISYN_SEED_DEMO=1 ... up --detach` and `docker compose wait omnisyn-provision` exits 0. The SQL checks of criteria 3, 4 (hash non-plaintext), 6 and 9 hold in the live database.
24. HTTP login for each user (form fields taken from `interface/login/login.php`; `curl -c jar`, `-L`): `demo_clerk`/`demo`, `demo_doctor`/`demo`, `demo_billing`/`demo` and `admin`/`pass` each reach the main screen (HTTP 200 on `interface/main/tabs/main.php` with the session cookie, and no "Invalid username or password" text); `demo_clerk` with `wrong` is refused. With `OMNISYN_DEMO_PASSWORD=<other value>` on a fresh volume the login works with the other value and not with `demo`.
25. Logged in as `demo_clerk` and `demo_doctor`: the module's fee-sheet check endpoint is reachable and returns the module's normal JSON (not a 403/denied page); settings page `public/settings.php` is denied for them and returns 200 for `admin`. As `admin`, Test connection returns the module's connection result for the configured (dummy) URL, not the "map your ACL group" refusal.
26. Re-run `docker compose run --rm omnisyn-provision`: checksums of `users`, `users_secure`, `groups`, `gacl_aro`, `gacl_groups_aro_map`, `omnisyn_settings` equal; `docker compose logs` contains neither `demo` as a password value nor any hash (the word "demo" in user names is expected, so the check is for the override value used in step 24 and for `$2y$`).
27. Without `OMNISYN_SEED_DEMO` on a fresh volume: no `demo_*` users, no demo role-map entries, login as `demo_clerk` refused.

**Gates:** `psr12-report`, `phpstan` (no new baseline entries), `rector-dry-run`, `php-parserror`, `codespell`, `phpunit-isolated`, `unit-test`, `services-test`, `lint:js` not needed (no JS). Every new PHP file has the license header and `declare(strict_types=1)`.

## 5. File ownership

Engineer may edit: under `M/`: `src/Provision/**` (new: `DemoUser`, `DemoUsers`, `DemoUserSeeder`, `DemoRoleMapMerger`, `DemoUserStore`, `QueryUtilsDemoUserStore`, `PasswordHasher`, `AuthHashPasswordHasher`, `DemoFacility`; edited: `EnvVar`, `Step`, `Provisioner`), `src/ServiceFactory.php`, `README.md`, `docker/docker-compose.yml`, `docker/compose.provision.example.yml`. Not `table.sql`, `cleanup.sql`, `version.php` (no schema change).
Engineer must not edit: any test, fixture or `acceptance/`; `docs/**`; `.claude/**`; core `src/`, `library/`, `sql/`, `interface/` outside `M/`; evaluator configs (`phpstan*`, `.phpstan/**`, `phpunit*.xml`, `rector*.php`, `phpcs.xml.dist`, `.github/**`, etc.). The engineer must not read `acceptance/`.
Tester may edit: `tests/Tests/Isolated/Modules/OmniSyn/**` (fakes under `Support/`: `FakeDemoUserStore`, `FakePasswordHasher`, a recording logger already exists; new `DemoUserSeederTest`, `DemoRoleMapMergerTest`, updates to `ProvisionerTest`/`ModuleStaticChecksTest` expectations for the new step, env var, compose names and README text) and `tests/Tests/Services/Modules/OmniSyn/**` (DB-backed, plus hidden `acceptance/`). Tester must not touch product source. DB tests must back up and restore `users`, `users_secure`, `groups`, `uuid_registry`, `gacl_aro`, `gacl_groups_aro_map`, `omnisyn_settings`, delete the demo ARO objects they created, in the style of `OmniSynDbTestCase`.

## 6. Test plan
- **Isolated (fakes):** criteria 1, 2, 7 (hash via fake), 9, 11, 12, 15 to 21 logic; `DemoUserSeeder` with `FakeDemoUserStore`, `FakePasswordHasher` (records that the plaintext reached the hasher once and nowhere else), `FakeEnvReader`, `SpyLogger`; static guards (21, 22); both compose files.
- **DB-backed (`tests/Tests/Services/Modules/OmniSyn`, default suite):** criteria 3 to 6, 8, 10, 13, 14, 15 to 19 with the real `QueryUtilsDemoUserStore`, real `AuthHash`, real `AclExtended`, real `RoleResolver`; each scenario that mutates runs twice and diffs the listed tables.
- **Manual / orchestrator:** 23 to 27 on the docker stack; the single-file compose must be used, with `OMNISYN_*` exported in the shell only.

## 7. Invariants at risk

| Invariant | Risk | Guard |
|---|---|---|
| ACL / authentication | creating logins and group membership | only behind `SEED_DEMO=1` (criteria 1, 27); core `AclExtended::setUserAro` and `AuthHash` used, no raw gacl SQL; existing users never modified (16); no new ACL rows; clerks get no admin rights (13) |
| Encryption / secrets | hash and plaintext handling | core `AuthHash` only; plaintext never stored, logged, reported (4, 5, 20); no exception object logged; hasher failure becomes a failed step, never `die()` |
| Clinical/user data skipped must be reported | a user skipped for a missing group/facility | named `Skipped` in report and the single log record (18) |
| Audit events in a transaction | user create is a write | the module queues no audit event; DB writes use one transaction, ACL after commit (O4) |
| Constructor injection, no superglobals, no `getenv` outside `ProcessEnvReader`, `OMNISYN_` only in `EnvVar` | new env var | via `EnvReader`/`EnvVar` (21) |
| Catch must rethrow / no `getMessage` to users | store failures | existing `attempt()` specific types, class name only |
| Core must not name module classes | none | all code in `M/`; core untouched |
| Schema only via sql_upgrade | none | no DDL; only inserts into existing tables |
| Admin-set values never overwritten | role map merge | add-missing-only, conflicts kept (11) |
| Strict types, PHPStan 10, no baseline | array-heavy DTOs | typed DTOs, PHPStan gate |

## 8. Risks and open questions (user decides; recommended answer first)

- **R1. Known default credential.** `demo` is guessable. Guards: only with `SEED_DEMO=1`, README WARNING and compose header, `OMNISYN_DEMO_PASSWORD` override, passwords hashed with the site's algorithm, never logged. The stack is a PoC stack already using `admin`/`pass`; it must not hold real data.
- **R2. Password rules bypassed.** Creating users outside `AuthUtils::updatePassword` skips the strength, length and history checks and its audit event, on purpose; nothing global is altered.
- **R3. Expiry.** Demo logins expire per `password_expiration_days` (stock 180) plus grace after creation; there is no force-change-at-first-login flag in core, so nothing blocks the first demo login.
- **O1.** Clerk and billing users also join stock `Clinicians` so the fee sheet opens (stock Front Office/Accounting lack `encounters/coding`). Recommended: yes. Alternative: a new dedicated gacl group with only `encounters/coding` (more invented ACL, more cleanup).
- **O2.** Role-map merge adds missing demo titles even when a `role_map` row exists. Recommended: yes, add-missing-only. Alternative: only when the row is absent (then a pre-configured site gets demo users with no role).
- **O3.** `demo_doctor` gets `calendar=1`. Recommended: yes (shows in the calendar, harmless); engineer may drop it if it complicates anything.
- **O4.** No audit event for the three user creations (consistent with the existing provisioning steps). Recommended: none now; if wanted, queue one core event per created user after commit, never failing the run.
- **O5.** Leave password expiry untouched (document it) rather than setting `last_update_password` far in the future. Recommended: leave.
- **O6.** Marker `users.info` = "OmniSyn demo user" enables the interrupted-run repair and lets admins spot demo accounts. Recommended: keep; alternative is a strict "never touch an existing user" with no repair.
