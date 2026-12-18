# Plan: OmniSyn ERR codes visible to the clerk

Branch: `rpfilomeno/feat-omnisyn-visible-err` (checked out, do not switch). Module root `M` = `interface/modules/custom_modules/oe-module-omnisyn/`.
Read first: `docs/work/omnisyn-reset-demo-button/plan.md` (format), `docs/architecture/` only for Twig and i18n (`|xlt`, `|text`, `|attr`). Not touched: schema, ACL, FHIR/C-CDA (`compliance.md` not applicable).

## 1. Goal and non-goals

**Goal.** Every error code OmniSyn returns in a claim check answer (`ClaimResult::errCodes`, `ClerkItem::code`, `Advisory::code`) is printed, verbatim, in the result panel the clerk sees on the fee sheet, in every status including CLEARED. Today `errCodes` and `Advisory::code` are never rendered, and `ClerkItem::code` appears only inside the BLOCKED dialog's small meta line (not for REFERRED items or corrections).

**Non-goals.** No change to blocking (status alone decides), to `ResponseDecoder`, DTOs, the HTTP client, outbox, mapping or settings. No code for skipped/transport states (`Skipped` carries only a `SkipReason` and HTTP status; error bodies are not decoded for codes, see O1). No code on tasks (`Task` has no code field). No translation, lookup table, grouping, sorting or explanation of codes, no new JavaScript, no schema, ACL or compliance change.

## 2. Design

Template-only change plus one presenter tweak, all under `M/`.

1. **Top-level code list** in `templates/omnisyn/result_panel.html.twig`, directly after the status badge and before the blocking dialog / referred items, rendered iff the code list is non-empty, in every status (CLEARED, ADVISORY, REFERRED, BLOCKED, UNPRICED, any other). With status CLEARED and codes present the "OmniSyn: OK" badge logic is unchanged and the list is shown below it. Markup:
   `<div class="omnisyn-err-codes" data-omnisyn-err-codes="<N>">` containing the label `{{ 'OmniSyn codes'|xlt }}` and one `<span class="badge badge-secondary omnisyn-err-code" data-omnisyn-err-code="{{ code|attr }}">{{ code|text }}</span>` per code. `N` is the number of chips rendered (an integer the template counts, not a value from OmniSyn). Order is the order returned.
2. **Per-item code**, same text as the item's own `code`, in a span `<span class="omnisyn-item-code" data-omnisyn-item-code="{{ code|attr }}">{{ code|text }}</span>`, rendered only when the code is a non-empty string, on: BLOCKED dialog items (replace the bare `{{ item.code|text }}` in `blocking_dialog.html.twig` meta line by the span; category and priority stay as they are), REFERRED/other-status `result.blocking` items, `result.corrections`, and `result.advisories` (next to the message). Different class from the top-level chip on purpose: chips summarise the answer, item codes label one row, and a test can count each independently.
3. **No duplication noise.** `ResultPresenter::present` passes `errCodes` to the template with exact duplicates removed (first occurrence kept, order kept, values untouched; `array_values(array_unique(...))` or equivalent) and empty strings dropped. Per-item spans are not deduplicated against the top-level list: the same code appearing in the summary and on its item is intended (summary vs. row).
4. **Verbatim.** A code is never parsed, padded, upper-cased, trimmed or matched against `ERR-NN`. `ERR-01`, `ERR-36`, `IDEMPOTENCY_KEY_REUSED`, `E42`, `err_x<b>` all print as returned; escaping is `|text` in element content and `|attr` in the data attribute. No arithmetic. Only label strings are translated.
5. **CSS** in `public/css/omnisyn.css`: small rules for `.omnisyn-err-codes` (margin) and `.omnisyn-err-code` / `.omnisyn-item-code` (monospace, nowrap, spacing between chips, not hidden). No `display:none`, no `hidden` attribute, no collapse.
6. **Blocking unchanged.** `ResultPresenter` keeps `blocks = (status === 'BLOCKED')`; codes never influence `PresentedResult::blocks`, `needsConfirm` or any JS state.

Rejected: showing codes only in the BLOCKED dialog (misses REFERRED/ADVISORY/CLEARED); one merged list of all codes in the top block (hides which row a code belongs to); decoding codes from 4xx/5xx bodies now (contract unknown, touches the client; O1); translating code descriptions (no source of truth in the module).

## 3. Acceptance criteria

Rendering is observed through `ResultPresenter::present()` output HTML (isolated suite, Twig environment as in `ResultPresenterTest`), parsed as HTML. "Chip" = element with class `omnisyn-err-code`; "item code" = element with class `omnisyn-item-code`.

1. Claim result with status BLOCKED, `err_codes` `["ERR-03","ERR-18"]`: output has exactly two chips, text `ERR-03` then `ERR-18` in that order, inside one `.omnisyn-err-codes` element whose `data-omnisyn-err-codes` equals `2`; the chips come before the `.omnisyn-blocking-dialog` in document order; `PresentedResult::blocks` is true.
2. Same for status REFERRED (with `blocking` items), ADVISORY, UNPRICED and CLEARED: chips present for each status. For CLEARED with no advisories and no corrections the "OmniSyn: OK" badge is still present and the chips are visible (no `hidden`, no `display:none`, not inside a collapsed element); `blocks` is false and `needsConfirm` false.
3. `err_codes` empty: output contains no `.omnisyn-err-codes` and no chip.
4. `err_codes` `["ERR-14","ERR-14","ERR-03"]`: exactly two chips, `ERR-14` then `ERR-03`.
5. `err_codes` `["ERR-01","","IDEMPOTENCY_KEY_REUSED","x-9","ERR-001"]`: chips `ERR-01`, `IDEMPOTENCY_KEY_REUSED`, `x-9`, `ERR-001`, each text exactly equal to the input; the empty string yields no chip.
6. Escaping: code `ERR-<b>"&` renders the chip text as the escaped string (the page contains `&lt;b&gt;`, no `<b>` element created by it) and `data-omnisyn-err-code` holds the attribute-escaped value; likewise for item codes. No unescaped value appears anywhere in the output.
7. BLOCKED dialog: each blocking item with code `C` shows an item code whose text is `C` inside that item's `li`; reason, recommendation, category and priority text are still present and unchanged; item order is the returned order.
8. REFERRED result with `blocking` items: each `li.omnisyn-blocking-item` contains an item code equal to that item's `code`. Corrections: each `li.omnisyn-correction` contains an item code equal to the correction's `code`. Advisories: each `.omnisyn-advisory` contains an item code equal to `Advisory::code`. An item whose code is the empty string has no item code element.
9. The existing text, checklist, recommendation, settlement ("Not assessed" for null), claim reference and "Claim" meta output is byte-identical to before for the parts not listed above (compare against the pre-change render of the same inputs with the new elements removed).
10. Blocking invariant: for every status string the decoder accepts, `PresentedResult::blocks` is true iff status is `BLOCKED`, with and without codes, and with `err_codes` that contain the text `BLOCKED` or `ERR-` (permutation test over statuses x code lists).
11. The skipped badge (`badge.html.twig`) and local-state badges render exactly as before (no chip element, no `.omnisyn-err-codes`).
12. `tasks.html.twig` output is unchanged.
13. All Twig templates still compile in the existing Twig compilation test; new label strings use `|xlt`; no dynamic value is printed without `|text` or `|attr`.
14. `public/css/omnisyn.css` contains rules for `.omnisyn-err-code` and `.omnisyn-item-code` and no rule that sets `display: none` or `visibility: hidden` on `.omnisyn-err-codes`, `.omnisyn-err-code` or `.omnisyn-item-code`.
15. Gates pass: `openemr-cmd phpunit-isolated`, `phpstan` (no new baseline entries), `psr12-report`, `rector-dry-run`, `php-parserror`, `codespell`, `npm run lint:js` only if JS changed (it should not). The existing module tests pass, except the render expectations the tester updates for the new elements; no assertion is dropped.
16. Live check (orchestrator, module docker stack): a check on the fee sheet that OmniSyn answers with a code (walkthrough scenario ERR-03 or ERR-14, codes read from the response body, not typed from memory) shows the same code text in the panel in a screenshot saved under `tmp/`; a scenario answered CLEARED with a non-empty `err_codes` (if the stack can produce one; else covered by criterion 2 only) shows the chip.

## 4. File ownership

Engineer may edit under `M/`: `templates/omnisyn/result_panel.html.twig`, `templates/omnisyn/blocking_dialog.html.twig`, `src/Web/ResultPresenter.php` (dedupe only), `public/css/omnisyn.css`, optionally `README.md` (one sentence: where codes appear). Must not edit: `badge.html.twig`, `tasks.html.twig`, `src/Client/**`, DTOs, any test, fixture or `acceptance/`, `docs/**`, `.claude/**`, evaluator configs, core outside `M/`. Must not read `acceptance/`.
Tester may edit: `tests/Tests/Isolated/Modules/OmniSyn/**` (new render and permutation tests, update `ResultPresenterTest`/`ResultPresenterEscapingTest`/`Support/PresenterRig` expectations for the new markup, `acceptance/walkthrough/checks.mjs` if it asserts panel text) and, if Twig render fixtures cover these templates, regenerate with `composer update-twig-fixtures` / `openemr-cmd update-twig-fixtures` and review the diff. Never product source.

## 5. Invariants at risk

- **Blocking is status-only** (module rule in `ResultPresenter`): guarded by criterion 10 and by not touching the `blocks` line.
- **Values printed as returned, no arithmetic/reformatting**: guarded by criteria 4-6 (only exact-duplicate and empty-string removal in the top list; item codes untouched).
- **Escaping / no direct output / Twig only**: criterion 6 and 13; no PHP echo.
- **i18n**: only labels via `|xlt`; codes are data, not translated.
- **PHPStan 10, strict types, no baseline**: the presenter change is typed `list<string>`; gate in criterion 15.
- Not at risk: ACL, schema, compliance, core/module boundary (module files only), audit logging.

## 6. Risks and open questions

- **O1 (user decides).** Should the clerk also see a code when the answer is an HTTP 4xx (e.g. 400/422 with a `code` or `err_codes` body)? Today the client drops the body and shows only a skip reason, and the module has no documented contract for error-body codes (only `IDEMPOTENCY_KEY_REUSED`, an internal retry signal that is not a clerk-facing ERR). Default: out of scope. Doing it means a new field on `Skipped`, changes in `OmniSynClient` and `badge.html.twig`, and a PHI-safety review of what is echoed from an error body.
- **O2.** Dedupe in the top list changes "exactly as returned" slightly for repeated codes. Default: dedupe exact repeats (noise), keep everything else. If the user prefers fully raw, drop item 3 and criterion 4.
- **R1.** Existing tests asserting the exact meta line or full panel HTML will fail on the new spans; the tester updates them, and criterion 9 keeps the rest honest.
- **R2.** `public/js` may re-parse panel markup; the engineer must confirm by search that no script depends on the removed bare text node in the meta line (new elements are additive, class names of existing nodes are unchanged).
- **R3.** CLEARED with codes shows a green OK badge next to grey codes; that is intended (status decides), but the user may want a warning style. Default: neutral `badge-secondary`.
