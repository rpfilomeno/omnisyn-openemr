# omnisyn-deploy-fixes-followup: close the open items from PR #11's final review

Branch `rpfilomeno/fix-omnisyn-clerk-passthrough` (PR #11, draft). Parent plan: `docs/work/omnisyn-deploy-fixes/plan.md`.

## 1. Goal and non-goals

Goal: finish the small items the critic left open on PR #11. Make the ACL DB test prove that membership of the OmniSyn Fee Sheet group does not grant acct/bill write. Make its teardown always restore the gacl tables. Make table snapshot comparisons independent of row order. Make the README and compose comment state what acct/bill really opens, including the ub04 POST actions. Get the never-executed DB-backed OmniSyn tests actually run and green.

Non-goals: core files (`src/`, `library/`, `interface/` outside the module), redeploy, key rotation, any change to the ACL design (group `OmniSyn Fee Sheet`, one ACL, ACO acct/bill, return value `view`), any schema change, any change to the existing tests' behaviour.

## 2. Design

Findings from re-reading `git diff 1507f62d88 HEAD`:

- **Wrong call shape in the brief (important).** `AclMain::aclCheckCore($section, $value, $user = '', $return_value = '')` takes four parameters. The call `aclCheckCore('acct','bill',$username,'','write')` passes `write` as a fifth argument, which PHP silently ignores. It would behave as a plain acct/bill check and return true for a member, so the negative assertion would fail or, if inverted, prove nothing. The correct call is `aclCheckCore('acct', 'bill', $username, 'write')`. This matches core's own `ub04_dispose.php:52`, which calls `aclCheckCore('acct','bill','','write')`. The ACL carries return value `view`, so `write` must be false.
- **Item 1a (tester).** In `aMemberAddedThroughTheRealPathPassesAcctBillAndNothingWider`, add `assertFalse(AclMain::aclCheckCore('acct', 'bill', $username, 'write'))` after the existing positive assertion. Keep the positive assertion `aclCheckCore('acct','bill',$username)` true, which is how both fee-sheet endpoints call it.
- **Item 1b (tester).** `tearDown()` runs the `groups` delete and `removeFixtureUsers()` unguarded. Wrap them in `try { ... } finally { <gacl snapshot restore>; $this->aclBackup = []; }` so the restore always runs and the original exception still surfaces. Do not swallow exceptions (invariant: a catch must rethrow). `parent::tearDown()` still runs last, and a throw from the restore must not skip it, so put it in an outer `finally`.
- **Item 1c (tester).** `OmniSynDbTestCase::backupTable()` does `SELECT *` with no `ORDER BY`. It is a shared base class: 12 test classes extend it directly or via `ProvisionDbTestCase` and `DemoResetDbTestCase`, and four of them compare `backupTable() !== snapshot`. It is tester-owned (`tests/**`), not engineer territory. Editing the existing method's output is NOT safe. Do not change `backupTable()`; add a new `protected static function sameRows(array $a, array $b): bool` to the base class. It must be additive and must compare the two lists as multisets. For example, sort each list by `json_encode` of the row (using `JSON_THROW_ON_ERROR`) and then compare. Use it only in `DemoAccessGroupAclDbTest` (teardown comparison and the idempotency before/after comparison at the second-call assertion). Other classes keep their current behaviour. Restore order is irrelevant to correctness, so `restoreTable()` stays unchanged. Rejected: `ORDER BY 1` (ties on composite-key map tables are still nondeterministic, and it changes shared behaviour); rewriting every caller (out of scope).
- **Item 2 (engineer, README and compose).** Verified by reading the code:
  - `interface/billing/ub04_form.php:39` gates the page on `aclCheckCore('acct','bill')`. This is the view level, so acct/bill opens the form.
  - `ub04_form.php:42` calls `ub04_dispose()`.
  - `ub04_dispose.php:48-54` requires `aclCheckCore('acct','bill','','write')` for every POST `handler` action (edit_save and the others), so the group's `view` ACL cannot perform them.

  In module `README.md` (the long line near line 76 that already says `front_payment.php`) and in the `docker/docker-compose.yml` comment (line 21), add that `ub04_form.php` opens with acct/bill but its POST actions (`ub04_dispose.php`) need write, which the group lacks. Keep the two texts consistent with each other and with `AclDemoAccessGroupStore::ACL_NOTE`. Prose only: no code edit, no wording that claims the group can do more or less than the code shows.
- **Item 4, other findings.**
  - Re-read `AclDemoAccessGroupStore`, `DemoAccessGrant`, `QueryUtilsDemoUserStore::addGroups`/`assignGroups`, and `table.sql`.
  - Nothing violates AGENTS.md invariants: strict types, native types, constructor injection, no superglobals, only `\RuntimeException`/DBAL/crypto exceptions caught and none can mask an `\Error`, `QueryUtils` with nowdoc SQL, no `AFTER`, no schema DDL change.
  - `setUserAro` rewrites the user's ARO display name to "first last" from the `DemoUser` passed in (`AclExtended::setUserAro`, `edit_object`). `DemoAccessGrant::repair` only passes the catalogue user and only when `stateOf()` is `Demo`, so this is harmless. It is covered by the existing test `addingTheGroupKeepsTheStockGroupsTheUserAlreadyHad`.
  - `table.sql`: the bare `UPDATE ... WHERE name='OmniSynOutbox' AND function <> '...'` is valid for `SQLUpgradeService` (the existing INSERT uses the same `\\` escaping) and idempotent. The `lock_expires_at` column used by `TableSqlOutboxRepairTest` exists (`sql/database.sql:200`).
  - So there are NO engineer product-code items unless item 3 reveals one.

## 3. Acceptance criteria

1. In `DemoAccessGroupAclDbTest`, for a user added to the OmniSyn Fee Sheet group through `QueryUtilsDemoUserStore::addGroups`, `AclMain::aclCheckCore('acct','bill',$username,'write')` is false while `aclCheckCore('acct','bill',$username)` is true.
2. If the `groups` delete or `removeFixtureUsers()` in teardown throws, the gacl tables in `TOUCHED` still end up row-for-row equal (as a set) to their pre-test content. Checked by reading that the restore sits in a `finally`, and by the run in criterion 6 leaving the dev DB's gacl tables unchanged.
3. `phpunit` on `DemoAccessGroupAclDbTest` does not fail or flake because of `SELECT *` row order. The comparison used there is order-insensitive: reordering the rows of one side leaves it true, and changing a row, adding one or removing one makes it false.
4. `backupTable()`'s return value and every other test class's behaviour are unchanged: `git diff` on `OmniSynDbTestCase.php` only adds a method, and no other existing test file changes.
5. README and `docker/docker-compose.yml` state that `ub04_form.php` opens with acct/bill and that its POST actions (`ub04_dispose.php`) need acct/bill write, which the OmniSyn Fee Sheet group does not have. `grep -n 'ub04' README.md docker/docker-compose.yml` under the module returns a hit in each, and the two statements do not contradict each other. `npm run check:lane` shows no product PHP changed for this item.
6. The orchestrator runs the DB-backed OmniSyn tests against a throwaway OpenEMR + MariaDB stack and reports the raw output.
   - Scope: `tests/Tests/Services/Modules/OmniSyn/` as a whole. That includes `DemoAccessGroupAclDbTest`, `TableSqlOutboxRepairTest`, the edited `TableSqlTest` assertion, and every existing OmniSyn DB test, e.g. `vendor/bin/phpunit --group omnisyn-db`. Also run the isolated OmniSyn suite via `openemr-cmd phpunit-isolated`.
   - Pass condition: exit code 0, zero failures or errors, and no OmniSyn DB test skipped or marked incomplete.
   - Any failure is routed by cause. A product bug goes to the engineer with the failing assertion and output. A test bug goes to the tester. The orchestrator does not edit either. Then re-run. A failure that is neither is reported as an open blocker.
   - After the run, the stack's gacl, `background_services`, `users`, `groups` and omnisyn tables must be unchanged compared with before the run, or the leak is reported.
7. Gates from AGENTS.md pass: psr12, phpstan with no new baseline entries, rector dry-run, php-parserror, codespell, isolated tests. `npm run check:lane -- --role engineer|tester` is clean for each role against its base.

## 4. File ownership

- Engineer (prose only): `interface/modules/custom_modules/oe-module-omnisyn/README.md`, `interface/modules/custom_modules/oe-module-omnisyn/docker/docker-compose.yml`. It may touch module product source (`interface/modules/custom_modules/oe-module-omnisyn/src/**`, `table.sql`) only if item 3 produces a product failure routed to it. It may not touch tests or evaluator configs.
- Tester: `tests/Tests/Services/Modules/OmniSyn/DemoAccessGroupAclDbTest.php`, `tests/Tests/Services/Modules/OmniSyn/OmniSynDbTestCase.php` (additive `sameRows` only), and any other file under `tests/**` needed to fix a test bug found in item 3. It may not touch product source.
- Both: no docker, no git writes, no branch switching, no `phpunit*.xml`, `.phpstan/**`, `.github/**`, `AGENTS.md`, `CLAUDE.md`, `.claude/**`. The engineer and tester sub-agents do NOT run docker or the DB suites. Only the orchestrator runs the throwaway stack (isolated resources) and reports raw output. Sub-agents may run `php -l` and the isolated suite.

## 5. Invariants at risk

- Tests are the evaluator (workflow rule 7): the tester edits the shared base class only additively, and the lane check flags any modified or deleted existing test or assertion. Guarded by criteria 4 and 7.
- Net assertions must not drop and no skip or suppression markers may be added: criterion 7 (lane check).
- "A catch must rethrow / no swallowed `\Throwable`": the `try/finally` introduces no catch. Guarded by review.
- Compliance and ACL: no ACL behaviour changes. The only ACL-adjacent change is a negative assertion and prose. The README text must not overstate or understate the footprint: criterion 5.
- Strict types, native types, `declare(strict_types=1)` on any new file. No new file is expected.

## 6. Risks and open questions

- The brief's five-argument `aclCheckCore` form is a silent no-op for its fifth argument. The plan uses the four-argument form. If the user really wants a different return-value check (e.g. `wsome`), that is their call.
- The DB tests have never run. Expect environment-sensitive failures, for example whether `gacl_*_seq` tables exist and are writable, `background_services` rows differing, and uuid registry state. Item 3 routes each by cause. Whether PR #11 can leave draft depends on the critic's score and criterion 6.
- `sameRows` compares through JSON. Float or binary columns in the gacl tables are not expected. The tester should say so if encountered rather than weakening the comparison.
- Open question for the user: none blocking.

Commit type: `test(omnisyn)` for the tester change and `docs(omnisyn)` for README/compose (or a single `fix(omnisyn)` if item 3 forces product changes). No breaking change: no public signature changes, no schema change, so no `v_database` bump.
