# Plan: OmniSyn result panel redesign and patient printout

Module root (M): `interface/modules/custom_modules/oe-module-omnisyn/`. Two mock-ups: (A) on-screen panel, SI-09 Oncology multi-bucket; (B) patient-facing printout "Your bill, before treatment". Two deliverables, one task. User decisions already taken: the patient name is shipped on the printout (server-side, print response only); the estimate number is `claim_ref` with an `[Estimate no.]` fallback; the bill items are read from the saved fee sheet.

## 1. Goal and non-goals

**Goal.** (A) After "Check with OmniSyn" the panel follows mock-up A and the brand spec. (B) "Print patient cost estimate" produces a printout following mock-up B. Every element comes from data the module really has. Absent data is omitted or shown as a visible placeholder (stated per field), never invented, and a figure is never made to match another.

**Non-goals.** No change to the OmniSyn API contract, `ResponseDecoder`, DTOs, client, outbox or events. Nothing from the fee sheet billing rows, and no patient name, is ever sent to OmniSyn: the request mapping (`FeeSheetLine`, `FeeSheetPostParser`, `FeeSheetMapper`, `EncounterGateway`) is not touched. No change to blocking, save gating or confirm/continue. No persistence of checklist ticks. No runtime network fonts. No core OpenEMR edits, no schema change. Recapturing walkthrough screenshots is out of scope. Not redesigning the toolbar, `badge.html.twig`, `tasks.html.twig` or settings.

## 2. Data inventory

| Element | Available? | Source / degradation |
|---|---|---|
| Status, SI id | yes | `status`, `siTemplate`. SI name: NO, omit |
| One-line message | partly | first advisory `message`, else first blocking `reason`, else omit |
| Bill total, patient share | yes (nullable) | `settlement.total`, `settlement.cash`; null is "Not assessed" |
| Per-payer amounts | fixed buckets | `corp`, `subsidy`, `ip`, `medisave`, `cash` |
| Plan id, step, "what counter does", engine payer order | NO | omit those columns |
| Advisory chips | yes | `advisories[].code` |
| Checklist | partly | `advisories[].checklist` only; none means omit the card |
| Encounter date, claim type | yes | snapshot `serviceDate`, `claimType` (omit if null) |
| Patient token | yes | `PatientTokenFactory`. Never the name on screen |
| Response time | module-measured | elapsed time of `validate` via the injected clock; omit if absent |
| Print: clinic name | yes | OpenEMR `facility` row of `EncounterHeader::facilityId`; empty means omit line |
| Print: clinic address, phone | yes if set | facility fields; empty means the visible placeholder `[Clinic address] · [Phone]` |
| Print: estimate number | yes | `claimRef` labelled "Estimate no."; missing means the placeholder `[Estimate no.]` |
| Print: date | yes | encounter service date; null means today from the injected clock; "15 December 2026" style, translatable |
| Print: patient name | yes | `patient_data` fname + lname for the session pid, server-side (section 4) |
| Print: description after the name | NO | omit; the line is "For <name>" or "For <name> · <claim type label>" |
| Print: bill items (description, fee) | yes, saved lines only | `billing` rows (section 4) |
| Print: payer rows with plain sub-line | labels only | fixed, translatable per bucket: corp "Your employer's plan / Employer benefit"; subsidy "Government assistance"; ip "Your insurance plan"; medisave "Your MediSave"; plus "You". Plan product names and cap text are not in the data and are not shown. Only buckets with an assessed amount above 0 are listed, plus the "You" row always |
| Print: disclaimer, signature, date lines | static | module-authored, translatable |
| Print: footer tagline | static | logo asset NOT in the repo (see Logo) |

## 3. Design: on-screen panel (A)

**View model.** `Web/PanelContext` (final readonly: `?string encounterDate`, `?string patientToken`, `?string claimType`, `?int responseMs`) is built by `CheckController` (snapshot, token factory, clock around `client->validate`) and passed as a new optional third argument of `ResultPresenter::present()`, so two-argument callers still work. `Web/PanelViewModel` (pure) derives from `ClaimResult` + context: status key/label (STATUTORY_OVERRIDE shown "STATUTORY OVERRIDE"; UNPRICED keeps "NOT PRICED", neutral grey), bucket rows, segments, message, flat de-duplicated checklist, chips.
- Money text exactly as returned: no rounding, no thousands separator; "S$" is a separate span; null "Not assessed"; 0 is "0".
- Segments: assessed buckets above 0 in fixed order. Width = value / sum of segments, 2 decimals, last segment takes the remainder so widths sum to 100.00. Arithmetic is used only for widths.
- Total row and card bill both print `settlement.total` as returned; "Known total" and "Prevented leakage" rows stay below it.

**Twig.** Rewrite `templates/omnisyn/result_panel.html.twig` in place; keep the root `<div class="omnisyn-panel ... omnisyn-result omnisyn-status-X" data-omnisyn-state="checked" data-omnisyn-status="X">` and every hook JS/tests use (`omnisyn-blocking-dialog`, `omnisyn-go-back`, `omnisyn-confirm`, `omnisyn-confirm-box`, `omnisyn-continue`, `omnisyn-refresh-claim`, `omnisyn-refresh-tasks`, `omnisyn-tasks`, `omnisyn-item-code` + `data-omnisyn-item-code`, `omnisyn-err-code(s)`, `omnisyn-advisory`, `omnisyn-advisory-banner`, `omnisyn-settlement`, `omnisyn-not-assessed`, `omnisyn-amount`, `omnisyn-unpriced`, `omnisyn-hitl`). New elements use new `omnisyn-` classes. Everything through `|text`/`|attr`/`|xlt`; no `|raw`; no PHP output.

**Sections.** App bar (symbol or wordmark, then only present parts of date, token, claim type, response time); result card (pill, SI id, message, Bill, "Patient pays"); split bar (`role="img"`, aria-label, `data-omnisyn-segment`); payer table (payer and amount only; total row); chips (one per advisory code; banner text stays); counter checklist (one checkbox per entry; "Mark checklist complete" disabled until all ticked, then sets `data-omnisyn-checklist-complete="1"`, local only, no effect on save gating or the confirm checkbox; "Print patient cost estimate" shown when checked and not BLOCKED or UNPRICED). BLOCKED keeps the blocking dialog.

**Style.** `public/css/omnisyn.css`, every selector prefixed `.omnisyn-`. Brand colours as CSS custom properties on `.omnisyn-panel` (navy #02254A, teal #0487A0, red #DC181C, mist #EAF4F7, page #F6FAFB, line #D5E3E9, text #0F2238, muted #4A6274; CLEARED #0487A0, ADVISORY #B26A00, BLOCKED #DC181C, REFERRED #5B5F97, STATUTORY OVERRIDE #2D5C8A; filled pill with white text via `omnisyn-pill--<status>`). Body 14px; table headers 12px uppercase with letter spacing. Stacks to one column below about 640px (fee-sheet frame).

**Fonts.** None vendored and OpenEMR may be offline: stacks only. Headings/wordmark `"Montserrat", "Segoe UI", system-ui, sans-serif`; body `"Inter", system-ui, -apple-system, "Segoe UI", Roboto, sans-serif`. No `@import`, no remote `@font-face`. Rejected: bundling WOFF2 (licence decision), CDN (offline, privacy).

**Logo.** No OmniSyn logo asset in the repo. Engineer uses user-supplied SVGs at `M/public/img/`. Until supplied: text wordmark "OMNISYN" + red "SG" (Montserrat 800), no symbol; the printout footer shows only the tagline text.

## 4. Design: patient printout (B)

**Opening.** No print code exists today. The button posts (CSRF token, `action=print`, `claim_ref`) to a new endpoint `M/public/print.php` handled by `Web/PrintController`. It returns JSON `{html, items_listed, note}` where `html` is a complete standalone document rendered from `templates/omnisyn/patient_estimate.html.twig`. JS loads `html` into a hidden same-origin iframe (`srcdoc`), calls `contentWindow.print()` once loaded, removes the iframe on `afterprint` (with a timeout fallback), and shows `note` (if any) in the panel status area. Chosen over `@media print` on the fee sheet (panel is inside the form; the name must not be in the on-screen DOM) and over `window.open` (popup blockers).

**Controller flow.** Same `denyCheck` guard and session pid/encounter as `CheckController` (pid never from the request); `client->getClaim(actingUser, claimRef)`; refuse (JSON error with a generic message, no exception text) when pid/encounter/claim ref are missing, the claim does not belong to the open encounter (same `encounter_ref` rule as refresh), status is BLOCKED or UNPRICED, or the client returns `Skipped`. Reads facility, patient name and billing lines from OpenEMR with injected readers, renders, sets `Cache-Control: no-store`. Facility, name and billing data stay in this response only: never in OmniSyn request bodies, logs, outbox, the check JSON or the panel.

**Patient name (decided: ship).** `PatientNameReader` (interface + `QueryUtils` implementation, SQL in a `<<<'SQL'` nowdoc) reads `fname`, `lname` from `patient_data` for the session pid. Empty or unreadable falls back to the patient token plus a blank "Patient name: ______" line. Risks and guards: HTTP caching (no-store); leaking into on-screen JSON (separate endpoint, `PanelViewModel` has no name field); sent upstream (criterion 19 captures the fake client's bodies); unaudited PHI read (one audit event for the print, written without the name, using OpenEMR's audit logger).

**Bill items from the fee sheet (decided).**
- Source: `BillingLineReader` (new interface + `QueryUtils` implementation, `<<<'SQL'`) selects `billing` rows with `pid = ?`, `encounter = ?`, `activity = 1`, joined to `code_types` on `code_type` with `ct_diag = 0` (diagnosis lines carry no bill item), ordered by `id`. Columns: `code_type`, `code`, `modifier`, `units`, `code_text`, `fee`. Only saved rows exist in `billing`, so lines typed on the open fee sheet but not saved are never listed. Billed and unbilled saved lines are both listed. The reader is separate from `EncounterGateway` (whose class comment says fees are never selected, and stays true) and carries its own value object `BillItem`; `FeeSheetLine` is not touched.
- Presentation: one printed row per billing row, in id order, description = `code_text`, or the code (plus modifier) when `code_text` is empty; amount = `fee` as stored (that is the line total; units are not multiplied again). No grouping by drug or merging: `billing` has no drug or category link, and the mock-up's "Pembrolizumab (lung cancer)" style names exist only as `code_text`. Rejected: grouping by code (hides lines), inventing a cancer-services roll-up.
- Relation to `settlement.total`: the printed `Total bill` row is always `settlement.total` as returned. The module compares, in integer cents, the sum of the item fees with `settlement.total` for a check only; the sum is never printed. Rule (recommended and chosen): list the items only when the cent sums are equal. When they differ, there are no saved lines, a fee is null or negative, or the total is null, the section shows just the single "Total bill" row (no items), and the JSON carries `items_listed: false` plus a `note` that the panel shows to the clerk, for example "Items not listed: the saved fee sheet total differs from the OmniSyn bill. Save the fee sheet and check again." Rejected: items plus a visible difference note on the patient handout (it prints an unexplained discrepancy to the patient, and a clerk could hand it over unread); silently padding or rescaling (fakes a match).
- Why differ is expected: unsaved fee sheet, fee-sheet prices versus engine band pricing, rounding. The fallback is therefore a normal path, not an error.
- Memory of the old statement: the README currently says "Every rule, cap and amount comes from OmniSyn" and the module "only transports, authenticates and displays". Change both: the settlement, payer split and bill total still come only from OmniSyn; the patient printout additionally lists saved fee-sheet items, the facility and the patient name read from OpenEMR and shown only in the printout, never sent to OmniSyn. `docs/MAPPING.md` (what is sent) stays true and gets one line saying fees are never read for the request. `EncounterGateway`'s class comment stays accurate because the new reader is a different class.
- Existing tests that pin "no fees reach OmniSyn" and must still pass unmodified: `FeeSheetMapperTest::feesAndIdentifiersFromTheSnapshotNeverLeak` (reflection over `FeeSheetLine` properties; a fee property added there would break it), `FeeSheetPostParserTest` ("prices are never read"), and the mapping/body allow-list tests (`BodyAllowList`). The engineer therefore must not add money to `FeeSheetLine`, `FeeSheetPostParser`, `FeeSheetSnapshot` or `EncounterGateway`.

**Layout (mock-up B), `patient_estimate.html.twig` + `public/css/omnisyn-print.css`, prefix `omnisyn-est-`.**
1. Banner "WHOSE VIEW: PATIENT" with "Printed at the counter by the clinic and handed to the patient. Not an app.": review annotation, visible on screen preview only, `display:none` in print.
2. Header: clinic name, address/phone line, right side "Estimate no." and date.
3. Heading "Your bill, before treatment"; "For ..." line.
4. Navy box "You pay today": `S$` + `settlement.cash` as returned. Sentence by value, no new arithmetic: cash `0` gives "Your plans and government assistance cover the full bill of S$<total>. Nothing is billed to you later for this visit."; cash above 0 gives "Your bill is S$<total>. The table below shows who pays what, and what you pay today."; cash null gives "Not assessed" and no sentence.
5. "What the bill is for": item/amount header; item rows when listed (rule above); always the "Total bill" row.
6. "Who pays what": payer/pays header, rows per section 2, final teal "You" row with the cash amount.
7. Disclaimer, "Patient signature: I have read this estimate" line, "Date" line.
8. Footer: logo symbol (if supplied) and "Checked by OmniSyn SG. Health in sync. Live in balance."

**Print CSS.** `@page { size: A4 portrait; margin: 14mm; }`. In `@media print`: white background; `-webkit-print-color-adjust: exact; print-color-adjust: exact;` on `.omnisyn-est` so navy box, mist headers and teal "You" row keep colour; `break-inside: avoid` on tables, box and signature block; body 11pt, headers 8.5pt uppercase; borders `#D5E3E9`; the page fits one A4 sheet for a normal number of lines (many lines may flow to a second page, rows not split). Screen preview shows the banner and a card on `#F6FAFB`.

**Escaping.** `|text`/`|attr`/`|xlt`, no `|raw`; facility fields, name, `code_text`, code, modifier and claim ref come from storage or the API and are escaped.

## 5. Ownership and steps

**Engineer may edit** (only under `M/`): `src/Web/PanelContext.php`, `PanelViewModel.php`, `PrintController.php`, `PrintViewModel.php`, `src/Patient/PatientNameReader.php` + `QueryUtilsPatientNameReader.php`, `src/Print/` (new: `BillingLineReader` + `QueryUtilsBillingLineReader`, `BillItem`, `FacilityReader` + implementation), `src/Web/ResultPresenter.php`, `CheckController.php`, `src/ServiceFactory.php` (wiring), `public/print.php`, both templates, `public/css/omnisyn.css`, `public/css/omnisyn-print.css`, `public/js/omnisyn-fee-sheet.js`, `public/img/**` (supplied assets only), `README.md`, `docs/MAPPING.md` (one line). May add unit tests for new classes as new files under `tests/Tests/Isolated/Modules/OmniSyn/`, never editing existing ones. Must not edit `FeeSheetLine`, `FeeSheetPostParser`, `FeeSheetSnapshot`, `FeeSheetMapper`, `EncounterGateway`, `BodyAllowList`, `src/Client/**`.

**Tester may edit** only `tests/**`: new `tests/js/omnisyn-result-panel*.test.js`, `tests/Tests/Isolated/Modules/OmniSyn/**` (incl. `acceptance/`), and existing structure-pinning tests the redesign intentionally changes (`ResultPresenterErrCodesTest`, `FormStylingContractTest`, `fixtures/baseline/omnisyn/result_panel.html.twig`, `ResultPresenterTest`, `NumbersExactTest`), keeping their behavioural assertions (status decides blocking, API order, null is "Not assessed", numbers exact, hooks present). The no-fees tests named in section 4 are left as they are. The tester does not read the engineer's report.

**Off limits to both:** `docs/omnisyn/walkthrough/**`, `src/`, `library/`, `interface/` outside `M/`, `sql/`, `.claude/**`, configs.

## 6. Acceptance criteria

Panel tests render with `ResultPresenter` + `TwigFactory::create()` and fixture claims; JS tests use Jest/jsdom; printout tests render `patient_estimate.html.twig` or call `PrintController` with fakes for client, name, facility and billing readers.

**On-screen panel**
1. One `.omnisyn-panel` with `data-omnisyn-state="checked"` and `data-omnisyn-status` equal to the status, for all six statuses.
2. For CLEARED, ADVISORY, BLOCKED, REFERRED, STATUTORY_OVERRIDE there is one `.omnisyn-pill--<status>` with the status label ("STATUTORY OVERRIDE" for the last), and `omnisyn.css` gives it background #0487A0, #B26A00, #DC181C, #5B5F97, #2D5C8A respectively with white text (CSS parsed and compared). UNPRICED shows "NOT PRICED" in a neutral pill.
3. For an SI-09 fixture the card shows "SI-09" from `si_template`, no SI name, and Bill/"Patient pays" equal the fixture `settlement.total` and `settlement.cash` digits.
4. Message equals the first advisory `message`; no advisory and no blocking item: no message element.
5. App bar shows date, token, claim type, response time when supplied; a null part and its separator are absent; "OMNISYN" and a red "SG" element present; a distinctive patient name set on the demo patient appears nowhere in the HTML.
6. Split bar: corp 2000, medisave 19, ip 361, cash 0, subsidy 1120 gives four segments (zero/null buckets absent), widths proportional within 0.01 and summing to exactly 100.00. All buckets zero or null: no bar.
7. Payer table: one row per assessed bucket (null shows "Not assessed"); total row text equals the card bill and `settlement.total` exactly; no step, plan id or "what the counter does" column.
8. Numbers exact: 3500 not 3,500; 12.5 not 12.50; null gives "Not assessed" once per null amount; 0 never does.
9. Chips: advisories `MAF-APPLIED` and `CAP-EXCEEDED` give two chips in API order; none, no chips container.
10. Checklist: entries render as that many unticked checkboxes in API order, duplicates collapse; none means the checklist card and both buttons are absent; "Mark checklist complete" is disabled until all ticked, then sets `data-omnisyn-checklist-complete="1"` and leaves `.omnisyn-confirm`/`.omnisyn-continue` untouched.
11. Gating unchanged: ADVISORY has unticked `.omnisyn-confirm` and a disabled `.omnisyn-continue`; BLOCKED has `.omnisyn-blocking-dialog[role=alertdialog]` with `.omnisyn-go-back`; REFERRED does not block; `blocks`/`needs_confirm` are identical to before for every status; two-argument `ResultPresenter::present($outcome, $notes)` behaves as before. Existing `tests/js/omnisyn-fee-sheet*.test.js` pass unmodified.
12. Escaping: advisory message/code/checklist entry, blocking reason, `siTemplate` and claim type containing `<script>x</script>` and `"` appear as escaped text/attributes; no data-born `<script>` element.
13. CSS scope: every selector in the new `omnisyn.css` and `omnisyn-print.css` rules starts with an `.omnisyn-` class (except inside `@page`); no rule on `body`, `html`, `table`, `.btn`, `.alert`; no `@import`, no `url(http`; font-family lists start with Montserrat (headings) or Inter (body) and end in a generic family.
14. No `http://` or `https://` in any `src`, `href` or `style` of the rendered panel or printout.

**Patient printout**
15. The print button (jsdom, `fetch` mocked, `print` mocked on the created iframe) posts `action=print`, the CSRF token and `claim_ref`, loads the returned `html` into an iframe, calls print once, removes the iframe afterwards, and shows `note` in the status area when it is non-empty. The on-screen panel HTML never contains the patient name.
16. Sections present, in order: banner text (screen only), clinic name, estimate number and date, heading "Your bill, before treatment", the "For ..." line, the "You pay today" box, "What the bill is for" with a "Total bill" row, "Who pays what" with a final "You" row, the disclaimer, a "Patient signature: I have read this estimate" line, a "Date" line, and the footer "Checked by OmniSyn SG. Health in sync. Live in balance."
17. Consistency: "You pay today" equals `settlement.cash` as returned and equals the "You" row; "Total bill" equals `settlement.total` as returned and equals the bill figure in the box sentence; each payer row equals its settlement bucket as returned; null or 0 buckets have no payer row; no figure appears that is not in the fixture. Cash null: box shows "Not assessed", no sentence.
18. Placeholders: no facility address/phone gives the literal `[Clinic address] · [Phone]`; no claim ref gives `[Estimate no.]`; no facility name gives no clinic-name element; no claim type means the "For" line ends after the name.
19. Name: reader returning "Tan Siew Lan" puts it in the "For" line; reader returning null or empty gives the token and a blank "Patient name" line and no other name. The captured OmniSyn request bodies (fake client), the `check` JSON and the outbox rows never contain the name, any billing `code_text`, or any fee; the print response has `Cache-Control` containing `no-store`; one audit event for the print exists without the name in its text.
20. Refusals: BLOCKED, UNPRICED, `Skipped`, missing pid/encounter/claim ref, or a claim whose `encounter_ref` is not the open encounter return a generic error with no stack trace, exception message or name; a request failing the access guard returns the same denial as `check.php`.
21. Print CSS: `omnisyn-print.css` contains `@page` with `size: A4` and a margin; in `@media print`, `print-color-adjust: exact` (and the `-webkit-` form) on `.omnisyn-est`, `break-inside: avoid` on the tables, and the banner hidden.
22. Escaping: facility name/address, patient name, claim ref, `code_text`, code and modifier containing `<script>x</script>` and `"` render escaped; no data-born `<script>`.

**Items table (fee sheet)**
23. Query: with rows in `billing` (fake reader contract test plus one DB-backed or SQL-shape test) for the open pid/encounter, only `activity = 1` and non-diagnosis rows appear; rows of another patient or encounter, `activity = 0` rows and `ICD10`-type rows never appear; order is by `id`.
24. Match case: saved lines with fees 2000.00, 800.00, 700.00 and `settlement.total` 3500 give three item rows (description from `code_text`, fee as stored) plus the "Total bill" row showing 3500 as returned; `items_listed` is true and `note` is empty; no summed figure is printed anywhere that is not `settlement.total`.
25. Mismatch case: item fees summing to 3400.00 with `settlement.total` 3500 give no item rows, only the "Total bill" row with 3500, `items_listed` false, a non-empty `note`, and no text claiming equality. Same result with no saved lines, a null `settlement.total`, or a null or negative fee. A cent-level difference (3499.99 vs 3500) is a mismatch; 3500.00 vs 3500 is a match.
26. Unsaved lines: a fee sheet with extra lines typed but not saved (they are absent from `billing`) never appears; the printout reflects only the reader's rows.
27. Description fallback: empty `code_text` prints the code (plus modifier) instead; two rows with the same code print two rows; no grouping, no units multiplication (a row with units 3 and fee 600 prints 600).
28. No fee, `code_text` or billing value appears in any request the module sends to OmniSyn: the existing `FeeSheetMapperTest`, `FeeSheetPostParserTest` and `BodyAllowList` tests pass unmodified, and `FeeSheetLine` has the same properties as before.
29. README: the statement "Every rule, cap and amount comes from OmniSyn" and "only transports, authenticates and displays" no longer appear unqualified; the README states that the printout lists saved fee-sheet items, facility and patient name read from OpenEMR and never sent to OmniSyn (file content check).
30. Gates in section 7 exit 0, no new PHPStan baseline entries, every new PHP file has `declare(strict_types=1)`.

## 7. Gates (orchestrator, throwaway Docker per AGENTS.md)

`openemr-cmd psr12-report`, `phpstan` (full codebase), `rector-dry-run`, `php-parserror`, `codespell`, `npm run lint:js`, `npx jest tests/js/omnisyn`, `phpunit-isolated --filter OmniSyn`, then `unit-test`, `services-test`, `api-test`. Lane check per role with `--base`. Twig compile tests under `tests/Tests/Isolated/Common/Twig` pass with the new templates.

## 8. Invariants at risk

- No direct output / escaping: Twig only, no `|raw` (criteria 12, 22). The endpoint returns a `JsonResponse`.
- Module/core boundary: all work under `M/` (ownership, lane check).
- Exact numbers; null is "Not assessed" (criteria 8, 17); item sums are compared, never printed or substituted (24, 25).
- Clinical/PHI privacy: name, fees and `code_text` never leave OpenEMR (19, 28); no-store; audited read.
- Constructor and clock injection: elapsed time and fallback date use the module clock; readers injected; no `new DateTime`/`microtime()` in logic.
- Request input through Symfony `Request`; pid/encounter from the session gate, never from the request.
- `QueryUtils` and `<<<'SQL'` for the three new reads (facility, name, billing); no schema change.
- ACL: print uses the same access guard as check (criterion 20).
- PHPStan level 10, strict types, no baseline additions (30). Catch blocks rethrow `\Throwable`/`\Exception`; no `$e->getMessage()` in output.
- i18n: new user-facing strings through `xlt`.

## 9. Risks and open questions (user decides)

1. **Logo and fonts.** No assets in the repo. Supply the symbol and full-logo SVGs; say whether Montserrat/Inter WOFF2 (OFL) may be bundled. Until then: text wordmark and font stacks.
2. **Still absent from every source:** SI name, payer plan product names, the treatment description, template-level checklist, plan ids and steps. Omitted in both deliverables although the mock-ups show them. Extending the OmniSyn API would be a separate task.
3. **Money format.** Mocks show "S$3,500"; the module rule is exact digits. Plan: "S$" prefix, no thousands separator. Confirm. (Item fees print as stored, for example `2000.00`; the mock-up shows `S$2,000`. Same decision applies.)
4. **Item list will often fall back to the Total row** when the fee sheet is unsaved or its prices differ from the engine's band price (the demo seeds band codes with their own fees). That is by design; tell clerks to save first. Confirm the recommended fallback over "items plus difference note".
5. **"You pay today"** is taken from `settlement.cash`; the "WHOSE VIEW: PATIENT" banner is hidden on paper. Confirm.
6. **"Mark checklist complete"** is local only. Should it be recorded or required before Save?
7. **UNPRICED** has no spec colour (neutral grey, "NOT PRICED"); no printout for UNPRICED or BLOCKED.
8. **Not verified here:** iframe printing may be blocked in kiosk browsers (fallback: new tab); an inline `style` width may hit a CSP (fallback: `data-omnisyn-width` applied by JS, criterion 6 then reads it); one-page fit and colour fidelity need a real print preview; the audit event class and ACL section for a patient-record read must be chosen from `docs/architecture/` by the engineer.
9. **Stale artefacts.** Walkthrough screenshots and the old baseline fixtures describe the old panel; screenshots out of scope, tests updated by the tester.
