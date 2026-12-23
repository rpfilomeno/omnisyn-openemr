# Plan: make the OmniSyn result panel match the target design (checklist excluded)

Module root `M` = `interface/modules/custom_modules/oe-module-omnisyn/`. Branch `fix/omnisyn-panel-design-match`. Target: `tmp/design-ref/4.png` (whole panel), `5.png` (bar), `6.png` (table). Current: `docs/omnisyn/walkthrough/screenshots/05-s01-cleared-output.png`. The panel template is `M/templates/omnisyn/result_panel.html.twig`, its view model is `M/src/Web/PanelViewModel.php`, rendered by `M/src/Web/ResultPresenter.php`, styled by `M/public/css/omnisyn.css`. The patient printout (`patient_estimate.html.twig`, `omnisyn-print.css`, prefix `omnisyn-est-`) is a separate template and is not touched.

## 1. Goal and non-goals

**Goal.** After "Check with OmniSyn" the result panel looks like the target design: a settlement-instruction title with a subtitle line, Bill / Patient pays, a payer-sequence bar whose coloured segments are proportional to the payer amounts and use the same colours as the step circles, a four-column table (STEP, PAYER with a one-line description, WHAT THE COUNTER DOES, AMOUNT) with coloured step circles and coloured amounts, and an advisories chip row. Every element comes from data the module really receives or from a clearly marked static, translatable table. Nothing is invented: where the API gives no data, the element is omitted or shown as a dash, and the choice is listed in section 6 for the user.

**Non-goals.** The counter checklist from the design is not implemented (see 2.4); the existing checklist code and the Print button are left exactly as they are. The design-mock annotations ("WHOSE VIEW: CLINIC BILLING CLERK" pill, "Novena Cancer Centre . counter 2", "For the build team" note) are not implemented. No change to save gating, confirm/continue, the blocking dialog, the patient printout, the request mapping, outbox, events, settings, the toolbar. No core OpenEMR edit, no schema change. Walkthrough screenshots in `docs/omnisyn/walkthrough/` are not recaptured here (a later refresh does it). No remote fonts. No OmniSyn API change.

## 2. Differences current vs target, and what each needs

### 2.1 Differences (from the pictures)

| # | Area | Current (05 output) | Target (4/5/6.png) |
|---|---|---|---|
| D1 | Title | pill + bare "SI-01" | pill + "Settlement instruction SI-09 . <name>" (large, bold), subtitle sentence under it |
| D2 | Subtitle | none for CLEARED (no advisory) | one sentence under the title |
| D3 | Figures | "Bill / Patient pays", bare digits like `S$2200` | same layout, digits grouped `S$3,500` |
| D4 | Bar | one heading-less bar, segments in 5 bucket colours, no caption, square ends | caption "PAYER SEQUENCE: BILL IN THIS ORDER", rounded bar, white 1 px gaps, MAF as a first grey segment, colours equal to the step circles |
| D5 | Table columns | PAYER, AMOUNT only | STEP, PAYER, WHAT THE COUNTER DOES, AMOUNT |
| D6 | Rows | Corporate, Subsidy, Insurance, MediSave, Cash, then Total, Known total, Prevented leakage | MAF row (when applied), then payers; each with a number circle, name and a grey one-line description; footer "Total accounted for" |
| D7 | Amounts | plain black bare digits | `S$` prefix, coloured by payer (MAF grey, employer navy bold, shield teal, MediSave amber, cash red) |
| D8 | Chips | one chip per advisory, duplicates repeated | one chip per distinct code, "x2" when repeated, amber pills |
| D9 | Right column | Print box only (checklist hidden when none) | checklist card (out of scope) above the Print box and the privacy note |
| D10 | Header | wordmark text "OMNISYN SG" | symbol + wordmark (logo asset not in repo: unchanged, see risks) |
| D11 | Annotations | none | "WHOSE VIEW" pill, facility/counter text, "For the build team" note: mock-up annotations, not product |

Decision on D11: not implemented. They explain the mock to a reviewer (a role label, a hard-coded clinic name, a note addressed to developers); the module has no counter id, the facility name would be new data on screen, and the note describes the deck, not the clerk's task. Decision on D9: leave existing checklist rendering untouched (it already appears only when advisories carry checklist entries); add nothing; remove nothing.

### 2.2 What the API returns for each element

Source of truth: `/home/ubuntu/workspace/omnisyn-poc-local/src/packages/contracts/src/claims.ts` (ValidateResponse), fixture `packages/engine/test/fixtures/oracle-responses.json` (scenario S31, SI-09), and the module decoder `M/src/Client/ResponseDecoder.php`.

| Element | In the response? | Decoded by the module today? | Plan |
|---|---|---|---|
| SI id ("SI-09") | yes, `si_template` | yes | show in the title |
| SI name ("Oncology multi-bucket") | NO (no name anywhere in API source or contract) | n/a | omit the name; title is "Settlement instruction SI-09". Open question Q1 |
| Subtitle sentence | partly: advisory `message` / blocking `reason` | yes (`PanelViewModel::message`) | keep the current rule (first advisory message, else first blocking reason, else none). The design's sentence is hand-written and not in the data. Q2 |
| Bill, Patient pays | `settlement.total`, `settlement.cash` | yes | as now. With MAF see 2.3 |
| Per-payer amounts | `settlement.corp/subsidy/ip/medisave/cash` | yes | as now |
| MAF amount | `detail.maf_applied_sgd` (null/absent when none) | NO, `detail` is dropped | decode (2.3) |
| Gross incl. MAF | `detail.gross_before_maf` (S31: 3500 = 1120 + 2380) | NO | decode (2.3) |
| Plan id/name | `detail.ip_ceiling.plan_id`, `plan_name` (oncology only); `detail.employer_plan` (some types, nullable). Plan codes such as "CORP-MNC-01" or "POL-AIA-13" are only inside the `provenance` string, which the contract says to never parse | NO | decode the three fields leniently; show when present, omit otherwise |
| Step number | no field; the engine applies MAF then corp, subsidy, ip, medisave, cash (`engine/src/settlement-bar.ts` ORDER) | n/a | position in the displayed rows, counted from 1 |
| Per-payer description | no, except plan name above | n/a | see 2.5 |
| "What the counter does" | NO | n/a | static table by payer kind, see 2.5. Q3 |
| CDL check row (step 0, "pass") | NO (no pass/fail field; only INDICATION-AMBIGUOUS advisories) | n/a | omit the row. Q4 |
| Advisory chips | `advisories[].code` | yes | group duplicates |
| Server-built bar `settlement_bar` | yes, incl. MAF, widths 1 dp, small segments widened to 4% | NO | not used (rejected, see 3) |

### 2.3 Data change (module client, small)

`ClaimResult` gets a new trailing optional parameter `?ClaimDetail $detail = null` (existing constructor calls in tests stay valid). New `Client/Dto/ClaimDetail` (final readonly): `mafAppliedSgd`, `grossBeforeMafSgd` (`int|float|null`), `employerPlan`, `ipPlanId`, `ipPlanName` (`?string`). `ResponseDecoder::claim` fills it from the optional `detail` object leniently: a missing key or a value of the wrong type gives null and never throws (`detail` is a loose, optional object; a surprise in it must not turn a check into a contract fault). Money is kept as returned (no rounding).

Bill rule: when `mafAppliedSgd` is above 0 and `grossBeforeMafSgd` is not null, the card's Bill figure and the table footer "Total accounted for" show `grossBeforeMafSgd` (target shows 3,500 = what the clerk bills); otherwise `settlement.total` as today. The module still adds no money: both figures are values the API returned. With MAF applied, `settlement.total` (the claimable part, S31: 2380) is shown as a small "Claimable total" line under the table so no returned figure disappears. Q5.

### 2.4 Checklist

Out of scope as asked. No new checklist markup, no CDL check row, no "Mark checklist complete" changes. The right column keeps whatever the template renders today.

### 2.5 Static texts (module-authored, translatable with `xlt`, one place: a constant table in `PanelViewModel`)

Per payer kind, from the design wording and nothing else:
- Name: `maf` "MAF assistance"; `corp` "Employer plan" (+ " . <employerPlan>" when present); `subsidy` "Government subsidy"; `ip` "Shield plan" (+ " . <ipPlanId>" when present); `medisave` "MediSave"; `cash` "Patient cash".
- Description line (grey, under the name): `maf` "Taken off first, so it is never paid twice"; `ip` the `ipPlanName` when present; `corp` none; `cash` "Nothing left to pay" when the value is 0, none otherwise; others none. (Design lines such as "Specialist limit" or "Highest single listing, not the sum (S$200 headroom)" are plan- or claim-specific and not in the data: not shown.)
- "What the counter does": `maf` "Deduct before any payer"; `corp` "Submit with itemised bill"; `ip` "Submit balance + employer settlement letter"; `medisave` "MediSave form (MCAF)"; `cash` "Collect at counter"; `subsidy` a dash. These strings are the design's wording by payer kind; they are workflow instructions the engine does not confirm, hence Q3.

## 3. Design

All in `M`. Rejected alternatives are one line each.

1. **`Client/Dto/ClaimDetail` + `ResponseDecoder` + `ClaimResult` (optional last parameter)**: carries MAF, gross and plan names (2.3). Rejected: parsing `provenance` for plan codes (contract forbids it); decoding the whole `detail` (not needed).
2. **`PanelViewModel`**: rows become value objects/arrays with `key`, `step`, `label`, `description`, `counterAction`, `value`; MAF row first when MAF above 0; the other five buckets always listed as today (null stays "Not assessed", zero stays "0"). Step = 1-based position among displayed rows (so S31 reads 1 MAF, 2 employer, 3 shield, 4 MediSave, 5 cash, as in the design minus the omitted step 0). Segments: existing largest-remainder code extended with MAF as the first segment, weights = the returned amounts, basis = their sum, so widths are proportional and sum to 100.00. Chips: distinct codes in first-seen order with a count. Money display: new helper `S$` + integer part with "," grouping + the decimals exactly as returned (no rounding, no padding; 12.5 stays `12.5`). Rejected: using the API's `settlement_bar` (widens small segments to 4%, so widths are no longer proportional, and needs another DTO).
3. **`result_panel.html.twig`**: title "Settlement instruction" + SI id; subtitle `<p>`; bar with caption, `role="img"` and aria-label listing label and share; table with 4 columns and headers STEP / PAYER / WHAT THE COUNTER DOES / AMOUNT (`xlt`), step circle `<span class="omnisyn-step omnisyn-step--<key>">`, amount `<td class="omnisyn-amount omnisyn-amount--<key>">`; footer row; chips with `<span class="omnisyn-chip-count">x2</span>`. Escaping via `|text`/`|attr`/`|xlt`, no `|raw`. Keep the root element and every hook that JS and tests use (`omnisyn-panel`, `data-omnisyn-state`, `data-omnisyn-status`, `omnisyn-pill--<status>`, `omnisyn-bill`, `omnisyn-patient-pays`, `omnisyn-settlement`, `omnisyn-payer-row`, `omnisyn-total-row`, `omnisyn-amount`, `omnisyn-not-assessed`, `data-omnisyn-segment`, `data-omnisyn-width`, `omnisyn-chip`, blocking/advisory/confirm/continue/print/refresh hooks).
4. **`omnisyn.css`**: payer colours as custom properties on `.omnisyn-panel` used by the segment, the step circle and the amount of the same key (one definition each): navy, teal, amber and red from the existing brand set; `maf` a grey-blue sampled from `5.png`; `subsidy` has no colour in the design (Q6). Rounded bar, 1 px white gaps, `min-width` so a tiny segment stays visible, STEP column narrow, circles 24 px, description 12 px muted, amounts bold. Below about 640 px the table keeps STEP, PAYER, AMOUNT and drops the counter column's width into a second line (fee-sheet frame is narrow). Every selector starts with `.omnisyn-`.
5. **`public/js/omnisyn-fee-sheet.js`**: no change expected (no hook it reads changes). The engineer edits it only if a selector breaks.

## 4. Acceptance criteria

Panel tests render with `ResultPresenter` + `TwigFactory::create()` from fixture `ClaimResult` objects built from the recorded API bodies (S31 from `oracle-responses.json`, S01-like CLEARED, an unmodified two-argument `present()` call included); CSS checks parse `M/public/css/omnisyn.css`. Figures below are the fixture's own values, not constants in code.

1. Fixture S31 (corp 2000, subsidy 0, ip 361, medisave 19, cash 0, total 2380, `detail.maf_applied_sgd` 1120, `detail.gross_before_maf` 3500): the title text is "Settlement instruction SI-09" (exactly the fixture `si_template`), and no word of an SI name appears.
2. Same fixture: the table header cells are, in order, STEP, PAYER, WHAT THE COUNTER DOES, AMOUNT.
3. Same fixture: body rows in order MAF assistance, Employer plan, Government subsidy, Shield plan, MediSave, Patient cash; step circles read 1, 2, 3, 4, 5, 6 (position among displayed rows), each circle carrying the class of its payer key. Without `detail` (CLEARED S01 fixture) there is no MAF row and numbering starts at 1 on the employer row.
4. Same fixture: amount cells read `S$1,120`, `S$2,000`, `S$0`, `S$361`, `S$19`, `S$0` and carry `omnisyn-amount--<key>`; a null bucket reads "Not assessed" once and never `S$0`; a decimal fixture value 12.5 renders `S$12.5`, 1234.56 renders `S$1,234.56` (grouping only, digits never rounded or padded).
5. Same fixture: Bill figure and footer "Total accounted for" both read `S$3,500` (= `detail.gross_before_maf`); "Patient pays" reads `S$0`; a "Claimable total" line reads `S$2,380`. Fixture without MAF: Bill and footer equal `settlement.total` and no "Claimable total" line.
6. Bar: for the S31 fixture the bar contains exactly the segments with amount above 0 in order maf, corp, ip, medisave (4 `[data-omnisyn-segment]` elements); each `data-omnisyn-width` equals its amount / sum of the four amounts x 100 within 0.01 and the four add up to exactly 100.00; zero and null buckets have no segment; no assessed amount above 0 gives no bar. The caption text "Payer sequence: bill in this order" (displayed uppercase by CSS) precedes the bar; the bar has `role="img"` and an aria-label naming every segment with its percentage.
7. Colour link (CSS parsed): for each key maf, corp, ip, medisave, cash (and subsidy) the segment, the step circle and the amount of that key resolve to the same colour value; the five keys have five different values; step circle text and amount text each reach a contrast ratio of at least 4.5 to 1 against their background (white, or the circle fill) computed from the CSS values.
8. "What the counter does" cells for the fixture equal the strings of 2.5 by key (MAF "Deduct before any payer", employer "Submit with itemised bill", shield "Submit balance + employer settlement letter", MediSave "MediSave form (MCAF)", cash "Collect at counter"); the subsidy cell is a dash. Description lines: MAF row "Taken off first, so it is never paid twice"; shield row shows the fixture's `ip_ceiling.plan_name`, and the shield name carries `plan_id`, when present and neither when absent; cash row "Nothing left to pay" when cash is 0 and no description when it is above 0.
9. Chips: advisory codes INDICATION-AMBIGUOUS twice and MAF-APPLIED once give two chips in first-seen order, the first showing "x2"; no advisories give no chip container.
10. Subtitle: equals the first advisory message (or first blocking reason); with neither, no subtitle element. Message text is escaped.
11. Statuses: for CLEARED, ADVISORY, BLOCKED, REFERRED, STATUTORY_OVERRIDE and UNPRICED fixtures the panel renders with `data-omnisyn-status` equal to the status, the pill label as before ("STATUTORY OVERRIDE", "NOT PRICED"), and `blocks` / `needs_confirm` identical to before the change (BLOCKED still shows `.omnisyn-blocking-dialog[role=alertdialog]` with `.omnisyn-go-back`; ADVISORY keeps an unticked `.omnisyn-confirm` and a disabled `.omnisyn-continue`). `tests/js/omnisyn-fee-sheet*.test.js` and `omnisyn-print-confirm.test.js` pass with no edit.
12. Decoder: a response with `detail` absent, `detail` null, `detail.maf_applied_sgd` a string, or `detail.ip_ceiling` a list decodes without throwing and gives null for the affected fields; a response with the S31 `detail` gives 1120, 3500, "IP-AIA-BLITE", "HealthShield Gold Max B Lite". A body missing a required top-level key still throws `ResponseDecodeException` as before.
13. Escaping: advisory message and code, plan id/name, employer plan, `si_template` and claim type containing `<script>x</script>` and `"` appear escaped; no data-born `<script>` element.
14. Not implemented, checked by absence: the rendered panel has no text "WHOSE VIEW", "For the build team" or "counter 2"; no "Cancer Drug List check" row; no checkbox is added beyond what the existing advisory-checklist code renders (a fixture without advisory checklist entries has no `.omnisyn-checklist-card`).
15. CSS rules in the module stay prefixed (`.omnisyn-` on every selector, none on `body`, `html`, `table`, `.btn`, `.alert`), no `@import`, no `url(http`. No `http://` or `https://` in any `src`, `href`, `style` of the rendered panel.
16. The patient printout is unchanged: `patient_estimate.html.twig`, `omnisyn-print.css` and `PrintController` have an empty diff; the existing printout tests pass unmodified.
17. Gates exit 0: `phpcs`, full-codebase PHPStan with no new baseline entries, rector dry run, `php -l`, codespell, `npm run lint:js`, `phpunit-isolated --filter OmniSyn`, jest `tests/js/omnisyn*`, Twig compile tests. Every new PHP file starts with `declare(strict_types=1)`.
18. Live visual check (section 7) shows each listed scenario matching the target for the checks named there.

## 5. File ownership

**Engineer may edit** (only under `M/`): `templates/omnisyn/result_panel.html.twig`, `public/css/omnisyn.css`, `src/Web/PanelViewModel.php`, `src/Web/ResultPresenter.php` (only if the template needs a new variable), `src/Client/ResponseDecoder.php`, `src/Client/Dto/ClaimResult.php` (optional trailing parameter only), new `src/Client/Dto/ClaimDetail.php`, `public/js/omnisyn-fee-sheet.js` (only if a selector breaks), `README.md` and `docs/` of the module (a short note: panel layout and which fields feed it). May add new unit-test files for new classes under `tests/Tests/Isolated/Modules/OmniSyn/`, never edit an existing test. Must not edit: `patient_estimate.html.twig`, `omnisyn-print.css`, `src/Print/**`, `PrintController`, `PrintViewModel`, `src/Mapping/**`, `src/Outbox/**`, `src/Client/OmniSynClient*.php`, `BodyAllowList`, `data/demo_scenarios.json`, `docs/omnisyn/walkthrough/**`, anything outside `M/`.

**Tester may edit** only `tests/**`: update the tests that pin the old markup (`ResultPanelDesignTest`, `PanelDomHooksTest`, `PanelSegmentsUnitTest`, `ResultPresenterTest`, `ResultPresenterErrCodesTest`, `ResultPresenterEscapingTest`, `FormStylingContractTest`, `acceptance/NumbersExactTest`, `Support/PanelDom`, `Support/PresenterRig`, `fixtures/baseline/omnisyn/result_panel.html.twig`, `tests/js/omnisyn-result-panel.test.js`), keeping their behavioural assertions (status decides blocking, API order, null is "Not assessed", numbers exact except the agreed grouping, hooks present); add `ResponseDecoderDetailTest`; check whether the module template is covered by `tests/Tests/Isolated/Common/Twig/fixtures/render/` and regenerate with `composer update-twig-fixtures` only if so; write held-out acceptance tests in `tests/Tests/Isolated/Modules/OmniSyn/acceptance/panel-design/` from section 4 only. The engineer must not read `acceptance/`; the tester must not read the engineer's report. Both: no skip/only/todo markers, no suppressions.

**Off limits to both:** `docs/omnisyn/walkthrough/**`, `src/`, `library/`, `interface/` outside `M/`, `sql/`, `.claude/**`, `AGENTS.md`, `CLAUDE.md`, configs (`phpunit*.xml`, `phpstan*`, `.phpstan/**`, `phpcs.xml.dist`, `rector*.php`, `eslint.config.mjs`, `jest.config.js`).

## 6. Risks and open questions (user decides; defaults are what the engineer builds until told otherwise)

- **Q1 SI name** ("Oncology multi-bucket"): not in the API. Default: omit. Alternative: you supply a table SI-01 to SI-11 name and it goes into a module data file.
- **Q2 Subtitle**: the design sentence is hand-written; the data gives the first advisory message (can be long, e.g. INDICATION-AMBIGUOUS). Default: first advisory message. Alternative: choose a shorter advisory, or none.
- **Q3 "What the counter does" strings**: not returned by OmniSyn. Default: the five strings from the design as a static, translatable table by payer kind (2.5). They are billing instructions the engine does not confirm (for example "employer settlement letter" is shown even when the employer paid nothing). Alternative: hide the column. Needs your confirmation before merge.
- **Q4 CDL check row (step 0, "pass")**: no data; omitted, so step numbers start at 1.
- **Q5 Bill with MAF**: design shows 3,500 (gross before MAF) while `settlement.total` is 2,380. Default: Bill and footer = `gross_before_maf` when MAF applied, plus a "Claimable total" line. Alternative: keep Bill = `settlement.total` (then the table sum does not match the Bill).
- **Q6 Subsidy colour**: absent from the design. Default: a distinct green-teal that passes 4.5:1 contrast; confirm.
- **Q7 Money format**: design groups thousands (`S$3,500`); earlier module rule printed exact digits. Default: group the integer part, keep decimals exactly as returned. This changes "3500" to "3,500" in the panel only (printout unchanged); the old NumbersExact assertion is updated by the tester.
- **Q8 Shield label**: design says "Shield rider", the bucket is generic insurance. Default "Shield plan".
- **Q9 Logo**: symbol + wordmark needs an SVG that is not in the repo; the text wordmark stays.
- Risks: (a) teal #0487A0 on white is about 4.4:1, below 4.5 for small text; the engineer may use a darker teal for text, criterion 7 checks it; (b) the printout is untouched but shares the module's CSS file only by prefix, criterion 16 guards it; (c) narrow fee-sheet frame, checked in the live run at a narrow width; (d) many existing tests pin old markup, they are updated by the tester, not the engineer; (e) `ClaimResult` is a public constructor: only an optional trailing parameter is added, so no breaking change; (f) `detail` fields differ by claim type: every one is optional and degrades to omission; (g) CSP on inline `style="width"` (as before; `data-omnisyn-width` stays).

## 7. Live visual verification (orchestrator, throwaway stacks per AGENTS.md)

Fresh OmniSyn API stack and fresh OpenEMR stack, own project names and ports, localhost bridge, demo clerk login, per `docs/omnisyn/walkthrough/README.md`; verify the bind mount shows the worktree, and tear down at the end. Screenshots go to `tmp/` (not `docs/omnisyn`) and are shown to the user next to `tmp/design-ref/4.png`. Each scenario is a demo dropdown entry in `M/data/demo_scenarios.json`; each patient has one visit a day, so one scenario per fresh stack run or a new patient.

| Scenario | Why | Check on the picture |
|---|---|---|
| S01 cleared | the user's reference picture | title "Settlement instruction SI-01"; four-column table; step circles 1..n; corp row `S$2,200`-style amounts coloured; single-colour full bar with caption; no MAF row; no chips; Print box present |
| S31 oncology, three lines (SI-09) | the target design | MAF + corp + shield + MediSave + cash rows; bar segments grey, navy, teal, amber in that order with widths matching the amounts; segment colours equal circle and amount colours; Bill `S$3,500`, Patient pays `S$0`; chips with "x2"; shield plan name shown |
| S03 unbundling advisory with corrections | advisory with corrections | pill amber, subtitle line, chips, corrections strip, confirm box still present and gating Save |
| S02 blocked | BLOCKED | red pill, blocking dialog intact, no Print button, table still aligned |
| ERR-25 (referred) | REFERRED | violet pill, referred items box, no block |
| S18 statutory override | STATUTORY_OVERRIDE | blue pill, title with its SI id, table renders with the payers returned |
| A scenario with several distinct advisory codes (S31 or S36 work injury over the cap) | chip row | one chip per distinct code, amber, wraps inside the panel |
| UNPRICED | null amounts | "Not assessed" cells, neutral pill, no bar |
| Any scenario at a narrow window (about 600 px wide) | fee-sheet frame | no horizontal scrollbar inside the panel, table readable |

For each picture also check: no "WHOSE VIEW" / "build team" text; header unchanged; fonts do not overflow; the table amounts are right-aligned; the Print button opens the printout unchanged (S01 only). Report any scenario whose status differs from `docs/omnisyn/walkthrough/` and anything not exercised.

## 8. Invariants at risk

- No direct output, Twig escaping: Twig only, no `|raw`, criterion 13.
- Module/core boundary: all edits under `M/`, lane check per role with `--base`.
- Exact numbers, null is "Not assessed": the new grouping helper never rounds or pads (criterion 4); no module arithmetic except the bar widths (criterion 6); both Bill figures are values the API returned (criterion 5).
- Decoder strictness: required keys still throw; only the optional `detail` is lenient and never swallows an `\Error` (no catch of `\Throwable` without rethrow) (criterion 12).
- Strict types, PHPStan level 10, no baseline entries: new DTO fully typed, no `mixed` left un-narrowed, no casts (criterion 17).
- Gating unchanged: `ResultPresenter` still decides `blocks`/`needs_confirm` from status alone (criterion 11).
- Patient privacy: no new data leaves OpenEMR, nothing new is read from OpenEMR; no patient name on screen (criterion 16 plus the existing printout tests).
- i18n: every new visible string through `xlt`.
- Compliance-governed output: none touched.
