# Plan: confirm before printing a total-only patient estimate

Branch: `fix/omnisyn-print-unsaved-confirm`. PR title type/scope: `fix(omnisyn): ...`. Module root below: `M` = `interface/modules/custom_modules/oe-module-omnisyn`.

## 1. Goal and non-goals

Goal: when the printout would show the total only (the saved fee-sheet lines are empty or do not sum to `settlement.total` per `FeeTotalMatcher`), the clerk is asked with a native `confirm()` before the print dialog opens. OK prints (total only, note shown under the button as today). Cancel does not print, does not write a print audit event, and leaves the note visible under the button. When the items will be listed there is no confirm and behaviour is unchanged.

Non-goals: no change to the matching rule (`FeeTotalMatcher`), the printout layout, the note wording, the panel markup other than one new data attribute, the claim endpoints, the schema, or any other module. No auto-save of the fee sheet. No new public PHP signature (see section 5).

## 2. Design

Decision 1, where the "items will be listed" decision is made. Today `PrintController::handle` computes `PrintViewModel::itemsListed`, renders the document, then calls `PrintAuditor::recordPrint`, all in one request. The JS cannot know the saved lines (they exist only server side, only after the fee sheet is saved), so the server must answer before the dialog opens.

Chosen: an optional POST field `require_items=1` on the existing `action=print` request. The controller runs every existing check in the same order (guard `denyCheck` incl. CSRF, ref pattern, encounter, acting user, claim fetch, foreign-claim, not-printable). After building the view model, if `require_items` is `1` and `itemsListed` is false it returns HTTP 200 `{"withheld": true, "items_listed": false, "note": "<print_note text>"}` with `Cache-Control: no-store`, no `html`, no audit call. Otherwise it behaves exactly as today (renders, audits, returns `html`, `items_listed`, `note`). Without the field the behaviour is byte-for-byte today's, so older callers and existing tests are unaffected.
JS flow: `printEstimate` reads a new attribute `data-omnisyn-print-confirm` from the button. If it is non-empty it sends `require_items=1` on the first POST; if empty or missing it does not (fail open to today's behaviour). On a response with `withheld === true`: show the note under the button, call `window.confirm(confirmText)`; on Cancel stop (button re-enabled, note stays, nothing printed); on OK re-POST `action=print` without `require_items` and handle that response as today (it is authoritative: if the clerk saved in between and the items are now listed it prints with items and no note; if still total-only it prints and shows the note). A response with `html` is handled as today.

Why this: the happy path (items listed) stays one round trip; only the total-only path costs two. The audit is written only by the request that actually renders the document, so a cancelled print is never audited as a print. The same guard, CSRF token and ACL path serve both requests, so no new endpoint, no new `denyCheck` surface and no new action to authorize. CSRF: the token is reused by the second POST exactly as other panel requests reuse it (`csrfToken()` per call); check that `csrfValid` does not consume the token (engineer to confirm in `RequestGuard`/`AccessGate`; if it is single use, the second request must fetch a fresh token the same way other repeated posts do).

Rejected: (a) separate `action=check` endpoint returning `items_listed` (new action to guard and test, always two round trips, a race between check and print anyway); (b) always audit then confirm (audits a print that never happened); (c) client-side guess from the fee sheet DOM (the DOM may hold unsaved lines the server does not have, the opposite of the rule).

Decision 2, translation. New string through a data attribute like `data-omnisyn-print-error`: add `data-omnisyn-print-confirm="{{ '...'|xla }}"` to the button in `M/templates/omnisyn/result_panel.html.twig` (line ~195). Text, one string: "The fee sheet is not saved, or its total differs from the OmniSyn bill, so the printout will show the total only and not the fee sheet items. Print anyway?" Twig render fixtures: `grep` found no render fixture that includes `result_panel.html.twig` (only `TwigTemplateCompilationTest` scans the module templates and needs no fixture). If a fixture does turn out to include it, the tester regenerates with the throwaway run helper: `run 'composer update-twig-fixtures'` (see AGENTS.md "Running tests with throwaway Docker") and reviews the diff.

Decision 3, JS tests. Jest exists: `tests/js/omnisyn-result-panel.test.js` loads the real `M/public/js/omnisyn-fee-sheet.js` in jsdom with a mocked fetch and already covers the print button. The tester extends it (or adds a sibling file) with the confirm cases. PHP side: `PrintRig` + `PatientEstimateItemsTest` style isolated controller tests; `PanelDomHooksTest` style test for the new attribute. The orchestrator then does the headless browser check (section 3, manual M1-M4).

Decision 4: the note under the button stays (`.omnisyn-print-status`, set by `showPrintNote`, text via `textContent`).

## 3. Acceptance criteria

Controller (isolated PHPUnit, `PrintRig`; fake billing reader, `RecordingPrintAuditor`):
1. Saved lines sum to the claim total, POST `action=print` with `require_items=1`: 200, body has non-empty `html`, `items_listed` is true, `note` is `''`; the recording auditor holds exactly one print for that user, pid, claim ref.
2. No saved lines (empty billing reader), `require_items=1`: 200, body `withheld` is true, `items_listed` is false, `note` equals the rendered print note text, body has no `html` key, the auditor holds zero prints, `Cache-Control` contains `no-store`.
3. Saved lines whose sum differs from the total, `require_items=1`: same as 2. A line with a null fee also gives the same result.
4. Same total-only data without `require_items`: 200, non-empty `html` containing the total, `items_listed` false, `note` non-empty, no `withheld` key, one audited print (today's behaviour).
5. `require_items` other than the exact string `1` (for example `0`, empty, `true`) behaves as absent (case 4).
6. `require_items=1` with a bad CSRF token or GET: same refusal as today (status and `{"state":"invalid"}` body), zero prints, a refusal event recorded; likewise with no active encounter, a foreign claim, a BLOCKED claim (409): the refusal comes before any withheld answer, so `require_items` never bypasses a guard.
7. The withheld response body contains no patient name, facility or fee line text (the name fixture value is absent from `$response->getContent()`).
8. The existing assertions in `PatientEstimate*Test` and `PanelDomHooksTest` still hold unmodified.

Template:
9. Rendering `result_panel.html.twig` for a printable result gives exactly one `.omnisyn-print-estimate` button whose `data-omnisyn-print-confirm` is non-empty, contains the phrases "not saved" and "Print anyway", and is HTML-attribute-escaped; its existing `data-omnisyn-print-error` and `data-claim-ref` are unchanged. `TwigTemplateCompilationTest` passes.

JS (Jest, jsdom, `window.confirm` mocked with `jest.fn()`):
10. Button has a confirm attribute; first print POST to `print.php` carries `require_items=1`, `action=print`, the CSRF token, the claim ref (and `claim_type` when the toolbar has one).
11. Response `{withheld:true, items_listed:false, note:N}`: `window.confirm` is called once with the attribute text; `.omnisyn-print-status` text is N; no frame is created before the answer.
12. Confirm returns false: exactly one POST was made, no iframe, `print` never called, status text still N, button not disabled.
13. Confirm returns true: a second POST to `print.php` without a `require_items` field; when it answers `{html, items_listed:false, note:N}` one frame is created and printed once and the status is N; when it answers `{html, items_listed:true, note:''}` (saved in between) it prints and the status is `''`.
14. First response `{html, items_listed:true, note:''}`: `confirm` is never called, one POST, one print (today).
15. Button without the confirm attribute (or empty): no `require_items` is sent, `confirm` never called, behaviour identical to the current tests (all existing print tests in `tests/js/omnisyn-result-panel.test.js` pass unchanged).
16. A failed first or second request (network error, 4xx/5xx, 200 with neither `html` nor `withheld`) prints nothing, shows the `data-omnisyn-print-error` text, and re-enables the button; the note text is inserted as text (an `<img>` note shows as text, no element).
17. `npx eslint` on the changed JS exits 0.

Manual, by the orchestrator on a fresh throwaway OmniSyn plus OpenEMR stack (AGENTS.md steps 1-6, `demo_clerk`, headless Chromium via playwright-core; use a new patient/visit per scenario because a patient has one visit a day; stub `window.print` on the printout frame or count print dialogs via the frame load; read audit rows from the OpenEMR log table through phpMyAdmin or SQL on the throwaway DB):
- M1: fee sheet with a priced result but not saved: click print: confirm dialog appears with the new text; the note is visible under the button.
- M2: M1 then Cancel: no frame, no print, zero new print audit events (count of print events unchanged), note still visible.
- M3: M1 then OK: print frame appears and print is called once; exactly one new print audit event; note visible.
- M4: fee sheet saved so the lines sum to the OmniSyn total: click print: no confirm, printout lists the items, one audit event.
Tear everything down afterwards (AGENTS.md step 6) and report what was not exercised.

## 4. File ownership

Engineer (product source only):
- `M/src/Web/PrintController.php` (the `require_items` branch; no signature change)
- `M/public/js/omnisyn-fee-sheet.js` (`printEstimate`; no new global)
- `M/templates/omnisyn/result_panel.html.twig` (new attribute)
- Optional: one-line note in the module docs if it documents the print endpoint, under `docs/omnisyn/` only if it describes the print button (the walkthrough README does not).
The engineer may not edit anything under `tests/`, fixtures, `jest.config.js`, `phpunit*.xml`, `eslint.config.mjs`, or `docs/work/`, and must not read any `acceptance/` tests.

Tester (tests/fixtures only): `tests/Tests/Isolated/Modules/OmniSyn/**` (new Acceptance tests; `Support/PrintRig.php` helper additions if needed), `tests/js/omnisyn-result-panel.test.js` or a new `tests/js/omnisyn-print-confirm.test.js` (must match the `testMatch` in `jest.config.js`), Twig render fixtures only if one is found to include the panel template. No product source.

Planner: only this file.

## 5. Invariants at risk

- Audit truthfulness: a print event is written only by the request that renders the document; guarded by criteria 2, 3, 12 (zero audits when withheld/cancelled).
- ACL/CSRF: no new action; the withheld branch sits after all existing guards; criterion 6.
- Clinical/patient data: withheld body carries no name or lines; criterion 7. Nothing new sent to OmniSyn (the claim is still only re-read).
- Core/module boundary: all changes are inside the module; no core file touched.
- Request input: read through `$request->request` (`getString`), no superglobals. `declare(strict_types=1)` already present; no `mixed`; no new baseline entries; no `\Throwable` catch added.
- Output: still a `JsonResponse`; the note and confirm text are plain text set via `textContent` / `confirm()`, attribute rendered with `xla` (escapes for attributes and translates).
- Not a breaking change: no public constructor or method signature changes; the new field is optional and ignored by callers that omit it; the JSON gains keys only on the new branch. Conventional commit without `!`.

## 6. Risks and open questions

- CSRF token single use: to be confirmed by the engineer in `RequestGuard`/`AccessGate::csrfValid`; if it is consumed per request, the second POST must use a refreshed token. Not assumed.
- `window.confirm` blocked or suppressed in an iframe (the fee sheet may run inside a tab frame): the existing demo dropdown already uses it, but the browser check M1 must show it appears in the real tab. If a browser returns false silently, the clerk cannot print total-only; flag if seen.
- Wording of the confirm text is a proposal from the brief; the user may want different words.
- A total-only printout with the sheet saved but the totals legitimately different will also confirm every time (by design of option 1).
- No question blocks the work.

## 7. Gate commands (throwaway Docker; no openemr-cmd, no host PHP)

`IMG=openemr/openemr:latest@sha256:31384b818bb4afec3abd6a2cbcf8531104e7f11f190f9ffcb3832f1f43246001`; `run() { sudo -n docker run --rm --user "$(id -u):$(id -g)" -e COMPOSER_HOME=/tmp/c -v "$PWD":/w -w /w --entrypoint sh "$IMG" -c "$1"; }`

- `run 'vendor/bin/phpcs <changed php files>'`
- `run 'vendor/bin/phpunit -c phpunit-isolated.xml --filter OmniSyn'` (and the Twig compilation test: `--filter TwigTemplateCompilationTest`)
- `run 'php -d memory_limit=-1 vendor/bin/phpstan analyse --no-progress --error-format=raw'` (full codebase, background, ~5 min; no new baseline entries)
- `run 'php -d memory_limit=-1 vendor/bin/rector process --dry-run --no-progress-bar'`
- php syntax: `run 'php -l <changed php files>'`; spelling: codespell via the same image if present
- JS (host Node, JS changed so required): `npm ci --ignore-scripts && npx eslint interface/modules/custom_modules/oe-module-omnisyn/public/js/omnisyn-fee-sheet.js tests/js/<changed test>.js && npx jest tests/js/omnisyn`
- Lane check per round: `npm run check:lane -- --role <engineer|tester|planner> --base <sha>`
- Live scenarios M1-M4 after the gates, then teardown.
