# SUPERSEDED (read this first)

**Status: the gross design of this plan is void. Only the server-message part is still in force.**

This plan's design took `gross_sgd` from the sum of the fee-sheet lines when the clerk typed nothing, and sent `0` when every price was empty. That was superseded after master merged PR #48 (`docs/work/omnisyn-require-gross/plan.md`). Master's rule now applies:

- A blank Gross means the module does not call OmniSyn and asks the clerk to enter it.
- The module never sums fee lines and never computes `gross_sgd`.

What was kept from this plan: the server-message behaviour. The OmniSyn 400 message is carried on `Skipped::serverMessage`, sanitised, capped at 300 characters, rendered escaped on the badge, and never logged.

Acceptance criteria below (section 3, numbered as in that section):

- **Still apply:** 10, 11, 12, 13 (server message shown, escaped, capped, absent for non-400 or unusable bodies, never logged or stored). Criterion 16 (gates) still applies to the files that change. Criterion 14 applies only in the part that `BodyAllowList::assertValidate` still passes and no key outside the allow-list appears; its idempotency and 404-retry parts are untouched by this plan and stay owned by master's tests.
- **Void:** 1, 2, 3, 4, 5, 6, 7, 8, 9 (all computed or summed gross behaviour, precedence, exemptions, cents arithmetic, empty-sheet and unreadable-price handling) and 15 (README wording about sending the line-fee sum). Where PR #48's plan has its own criteria for blank Gross, those govern.

Other sections: in the sections below, everything about computing gross is void: Design rules A and B, the wire-format and `FeeSheetLine` or snapshot changes, the gross parts of D (docs), the file-ownership entries for the mapping classes (`FeeSheetMapper`, `FeeSheetPostParser`, `FeeSheetSnapshot`, `SnapshotFactory`, `FeeSheetLine`), open questions 2, 3, 4 and 6, and the live-check items on blank Gross. Design rule C, the `OmniSynClient`, `Skipped`, `ResultPresenter` and `badge.html.twig` file entries, and the live check of the real 400 wording remain. The original text is left unchanged below for history.

---

# Plan: always send gross_sgd, show OmniSyn's 400 (issue #46)

Module dir: `interface/modules/custom_modules/oe-module-omnisyn` (call it M).

## 1. Goal and non-goals

**Goal.** OmniSyn (omnisyn-poc PR #40) will answer a validate request that lacks `gross_sgd` with HTTP 400 `VALIDATION` instead of pricing it as 0. Oncology and CDL claims (priced from `line_items`) are exempt, and an explicit `gross_sgd: 0` stays valid. The module must (1) send `gross_sgd` for every claim except oncology/CDL, taking it from the fee sheet when the clerk typed nothing, and (2) when OmniSyn still returns 400, show the clerk OmniSyn's message instead of the generic "not checked" badge.

**Non-goals.** No change to what OmniSyn computes; no change to the printout, `FeeTotalMatcher` or the saved-sheet panel; no new clerk field or JS change; no retry or circuit-breaker change; no change to demo scenario data (their typed Gross keeps winning); no schema change; nothing about 401/403/404/422 display.

## 2. Design

Facts from the code (verified):
- Today `gross_sgd` is only the clerk-typed `omnisyn_gross_sgd` (`CheckController::grossInput`), or the toolbar value prefilled by `SavedSheetPanel` (sum of saved non-diagnosis `billing.fee`, in cents). `FeeSheetPostParser` deliberately ignores `bill[n][price]`; a blank field means no key is sent.
- Engine (local clone `packages/engine/src/validate.ts:173`) routes `claim_type === "ONCOLOGY" || scheme === "CDL"` to the oncology evaluator (needs `line_items`, not `gross_sgd`). Every other path, including **no claim_type** (legacy day-surgery path, `surgery.ts:88`), reads `gross_sgd`. So "claim_type not set" is NOT exempt.
- 400 shape (`apps/api/src/http/errors.ts`): `{ "error": "<message>", "code": "VALIDATION", "issues"?: [...] }`; messages carry paths, never values. `OmniSynClient::execute` turns any 400 into `Skipped(SchemaMismatch, 400, contractFault: true)` and drops the body; `badge.html.twig` then shows only "Contract fault, contact an administrator".
- The local clone does not contain PR #40 (no network in the planning session), so the exact wording of the missing-gross message and the exact exempt rule must be confirmed against PR #40 (see section 6).

Rules (precise):

**A. Where gross comes from (precedence).**
1. Clerk-typed `omnisyn_gross_sgd` (existing validation, existing 0..MAX_GROSS range check): sent exactly as entered. It always wins over a computed total, including `0`.
2. Otherwise, a total computed from the posted `bill[]` rows of the open form. Row counts when: not flagged `del`, has code_type and code, and is not a diagnosis (code_type starts with `ICD`, case-insensitive, the same test `FeeSheetMapper::primaryDiagnosis` uses, or posted price is `X`). Billed rows count (same population as `SavedSheetPanel`/`BillingLineReader`, which take every active non-diagnosis row). Row fee = posted `price` x `units` (units: positive int, else 1, as `FeeSheetPostParser` does). Sum in integer cents using `FeeTotalMatcher::cents` for the price text (plain non-negative decimal, at most 2 decimals); never float arithmetic.
3. Otherwise no `gross_sgd` key (and OmniSyn's 400 is shown, rule C).

**B. When it is computed and sent.** Decided in `FeeSheetMapper::map`, after the claim type is validated and the clerk `scheme` is known:
- Exempt = body `claim_type === 'ONCOLOGY'` or the clerk value `scheme === 'CDL'` (mirrors the engine routing). A claim type dropped as invalid is not sent, so it is not exempt. For exempt claims no computed gross is added; a clerk-typed gross is still passed through as today.
- Not exempt, nothing typed: use the computed total. Lines present and sum is 0 (every price 0): send `0` (explicit zero is valid). No non-diagnosis rows posted: send nothing (do not fabricate 0; the clerk sees the 400). A row whose price is non-empty but not a plain decimal with at most 2 decimals makes the total unknown: send nothing and add a note (new constant beside the existing `NOTE_*`, e.g. "A fee could not be read, so the bill total was not sent."). An empty price counts as 0 (core saves fee 0). A total above `MAX_GROSS` is dropped with `NOTE_PASSTHROUGH_DROPPED`.
- Wire format: whole amounts as JSON integer, otherwise a float with the exact two-decimal value (cents / 100); `JSON_PRESERVE_ZERO_FRACTION` is already set in the client, so use int for whole amounts.
- Only the total is sent. Line fees, prices and descriptions still never appear in the body (`BodyAllowList` unchanged, `gross_sgd` already allowed). `FeeSheetLine` keeps no price; the parser exposes the total separately (new small method or value object, engineer's choice), the snapshot carries it as a new optional field next to `grossSgd` (update its docblock: "never computed" is no longer true for the computed field).
- Idempotency: the key derives from the body, so a changed total gives a new key; the same-body retry in `CheckController` is unchanged.

**C. Showing the 400.**
- `OmniSynClient`: for status 400 only, read the `error` string from the JSON body, strip control characters, collapse whitespace, cap its length at a class constant (not a magic number in the template), and carry it on `Skipped` as a new optional `?string $serverMessage` (default null; existing constructor calls stay valid). Not parseable, not a string, or empty: null, behaviour as today. Status 404/422/5xx unchanged.
- `badge.html.twig` (skipped state): when `serverMessage` is set, render it escaped (`|text`) in a new element with class `omnisyn-server-message`, keeping the existing badge, reason and "Contract fault" line. `ResultPresenter::present` passes it. A 400 is not retryable, so the line "The check will be recorded when OmniSyn is reachable" must not be shown for a 400 with a message if `OutboxRunner` does not retry `SchemaMismatch`; the engineer checks that and words the note accordingly.
- The message is OmniSyn's own text, not exception text. It is never logged (`RequestLogger` keeps logging status and reason only), never put in the outbox/CHECK_SKIPPED event, and never in the idempotency or circuit state. No `$e->getMessage()` anywhere.
- No new `PanelViewModel` state: the existing `skipped` badge path is reused.

**D. Docs.** README "Fields the clerk can type" (says gross is "never computed"; OmniSyn fixtures sentence), the "Two prices" paragraph ("The fee is never sent ... carries no price"), the print/saved-sheet limitation paragraph, the `FeeSheetPostParser`/`FeeSheetLine`/`FeeSheetSnapshot` docblocks, and `docs/MAPPING.md` / `docs/CLERK_PARITY.md` where they state gross is only typed. New wording: typed value wins; otherwise the module sends the sum of the form's non-diagnosis line fees; oncology/CDL are exempt; the 400 message is shown. Keep the printout definition of Gross unchanged (`settlement.total`, or `gross_before_maf` with MAF).

Rejected alternatives: always compute and ignore the typed value (breaks demo scenarios whose Gross differs from the line sum and clerk override); send `0` when nothing is known (the silent mispricing OmniSyn is removing); make JS fill the field (server must not depend on the browser, Save-time check would stay stale); read `billing.fee` from the DB on the check (the form posted may be unsaved and differs); show a fixed local message only (issue asks for OmniSyn's message); treat blank claim type as exempt (engine does not).

## 3. Acceptance criteria (isolated suite, `composer phpunit-isolated`, filter `OmniSyn`)

Use the existing rigs (`ControllerRig`, `Harness`, `FakeHttpClient`, `RecordedRequest`) to read the JSON body the client sent.

1. Check with claim type `COB`, blank gross field, `bill[0]` = CPT4 99213 price `50.00` units 1 and `bill[1]` = CPT4 99214 price `10.50` units 2: the validate body has `gross_sgd` equal to 71 (numeric, `71`), no `price`/`fee` key anywhere in the body.
2. Same post with gross field `100`: body `gross_sgd` is 100 (typed wins). With gross field `0` and lines priced: body `gross_sgd` is 0.
3. Blank claim type, blank gross, one priced line `12.50`: body has no `claim_type` and `gross_sgd` is 12.5.
4. Claim types `DAY_SURGERY`, `CDMP`, `COB`, `PRE_POST`, `WORK_INJURY`, `SOC_OUTPATIENT`, `ACUTE_GP`, `PERSONAL_ACCIDENT`, `SOC` each with a priced line: body carries `gross_sgd`.
5. Claim type `ONCOLOGY` with a priced line and blank gross: body has no `gross_sgd`. Claim type blank with clerk `scheme=CDL` and a priced line: no `gross_sgd`. `ONCOLOGY` with a typed gross: the typed value is still sent.
6. Rows flagged `del`, and rows with code type `ICD10` (or price `X`), do not add to the total. A `billed` row does add. `units` missing or invalid counts as 1.
7. Lines present with every price `0`/empty: body `gross_sgd` is 0. No usable lines posted, blank gross, non-exempt type: no `gross_sgd` key and the OmniSyn call is still made.
8. A price such as `1.005` or `abc` on a counted row: no `gross_sgd`, and the panel notes contain the new "could not be read" note. A sum above `MAX_GROSS`: no `gross_sgd` and `NOTE_PASSTHROUGH_DROPPED` is in the notes.
9. Cents are exact: prices `0.10`, `0.20` give `0.3` (not `0.30000000000000004`) in the encoded JSON text.
10. Fake HTTP returns 400 with body `{"error":"invalid body: gross_sgd: Required","code":"VALIDATION"}`: the JSON response `state` is `skipped`, `blocks` false, and the `html` contains the text `invalid body: gross_sgd: Required` inside an element of class `omnisyn-server-message`, plus the existing contract-fault line.
11. Same 400 with a message containing `<script>alert(1)</script>`: the html contains it only escaped (no `<script>` tag); a message longer than the cap is truncated to the cap; control characters and newlines are not present.
12. 400 with a non-JSON body, with no `error` key, or with a non-string `error`: html has no `omnisyn-server-message` element and is otherwise identical to today's output. 404, 422, 401, 403 and 5xx responses show no server message (even if their body has `error`).
13. The server message does not appear in any recorded log line, the outbox event payload, or the request headers/body of later calls (extend the existing logging/outbox assertions).
14. `BodyAllowList::assertValidate` still passes for every body above; no key outside the allow-list appears. Existing tests for the retry on unknown patient (404) and idempotency (same body gives same key, a different total gives a different key) still pass unchanged.
15. A grep of `README.md` for "never computed" returns no match in the gross description, and the README states that the sum of non-diagnosis line fees is sent when Gross is blank and that oncology/CDL are exempt.
16. Gates green on the changed files: phpcs, full-codebase PHPStan with no new baseline entries, rector dry-run, `php -l`, codespell.

## 4. File ownership

Engineer may edit (M = module dir):
- `M/src/Mapping/{FeeSheetMapper,FeeSheetPostParser,FeeSheetSnapshot,SnapshotFactory,FeeSheetLine}.php` (new files in `M/src/Mapping/` allowed)
- `M/src/Web/{CheckController,ResultPresenter}.php`
- `M/src/Client/OmniSynClient.php`, `M/src/Client/Dto/Skipped.php`
- `M/templates/omnisyn/badge.html.twig`
- `M/README.md`, `M/docs/MAPPING.md`, `M/docs/CLERK_PARITY.md`
- its own isolated unit tests for new classes only (new files under `tests/Tests/Isolated/Modules/OmniSyn/`).

Tester may edit: `tests/**` only (including updating existing tests that assert the old "price blind / never computed" behaviour, for example `FeeSheetPriceBlindTest`, `DemoScenarioFeeBlindTest`, `FeeSheetPostParserTest`, `ParityMappingTest`, `MappingDocTest`, `DemoScenarioFeeReadmeTest`, and the parity emitter under `tests/.../acceptance/parity/`). Acceptance tests go in the tester-owned `acceptance/` folder; the engineer must not read them.

Off limits to both: `M/public/js/**` (no change needed), `M/data/**`, `docs/omnisyn/walkthrough/**` (captured evidence, recaptured by the orchestrator), configs and gate files (`phpunit*.xml`, `phpstan*`, `.phpstan/**`, `rector*.php`, `.github/**`, `.claude/**`, `AGENTS.md`, `CLAUDE.md`), `version.php`, `sql/**`.

## 5. Invariants at risk

- No direct output / escaping: the server message reaches Twig. Guarded by `|text`, a length cap, control-character stripping, criterion 11.
- Never expose exception text; clinical data: no `getMessage()` is used; message is OmniSyn's `error` field only, never logged (criteria 10-13).
- Module price-blindness (zero PHI/no fees in body): only the total leaves, via the existing `gross_sgd` key; line prices stay out (criteria 1, 14).
- PHPStan level 10 / strict types / no `mixed` leaks: the decoded 400 body is narrowed with `is_string`/`is_array`, no casts; new files start with `declare(strict_types=1)`; no baseline entries.
- Core must not name module classes: all changes live inside M. Request input stays on the Symfony `Request` (no superglobals; `bill` is already read from `$request->request`).
- Money exactness: integer cents, `FeeTotalMatcher::cents` reuse (criterion 9).
- Compliance output (C-CDA/FHIR): untouched.

## 6. Risks and open questions (user decides)

1. **PR #40 not read.** The planning session had no network or `gh`; the exempt set (`ONCOLOGY` or `scheme CDL`) and the error shape come from the older local clone. Before the engineer starts, confirm in PR #40 the exact exemption rule, whether a blank `claim_type` is non-exempt, and the 400 wording/shape (`error` key vs `message`).
2. **Empty sheet.** Plan sends nothing when no non-diagnosis lines are posted (clerk sees the 400). Alternative is sending 0. Chosen to avoid silent mispricing; user may prefer 0.
3. **Billed rows** are counted in the total (matches the saved-sheet sum). User to confirm.
4. **Saved-sheet staleness** stays: a locked, prefilled Gross is "typed" and wins over a newer form total (existing README limitation). Making the computed total win on saved sheets would change the locked-field behaviour.
5. **Existing tests** that assert price blindness will fail and need tester updates; the walkthrough evidence (`docs/omnisyn/walkthrough/`) quotes "never computes" wording and may need a recapture.
6. A computed total differing from a scenario's Gross is possible for scenarios without a `fee`; typed Gross wins so captured demo behaviour is unchanged.

## 7. Needs a live check (throwaway OmniSyn API on PR #40 or later, plus walkthrough stack)

- Blank Gross on a non-oncology claim with priced lines: the request carries the sum and the panel shows a result, not "not checked".
- Blank Gross with no lines (or an unreadable price): the badge shows OmniSyn's real 400 text and the existing contract-fault line.
- An oncology check with `line_items` and no Gross returns 200.
- A demo scenario with a typed Gross captures exactly as before (compare `observed.json`).
- Unit tests alone cannot show the real 400 body wording; use the live stack once, then tear it down per `AGENTS.md`.
