# Plan: omnisyn-require-gross (do not call OmniSyn without a gross amount)

Branch: `fix/omnisyn-require-gross` (base `master`). Module: `interface/modules/custom_modules/oe-module-omnisyn/`. Tracking issue: rpfilomeno/omnisyn-openemr#46. Synthetic data only.

## 1. Goal and non-goals

**Goal.** OmniSyn (omnisyn-poc PRs #40 and #42) now answers a validate request that has no `gross_sgd` with HTTP 400 `{"error":"gross_sgd is required for this claim type","code":"VALIDATION","missing":["gross_sgd"]}` on every claim type that prices from a gross. The module today sends `gross_sgd` only when the clerk typed one (`CheckController::grossInput`, "exactly as entered or not at all"), so a blank gross would become a 400 at the counter, which the client currently turns into "OmniSyn: not checked, Contract fault, contact an administrator" plus a queued CHECK_SKIPPED event. Decision by the user (final): when the clerk leaves the gross blank on a claim type that needs one, the module does NOT call OmniSyn. The OmniSyn panel shows an inline "Enter the gross amount" message and the clerk fixes it. An explicit `0` stays valid and is sent. As defence in depth, a 400 that still arrives for a missing gross shows the same clerk-fixable message and is not treated as an outage.

**Non-goals.** Any change to OmniSyn. Computing, defaulting or summing a gross (the module never invents the number; the locked saved-sheet gross stays as it is). Changing the "only BLOCKED blocks" rule. A "Save without checking" override (OQ-1). Changing print/estimate flow (it does not call validate; confirm by grep, see 2.6). Touching core files outside the module.

## 2. Design

### 2.1 Which claim types need a gross (verified in omnisyn-poc `packages/engine/src/validate.ts` and `no-gross.ts`)
`requireGross` runs on every routing branch except oncology: statutory override (`accident_flag=WORKPLACE` and claim type not WORK_INJURY), CDMP scheme with `cdmp_chronicity`, WORK_INJURY, SOC_OUTPATIENT/SOC, ACUTE_GP, PERSONAL_ACCIDENT, COB, PRE_POST, and the default day-surgery/inpatient path. The oncology branch (`claim_type === "ONCOLOGY"` or `scheme === "CDL"`) prices from `line_items` and is exempt. **A blank claim type is not exempt**: it falls to the day-surgery path (or S18/statutory override), which needs a gross. Note the engine checks the statutory override and CDMP+chronicity before oncology, so ONCOLOGY together with `accident_flag=WORKPLACE` or `scheme=CDMP`+`cdmp_chronicity` still needs a gross. Gross is also dropped by the mapper when it is malformed or above `FeeSheetMapper::MAX_GROSS`, so "blank" must be judged on the mapped body, not only on the raw field.

### 2.2 Server (the authority): `src/Web/CheckController.php` plus one small new class
- New final readonly class (suggested `Mapping/GrossRequirement`, name is the engineer's call) with one pure method taking the mapped body array and returning whether a gross is required: not required only when (`claim_type === 'ONCOLOGY'` or `scheme === 'CDL'`) and `accident_flag !== 'WORKPLACE'` and not (`scheme === 'CDMP'` and `cdmp_chronicity` present). Required otherwise, including blank claim type. The exempt claim type and scheme literals are exposed as class constants so the template/JS take them from there (no second copy).
- In `handle()`: move `$this->mapper->map($snapshot)` (pure, no I/O) to before `$this->patients->ensure(...)`, then if the rule says required and `gross_sgd` is absent from `$mapped->body`, return at once a local presenter state (new `ResultPresenter::STATE_NEEDS_GROSS = 'needs_gross'`) via `presenter->local(...)`. This happens before the patient PUT, before `client->validate`, before the circuit breaker, and without `outbox->record` (no check attempted, no CHECK_SKIPPED), and without `remember()`. Order relative to existing gates is unchanged: guard, configured, role (`unavailable`), snapshot (`setup`) all come first.
- Cause wording: blank gross shows "Enter the gross amount". A typed gross that the module drops (non-numeric, negative, above the maximum) already adds `NOTE_PASSTHROUGH_DROPPED`; keep that note under the same message so the clerk sees why (OQ-3 on a dedicated wording).
- Blank test is string-based (`trim() === ''`), never PHP/JS truthiness: `0`, `0.0`, `0.00` are a supplied gross and are sent.
- Wire: JSON `{state:'needs_gross', blocks:false, needs_confirm:false, needs_input:true, html}`; html from `badge.html.twig` new branch (`data-omnisyn-state="needs_gross"`, text `{{ 'Enter the gross amount'|xlt }}`, `role="alert"` or the existing `aria-live` area). `PresentedResult`/`toArray` gains `needs_input` (default false for every other state).

### 2.3 Saved-sheet locked gross
Toolbar renders the gross `readonly` only when `saved.gross` is not null (`toolbar.html.twig:28`). A saved sheet with a missing or malformed fee gives `saved.gross === null` (`SavedSheetPanel`), so the field is editable and blank: the clerk can type the amount and the new message applies. When the locked gross is non-null it is always a supplied number (a sum of `0` is sent as `0`), so no message. No change to `SavedSheetPanel`. The README stale-lock limitation is unchanged.

### 2.4 Panel JS (no round trip): `public/js/omnisyn-fee-sheet.js`
- Toolbar gets `data-gross-exempt-claim-types` and `data-gross-exempt-scheme` attributes rendered from the server constants and `data-msg-need-gross="{{ 'Enter the gross amount'|xla }}"` (same pattern as the existing `data-msg-*`, so i18n stays in Twig).
- Before `post('check.php', ...)` in the Check button handler and in `onSaveClick`, a local pre-check: gross input value `trim() === ''` AND claim type not in the exempt list AND the `scheme` pass-through field not `CDL` -> render the message into `#omnisyn-status` (`renderNeedsGross`, built with `textContent`, no innerHTML), set `aria-invalid="true"` on the gross input, focus it, do not post, do not submit. Clear `aria-invalid` on input. The JS is only ever **more permissive** than the server (it ignores accident flag/CDMP), so the server stays the authority; a server `needs_gross` response renders the same way.
- Save handling: a local or server `needs_gross` result holds the Save exactly like BLOCKED does (no `proceed`, no `pendingButton`, no Continue button), but with no blocking dialog or blocking treatment. The clerk presses Save again after entering the amount. This is deliberately not fail-open: nothing went wrong in OmniSyn, so a silent skip would let an unchecked claim through. The scenario-busy, `inactive` and `!ready` branches are unchanged (they already show "not checked").
- No sessionStorage "not checked" marker is stored for `needs_gross` (it is not a skip).

### 2.5 Defence in depth for a 400 that still arrives: `src/Client/`
- `OmniSynClient::execute` (lines 185-187): for status 400 whose JSON body has `code === 'VALIDATION'` and a `missing` list containing `gross_sgd`, return a new `CheckOutcome` implementation (suggested `Client/Dto/NeedsInput`, carrying the field name) instead of `Skipped(SchemaMismatch, contractFault)`. It must not trip or count against the circuit breaker (it already calls `recordReachable()` for 400), must be logged by the request logger with the status and no body, and must not be queued: `CheckController` only calls `outbox->record` for `Skipped`, so the new type is naturally excluded; keep it that way. Any other 400 stays exactly as today (Skipped, SchemaMismatch, contract fault). Body parsing reuses the decoder's JSON parse; a body that is not JSON falls back to today's behaviour; never throw.
- `ResultPresenter::present()` maps `NeedsInput` to the same `needs_gross` presentation as 2.2. The server text is not echoed raw: the known case shows the localised message (OQ-2 on echoing server text for other 400s). Never a priced result, never a crash.
- `OmniSynClientInterface::validate` return type stays the `CheckOutcome` union; callers that `match` on outcome types must be updated (grep `CheckOutcome`: `Checked`, `Skipped`, `OmniSynClient`, `OmniSynClientInterface`, `ResultPresenter`).

### 2.6 Other call sites
Only `CheckController` calls `validate` (grep `->validate(`). Print/estimate (`PrintController`) reads an existing claim and is untouched. The outbox retry replays a stored CHECK_SKIPPED event, not validate. The 48 demo scenarios (`data/demo_scenarios.json`, `src/Demo/*`) must each yield a non-blank gross or an exempt claim type once their panel values are filled; any scenario that does not is a data bug to fix in the data (the gross source is the scenario's `fee`/`gross` field, never computed in the module). The engineer checks this against the existing scenario data tests; no gross is hard-coded in code.

### 2.7 Docs
`README.md` (toolbar/pass-through section near line 16 and the saved-sheet section near line 235), `docs/MAPPING.md` line 14 (`gross_sgd` row: no longer "Optional": required for every claim type except ONCOLOGY/scheme CDL, sent as typed, never computed, `0` valid, the module does not call OmniSyn without it), `docs/CLERK_PARITY.md` wherever it says the gross is optional (grep `gross`). `docs/evidence/*.json` are recorded evidence: do not edit.

### Rejected alternatives
- Default a blank gross to `0` or to the fee sum: invents a number, violates "never computed", and `0` prices a zero bill.
- JS-only check: bypassable, and the saved-sheet and Save paths post without it. Server is the authority, JS is a convenience.
- Treat the 400 as a skip with a nicer badge: queues a CHECK_SKIPPED event and counts a clerk typing error as an outage.
- Make a missing gross a BLOCKED-style modal: violates "only BLOCKED blocks"; this is an inline message.
- Decide "needs gross" in JS from a full routing copy: duplicates engine routing; JS stays permissive instead.

## 3. Acceptance criteria

Isolated PHP tests use `ControllerRig`/`FakeHttpClient`; "no OmniSyn request" means the fake HTTP client records zero requests of any kind (no patient PUT, no validate).

1. POST to the check endpoint with `omnisyn_claim_type=ACUTE_GP`, empty `omnisyn_gross_sgd` and valid lines: response JSON has `state` `needs_gross`, `blocks` false, `needs_confirm` false, `needs_input` true, `html` contains the text "Enter the gross amount"; the fake HTTP client recorded 0 requests; the outbox has 0 rows; the circuit breaker state is unchanged; no remembered panel row was written.
2. Same with whitespace-only `omnisyn_gross_sgd` (`"   "`) and with the key absent: identical to 1.
3. Same request for each of `COB`, `PRE_POST`, `SOC`, `SOC_OUTPATIENT`, `PERSONAL_ACCIDENT`, `WORK_INJURY`, `DAY_SURGERY`, `CDMP`: identical to 1 (list taken from `ResultPresenter::CLAIM_TYPES`, only ONCOLOGY excluded).
4. Blank claim type (empty `omnisyn_claim_type`) with blank gross: identical to 1 (a blank claim type is not exempt).
5. `omnisyn_claim_type=ONCOLOGY`, blank gross, with an oncology line item posted: the validate request IS sent, body has no `gross_sgd`, response is the normal result. The same holds for blank claim type with pass-through `scheme=CDL`.
6. `ONCOLOGY` with `accident_flag=WORKPLACE`, blank gross: `needs_gross`, no request (engine still needs a gross there).
7. `omnisyn_gross_sgd=0` and `0.00`, claim type `ACUTE_GP`: the validate request is sent and its JSON body contains `"gross_sgd":0` (or `0.0` per existing normalisation of `0.00`); never omitted, never `needs_gross`.
8. `omnisyn_gross_sgd=123.45`: the body contains `gross_sgd` 123.45 exactly as before (existing pass-through behaviour unchanged).
9. A malformed (`abc`, `-5`) or over-limit gross with a gross-needing claim type: `needs_gross`, no request; the html also shows the existing dropped-value note.
10. Existing fail-open behaviour is unchanged: with a valid gross, a fake OmniSyn 500/timeout still returns state `skipped`, a CHECK_SKIPPED row is queued, `blocks` false.
11. Defence in depth: fake OmniSyn answers validate with HTTP 400 and body `{"error":"gross_sgd is required for this claim type","code":"VALIDATION","missing":["gross_sgd"]}`: response state `needs_gross`, `blocks` false, html shows "Enter the gross amount", no priced result markup, the outbox has 0 rows, the circuit breaker failure count is unchanged, no exception.
12. A 400 with any other body (for example `{"code":"VALIDATION","missing":["service_date"]}`, or non-JSON text) behaves exactly as before: state `skipped`, SCHEMA_MISMATCH, contract fault text, event queued.
13. The `needs_gross` html passes the escaping rules: no raw server text is echoed (a 400 body containing `<script>` in `error` yields no `<script>` in the html).
14. Saved sheet whose `SavedSheet->gross` is null (missing or malformed fee): toolbar renders the gross input without `readonly`; a check with blank gross returns `needs_gross`. Saved sheet with a numeric gross: input is `readonly` with that value and a check sends it.
15. Toolbar html carries `data-msg-need-gross` equal to the translated "Enter the gross amount" and `data-gross-exempt-claim-types` equal to exactly `ONCOLOGY`; `data-gross-exempt-scheme` equal to `CDL`.
16. Jest (panel JS, jsdom, `fetch` mocked): with claim type `ACUTE_GP` and empty gross, clicking "Check with OmniSyn" makes 0 `fetch` calls, shows the message inside `#omnisyn-status`, sets `aria-invalid="true"` on the gross input and focuses it; typing a value clears `aria-invalid`.
17. Jest: with the same state, clicking Save (`bn_save`, `bn_save_close`, `bn_save_stay` each) makes 0 `fetch` calls, the form is not submitted (`requestSubmit` not called), no `.omnisyn-continue` button appears.
18. Jest: with gross `0`, claim type `ACUTE_GP`, Save posts to `check.php` with `omnisyn_gross_sgd=0`; with claim type `ONCOLOGY` and blank gross it posts and proceeds on a non-blocked reply.
19. Jest: a server reply `state:'needs_gross'` to a Save keeps the form unsubmitted and shows the message; a following Save with an amount entered and a `checked` reply submits the form with the original submitter name.
20. Jest: `needs_gross` stores no sessionStorage marker; `skipped` still stores it (unchanged).
21. Demo data: for every scenario in `data/demo_scenarios.json`, the panel fill yields a non-blank gross unless its claim type is ONCOLOGY or its extra `scheme` is CDL (test derives the list from the data file, no hard-coded count).
22. `README.md` and `docs/MAPPING.md` no longer describe `gross_sgd` as optional; `docs/MAPPING.md` states the exempt claim type and scheme and that `0` is valid (existing `MappingDocTest` still passes).
23. Gates, each exit 0 (commands in section 7): phpunit-isolated filter OmniSyn, phpcs on changed PHP, rector dry-run, full-codebase phpstan with no new baseline entries, eslint and jest on the changed JS.

## 4. File ownership

Engineer (product): `interface/modules/custom_modules/oe-module-omnisyn/src/**`, `templates/**`, `public/js/**`, `public/css/**` (only if the message needs a style, reuse existing classes first), `data/**` (only to fix a scenario per 2.6), `README.md`, `docs/MAPPING.md`, `docs/CLERK_PARITY.md`, plus its own isolated unit tests for new classes under `tests/Tests/Isolated/Modules/OmniSyn/` (new files only).

Tester (tests only): `tests/Tests/Isolated/Modules/OmniSyn/**`, `tests/Tests/Isolated/Modules/OmniSyn/acceptance/**` (held-out acceptance, the engineer must not read it), `tests/js/omnisyn-*.test.js`, `tests/Tests/E2e/OmniSyn*.php`, `tests/Tests/Isolated/Modules/OmniSyn/acceptance/walkthrough/*.mjs`, fixtures. Existing tests that post a gross-needing claim type with no gross and expect a validate request (likely `CheckControllerPassThroughTest`, `CheckControllerTest`, `ClerkPassThrough*Test`, `ClerkChain`/`ClerkPost` helpers, `ClientOutcomeTest` for 400, `OmniSynIntegrationTest`, `tests/js/omnisyn-fee-sheet*.test.js`, the E2e saved-sheet and demo-scenario tests, `walkthrough/checks*.mjs`, `parity/emit-module-bodies.php`) are updated by the tester only, to give a gross or expect `needs_gross`. The engineer never edits them.

Forbidden for both: `docs/evidence/**`, `docs/handover` style history, `AGENTS.md`, `.claude/**`, phpunit/phpstan/rector/eslint/jest configs, `.phpstan/**` baselines, everything outside the module and its tests.

## 5. Invariants at risk (AGENTS.md)

- Strict types, native types, no `mixed` without narrowing, PHPStan level 10 with no new baseline entries: new class and DTO are `final readonly`, array shapes typed; the body array is narrowed with `is_string` before comparing.
- Request input through the Symfony `Request`, no superglobals: the check reuses `$request->request`.
- No direct output; render via Twig. All user-facing text through `xlt`/`xla` in templates (JS reads `data-msg-*`); no string concatenated into html in PHP.
- A catch that could catch `\Error` must rethrow: the 400 body parse uses the decoder's `ResponseDecodeException` path only, no broad catch.
- Never expose `$e->getMessage()` or raw server text: criterion 13.
- Module-only change: no core file or core namespace reference.
- Module rule "only BLOCKED blocks" and "fail-open and visible": guarded by criteria 1, 10, 11, 17. The new hold is for clerk input, not an outage; criterion 10 proves outages still fail open.
- "The module never computes money": no sum or default; criteria 7, 8, 21.

## 6. Risks and open questions (the user decides; not answered here)

- **OQ-1.** The Save is held until a gross is entered, with no way to save without it. If a clerk genuinely cannot know the amount, Save is stuck on gross-needing claim types. Do you want an explicit "Save without checking" that shows the visible "not checked" badge and queues nothing (or queues CHECK_SKIPPED)? The plan assumes no override, as the brief says a missing amount must not allow a silent skip.
- **OQ-2.** For a 400 that is not the missing-gross case, should the panel show the server's `error` text (escaped, length-capped) instead of today's generic "Contract fault"? The plan keeps today's behaviour and shows a fixed localised message only for the known gross case, because raw server text is unlocalised and unvetted.
- **OQ-3.** A typed but invalid gross (letters, negative, too large): same "Enter the gross amount" message plus the dropped-value note, or a dedicated "Gross amount is not valid" message? The plan uses the first.
- **OQ-4.** The server mirrors the engine's routing only partly (2.1). If the engine adds a gross-free route, the module may demand a gross the engine does not need (clerk can enter `0`, but that prices zero). JS is permissive by design; the 400 path covers the other direction. Confirm that `0` as a workaround for an exempt-but-unmodelled case is acceptable, or add the route to the rule.
- Risk: a locked saved-sheet gross can be stale (README limitation); not changed here.
- Risk: demo scenarios with a blank gross and a non-exempt claim type would now stop at the counter (criterion 21 finds them). Walkthrough and parity captures may need a rerun; not done in this task unless the tester's E2e changes require it.
- Risk: E2e and walkthrough tests need a live OmniSyn plus OpenEMR stack; if not run, say so in the report.
- Version coupling: the module works with older OmniSyn (it simply sends fewer bodies it would have rejected) and with the new one.

## 7. Commands (throwaway Docker, per AGENTS.md; run from the repo root, `sudo -n docker`)

```bash
IMG=openemr/openemr:latest@sha256:31384b818bb4afec3abd6a2cbcf8531104e7f11f190f9ffcb3832f1f43246001
run() { sudo -n docker run --rm --user "$(id -u):$(id -g)" -e COMPOSER_HOME=/tmp/c -v "$PWD":/w -w /w --entrypoint sh "$IMG" -c "$1"; }
run 'composer install --no-interaction --no-progress --ignore-platform-req=ext-*'
M=interface/modules/custom_modules/oe-module-omnisyn
CHANGED=$(git diff --name-only master -- '*.php')    # changed PHP files, module and tests
run "vendor/bin/phpunit -c phpunit-isolated.xml --filter OmniSyn"
run "vendor/bin/phpcs $CHANGED"
run "vendor/bin/rector process --dry-run --no-progress-bar $CHANGED"
run 'php -d memory_limit=-1 vendor/bin/phpstan analyse --no-progress --error-format=raw'   # full codebase, about 5 min, run in the background
npm ci --ignore-scripts && npx eslint $M/public/js/omnisyn-fee-sheet.js tests/js/omnisyn-*.test.js && npx jest tests/js/omnisyn-
```

The expected result of each is exit 0 and, for rector, "no changes". `AssetCacheBusterTest` and other tests that call `git` fail in the container for unrelated reasons; compare with a clean `master` run before blaming the change. `FeeSheetAssetHashTest`/asset-version tests may need the JS hash refreshed if the repo keeps one; the engineer checks. Live check (criteria 1, 11, 17 end to end) on fresh throwaway stacks per AGENTS.md lines 258-307 and `docs/omnisyn/walkthrough/README.md`, own project names and ports, torn down with `down --volumes`, env file with the integration key outside the repo; revert `docs/omnisyn` capture output (`git checkout -- docs/omnisyn`). If not run, the report says so.

Commit (orchestrator only): `fix(omnisyn): ask for the gross amount instead of calling OmniSyn without one`, with `--trailer "Generated-By: Claude Code"` (or `Assisted-By` if a person edited), after the lane check passes.
