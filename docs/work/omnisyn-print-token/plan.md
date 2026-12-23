# Plan: always print the patient token on the patient estimate printout

Module root: `interface/modules/custom_modules/oe-module-omnisyn` (called M below).

## 1. Goal and non-goals

Goal: the patient estimate printout always carries the unique patient token that OmniSyn already receives for the patient, whether or not the name is shown. The patient takes the bill and their ID to the insurer, and the insurer looks the claim up in OmniSyn by the token on the bill. Today `M/templates/omnisyn/patient_estimate.html.twig` line 38 prints `For <name>` when the user may read demographics and the token only otherwise, so a bill with a name has no token.

Non-goals: no change to what is sent to OmniSyn; no change to amounts, payers, MAF, items, estimate no., signature block or the on-screen panel; no new setting; no walkthrough pins or `docs/omnisyn/walkthrough/**` changes (out of scope); no token grouping or reformatting; no token on the panel.

## 2. Design

Current facts: `PatientTokenFactory::forPid()` (M/src/Mapping) returns a string and never null: an admin override matching `^(SYN|OEMR)-[A-Za-z0-9-]{2,40}$`, else `OEMR-` plus 24 hex characters. `PrintController` already passes it to `PrintViewModel::from()` as `patientToken`. So the data path exists; only the template and CSS change, plus a defensive guard.

Template (`patient_estimate.html.twig`):
- Line "For": `For <name>` (name read allowed, plus claim type suffix as today), or, when the name is null, `For` followed by the claim type only if there is one. The token no longer appears in this line. Decide the no-name wording so the line never ends up as a bare "For": when there is no name and no claim type, omit the `omnisyn-est-for` paragraph. When there is a claim type but no name, print the claim type label alone in that paragraph (no "For"). The blank `omnisyn-est-name-blank` line ("Patient name: ____") stays exactly as today when the name is null, and is absent when the name is shown.
- New token element, always rendered, placed in the header reference block (`omnisyn-est-ref`) directly under the estimate no. and date? Rejected: it sits beside the estimate no. and could be confused with it. Instead place it as its own block right under the title area, after the "For"/blank-name lines and before the "You pay today" section: `<p class="omnisyn-est-token"><span class="omnisyn-est-token-label">{{ 'Patient token'|xlt }}</span> <code class="omnisyn-est-token-value">{{ view.patientToken|text }}</code></p>`. The `<code>` element is the single defined element holding the token; its text is the exact token string, nothing else. Add one short xlt line in the label's `title`-free neighbour: `{{ 'Give this token with your ID to your insurer.'|xlt }}` in `<span class="omnisyn-est-token-hint">` (outside the `<code>`).
- Label is "Patient token" (not "Estimate no."). The token appears exactly once in the document.

CSS (`M/public/css/omnisyn-print.css`): style `.omnisyn-est-token` as a bordered box (1px solid, same palette as existing rules, no new colours outside the palette the existing css and palette test already use), label small caps-style, value in a monospace stack (`ui-monospace, "SFMono-Regular", Menlo, Consolas, monospace`), larger than body text, `letter-spacing` 0 and `user-select: all`, `white-space: nowrap` for a 29-char value to fit on one line in A4 and Letter portrait (reduce font size if needed; verify visually in the print preview or by the width of the box at the print font size). It must not be hidden by any `@media print` rule. Remove or keep `.omnisyn-est-name-blank` rule unchanged.

Missing token guard (`PrintController::handle`): if `forPid()` returns an empty or whitespace-only string (cannot happen today, defensive against a future factory change), refuse like other refusals: `$this->refusal(Response::HTTP_CONFLICT, 'no-token')`, i.e. the printout is not produced and no audit print event is recorded; a refusal audit with reason code `no-token` is. Do it before rendering. `PrintViewModel` keeps `string $patientToken` and does not trim or alter it (printed exactly as OmniSyn knows it). Rejected: printing a placeholder like `[Patient token]` (a bill without a usable ID defeats the purpose); throwing (a user would see a 500).

i18n: new strings `Patient token` and the hint go through `|xlt`; the token and name through `|text`. No `{% trans %}`, no direct PHP output.

Privacy: the token is the pseudonym OmniSyn already receives; it is not a new disclosure to OmniSyn. The name stays on the printout only for users with the demographics permission (`PatientNameAccess`), unchanged; without the permission the name is not read. Nothing new is logged; the refusal audit carries a reason code only, never the token or name. Update the class docblocks accordingly (PrintController says name appears in the response only; add that the token also appears on paper and in this response only, besides the existing OmniSyn requests). Printing token and name together on paper is the intended pairing, because the patient holds the paper.

Rejected: showing the token only in the footer (easy to miss, may be cut off); grouping/dashes (not searchable); adding a QR code (new scope).

## 3. Acceptance criteria

Use the existing printout test harness (`tests/Tests/Isolated/Modules/OmniSyn/Acceptance/PatientEstimate*Test.php`, `PanelDom`). T denotes the exact string `PatientTokenFactory::forPid($pid)` returns for the test patient (both the hashed form and an override such as `SYN-...`).

1. Print for a user allowed to read demographics: the response `html` contains exactly one element `code.omnisyn-est-token-value` whose text equals T exactly, and `T` occurs exactly once in the whole html (substr_count = 1).
2. Print for a user without the demographics permission: same as 1 (one element, text equals T, one occurrence), and the html contains neither the patient name nor any part of it.
3. With the name shown, `.omnisyn-est-for` text equals `For Tan Siew Lan` (or `For Tan Siew Lan · <claim type>` when a claim type is posted), contains no T, and no `.omnisyn-est-name-blank` element exists.
4. Without the name, `.omnisyn-est-name-blank` exists and its text is `Patient name: ______________________________` as before; `.omnisyn-est-for` does not contain T; with no claim type the `.omnisyn-est-for` element is absent, with a claim type its text is the claim type label alone.
5. The label element `.omnisyn-est-token-label` has text `Patient token`; the estimate number element `.omnisyn-est-number` is unchanged and does not contain T; the token element is not inside `.omnisyn-est-ref`.
6. The token element appears in document order after the `h1` and before `.omnisyn-est-pay`.
7. Twig render test: rendering `omnisyn/patient_estimate.html.twig` with a view model whose `patientToken` is a known value, once with a name and once with `patientName` null, produces html containing that value once in `code.omnisyn-est-token-value`; a token containing `<` or `&` characters in a hypothetical view value is escaped in the output.
8. Token format: with an override token (for example `SYN-DEMO-01`) and with the default `OEMR-` plus 24 hex form, the printed text equals the token with no spaces, dashes inserted, case change or trimming.
9. A controller test with a token factory stub returning `''` (or whitespace): the response is HTTP 409 with body `{"state":"invalid"}`, no `html` key, no print audit event recorded, one refusal audit with reason `no-token`.
10. Byte compatibility: for the same inputs, the html with the new token block removed (the token paragraph, plus the changed `For` paragraph) is identical to the html before this change; amounts, payers, items, MAF text, estimate no., date, signature block, footer unchanged. The test compares against a recorded pre-change render from the old template with the two blocks stripped, or asserts the unchanged elements' text individually.
11. Logging: after a print with name allowed, the captured log/audit records contain neither T nor the name together (no log line includes the token and the name).
12. `omnisyn-print.css` contains a rule for `.omnisyn-est-token-value` with a monospace `font-family`, and no `display:none` / `visibility:hidden` for any `.omnisyn-est-token*` selector, including inside `@media print`. The existing palette test still passes.
13. Gates: in the throwaway container, `vendor/bin/phpcs <changed php files>` exit 0, `vendor/bin/rector process --dry-run` exit 0 with no changes, full `vendor/bin/phpstan analyse` with no new errors or baseline entries, `vendor/bin/phpunit -c phpunit-isolated.xml --filter OmniSyn` exit 0.

## 4. File ownership

Engineer may edit:
- `M/templates/omnisyn/patient_estimate.html.twig`
- `M/public/css/omnisyn-print.css`
- `M/src/Web/PrintController.php` (guard, docblock)
- `M/src/Web/PrintViewModel.php` (docblock only, unless the engineer finds a typed accessor is needed; keep the constructor signature)
- `M/README.md` and any M docs describing the printout (grep for "printout"/"patient name"; the printout section says the name appears there only; add that the token always prints)
- `docs/omnisyn/**` prose that describes the printout, excluding `docs/omnisyn/walkthrough/**`

Tester may edit: `tests/**` only, new tests under `tests/Tests/Isolated/Modules/OmniSyn/acceptance/print-token/` and updates to the existing printout tests that assert the old `For <token>` behaviour: `Acceptance/PatientEstimateTest.php` (lines near 258-302) and `Acceptance/PatientEstimateRound2Test.php` (lines near 52-67). Any fixture or snapshot of the printout html under `tests/` that contains the `omnisyn-est-for` paragraph is the tester's to regenerate.

Off limits to the engineer: all of `tests/**`, evaluator configs (`phpunit*.xml`, `phpstan*`, `.phpstan/**`, `phpcs.xml.dist`, `rector*.php`, `.pre-commit-config.yaml`, `.github/**`), `AGENTS.md`, `CLAUDE.md`, `.claude/**`, `docs/omnisyn/walkthrough/**`, `sql/**`, `version.php`. The engineer must not read `tests/**/acceptance/**`.

## 5. Invariants at risk

- Core must not name module classes: change is entirely inside the module; guarded by touching no path outside M and docs.
- No direct output: token is rendered only through Twig with `|text`/`|xlt`.
- Never expose `$e->getMessage()` / privacy: the refusal returns the generic `{"state":"invalid"}`; the token is not logged (criterion 11).
- Strict types and PHPStan 10: only a small typed guard is added; no new baseline entries.
- Compliance-governed output: the printout is not C-CDA/FHIR; not at risk.
- Schema: none.

## 6. Risks and open questions

- The hashed token is 29 characters; fit on one line at print size must be checked visually by the orchestrator or the walkthrough run (not part of this task's gates).
- Printing name and token together on paper links the pseudonym to the person for whoever holds the paper; this is the stated intent, but confirm that the clinic's privacy policy accepts it for a patient who shows the bill to others.
- Wording of the hint line ("Give this token with your ID to your insurer.") and the no-name `For` line is a proposal; the user may want other wording. Both are xlt strings.
- The walkthrough pins and screenshots in `docs/omnisyn/walkthrough/` will go stale and must be regenerated in a separate task.
- The `no-token` refusal reason is new; confirm that `PrintRefusalAuditor` accepts any reason code string (check before use) and that nothing enumerates the allowed reasons (a test or docs list may need the tester to add it).
