# Plan: OmniSyn form styling follows OpenEMR styling

Branch: `feat/omnisyn-form-styling` (from master b4236e8be8). Module root below: `M = interface/modules/custom_modules/oe-module-omnisyn`.

## 1. Goal and non-goals

**Goal.** The OmniSyn toolbar, "More OmniSyn fields" section, demo scenario row, result panel and badge, and the module's other pages should look like part of the page they sit in. They should do this by using the same Bootstrap 4.6 classes and the active OpenEMR theme that the Fee Sheet's own controls use. They should not carry their own colours, borders, fonts or control sizes. The result must follow the user's theme (light, dark and the other themes under `interface/themes`) without per-theme code.

**Non-goals.** No behaviour change in JS or PHP (check flow, scenario dropdown, continue/confirm gating, fail-open). No change to element ids, `data-omnisyn-*` attributes, form field names (the toolbar inputs deliberately have none) or the escaping and translation filters. No change to core OpenEMR files, themes or Fee Sheet markup (core must not know about the module). No new CSS build step, no SCSS, no new npm dependency. No change to the OmniSyn API contract. Recapturing the walkthrough screenshots is a separate follow-up (section 6).

## Findings that shape the design

- `M/src/Bootstrap.php::addStyle` loads `public/css/omnisyn.css` into the Fee Sheet via `StyleFilterEvent`. The Fee Sheet (`interface/forms/fee_sheet/new.php`) loads the active theme through `Header::setupHeader`, so Bootstrap 4.6 and the theme CSS are already on the page.
- `new.php` ends with `$('select').addClass("form-control")`. Selects on the Fee Sheet therefore get `form-control` at DOM ready, but not `form-control-sm`, and not in inserted HTML that arrives later (the result panel is AJAX-injected). The Fee Sheet's own line inputs use `form-control form-control-sm`, its code pickers use `form-control`, sections are `<fieldset><legend>` ("Select Code"), and buttons are `btn btn-primary` (`btn-save`, `btn-add`). The toolbar's explicit classes must not depend on that script.
- Settings page (`settings.html.twig`) already uses `form-control`, `form-group`, `form-check`, `btn btn-primary/secondary/danger` and `setupHeader()`. Its gap is small (the `role_map` select, table and headings need a check only).
- `omnisyn.css` hard-codes colours: `#ccc` borders, `#c00` dialog border (fights `alert alert-danger`), `#666` italic text, `#f7f7f7` corrections background. These break dark themes.
- `.stylelintrc.json` uses stylelint-config-standard and sass-guidelines. The module CSS is not in `.stylelintignore`, so `npm run stylelint` covers it.

## Current vs target, per control type

| Control | Now | Target |
|---|---|---|
| Check button | `btn btn-secondary` (reads black in some themes), unsized | `btn btn-primary btn-sm` to match the Fee Sheet action buttons; keep `omnisyn-check-button` |
| Add / Remove line, Refresh, Continue, Go back | `btn-secondary btn-sm` / `btn-primary` mixed | `btn btn-sm btn-secondary` for secondary, `btn btn-sm btn-primary` for Continue; Refresh stays `btn-link`; `Go back` is `btn btn-sm btn-secondary` |
| Selects (claim type, care setting, 3-state, enum, line type, demo scenario) | bare `<select>`, only get `form-control` by accident | explicit `form-control form-control-sm` (use `custom-select custom-select-sm` only if it matches Fee Sheet selects in the live check; default is `form-control form-control-sm`) |
| Text inputs (gross, extra fields, line inputs) | bare `<input>` | `form-control form-control-sm`; inline width set by a layout-only rule |
| Checkbox (confirm) | bare input inside `<label>` | `form-check` wrapper with `form-check-input` and `form-check-label` |
| `<details>`/`<summary>` | browser default marker, no styling | summary keeps native disclosure, takes `font-weight` and cursor from a layout rule; no colours. Decision: keep `<details>` (tests assert it exists and is closed by default) |
| Group `<fieldset>`/`<legend>` ("General", "Accident") | grey bars from UA/theme legend plus own `#ccc` border | match the Fee Sheet's own `<fieldset><legend>` look: drop the custom border and padding colours, leave the theme's legend/fieldset styles to apply; legend gets `h6`-scale size via a Bootstrap class only if needed after the live check |
| Labels | 0.85rem hard-coded, `sr-only` for the first three | visible labels use `small` / `col-form-label-sm`; keep `sr-only` where there is a placeholder or option text label |
| Result panel and badges | `.omnisyn-panel` with `#ccc` border, own radius | use Bootstrap `card`/`card-body` or an `alert`-free bordered container using `border rounded p-2` (utility classes), so border colour comes from the theme; badges keep `badge badge-*` |
| Tables | `table table-sm` with fixed max width | keep; add `table-borderless` only if the live check shows clash |
| Blocking dialog | `alert alert-danger` plus `2px solid #c00` | remove the custom red border; `alert alert-danger` alone |
| Not assessed / corrections | `#666` italic, `#f7f7f7` background | `text-muted font-italic`; corrections use `bg-light` replaced by `alert alert-secondary p-2` so dark themes work |
| Settings page | mostly Bootstrap already | audit only: `role_map` select to `form-control form-control-sm` inside the table, heading levels, no other change |
| Demo login picker, denied, startup_failed, demo_reset_result, connection_result | not audited in detail | engineer checks each for hard-coded styling and uses Bootstrap classes; no text changes |

## 2. Design

1. **Markup first.** Change class lists in `M/templates/omnisyn/*.html.twig` to Bootstrap 4.6 / OpenEMR classes (table above). Keep every existing OmniSyn class as an additional class; the JS and tests select on them.
2. **`omnisyn.css` becomes layout only.** Keep: margins, `display`, `inline-block` flow, `max-width`, `[hidden]` rule, monospace for codes (`font-family: monospace` is a semantic choice, not a theme colour). Delete: every colour, background, border colour, border-width/radius for panels, font sizes that duplicate `small`/`form-control-sm`. Do not use `!important`. Use no hex colours at all; if a colour is unavoidable use Bootstrap CSS variables (`var(--...)`) that the active theme defines, and confirm with the live check that the variable exists in the themes tested. Selectors stay scoped under `.omnisyn-toolbar` / `.omnisyn-panel` to avoid specificity wars with the core theme.
3. **No dependency on the Fee Sheet's `$('select').addClass('form-control')`.** Classes are in the template, so injected HTML (AJAX) styles correctly.
4. **Accessibility.** Every control keeps a `<label for>`; do not replace labels with placeholders. Focus ring comes from Bootstrap, so no `outline: none`. Contrast comes from the theme, so no hard-coded text colours. Badges keep text, not colour only.
5. **Settings page and others:** the same rules; the only new class work is the audit above.

Rejected alternatives:
- Ship own SCSS/CSS variables per theme: duplicates theme work and drifts.
- Rewrite via JS (`addClass` after injection): hides the contract from Twig tests, adds JS coupling.
- Edit core Fee Sheet or theme files: violates the module/core boundary.
- Replace `<details>` with a Bootstrap collapse: needs jQuery plugin state and changes tested markup.
- Bundle the OmniSyn styles into the theme build: no.

## 3. Acceptance criteria

Commands run from the repo root; PHP and Node tools run in the throwaway containers per AGENTS.md.

1. `npx stylelint "interface/modules/custom_modules/oe-module-omnisyn/public/css/*.css"` exits 0.
2. `grep -Ein '#[0-9a-f]{3,8}\b|rgba?\(|hsla?\(|!important' interface/modules/custom_modules/oe-module-omnisyn/public/css/omnisyn.css` prints nothing.
3. The same CSS file declares none of `color`, `background`, `background-color`, `border-color`, `font-family` other than for `.omnisyn-err-code` and `.omnisyn-item-code` (monospace).
4. Render of `toolbar.html.twig` (with the catalog used by `ClerkToolbarRenderTest`): every `<select>` and every `<input type="text">` inside `#omnisyn-toolbar` has class `form-control` and `form-control-sm`, including inside the `<template class="omnisyn-line-template">`; the check button has `btn` and `btn-primary`; the checkbox in the result panel has `form-check-input`.
5. The same render still has: `#omnisyn-toolbar`, `#omnisyn-status`, `.omnisyn-check-button`, one closed `details.omnisyn-more` with a `summary`, all existing ids (unique), one label per field, no `name` attribute on any toolbar control, `data-omnisyn-key`, `data-omnisyn-line`, `data-group`, `data-claim-types` unchanged.
6. `result_panel.html.twig` and `blocking_dialog.html.twig` render with all of these classes still present: `omnisyn-panel`, `omnisyn-continue`, `omnisyn-confirm`, `omnisyn-go-back`, `omnisyn-refresh-claim`, `omnisyn-refresh-tasks`, `omnisyn-item-code`, `omnisyn-err-code`, plus the `data-omnisyn-*` attributes; the blocking dialog still has `role="alertdialog"` and `alert-danger`; no `style=` attribute anywhere in any module template.
7. Text content of every template is byte-identical to before for translated strings (same set of `xlt`/`xla` keys; no new strings).
8. `npx jest tests/js/omnisyn-*.test.js` exits 0 without edits to those tests.
9. `vendor/bin/phpunit -c phpunit-isolated.xml --filter OmniSyn` exits 0. Any failure caused only by an intentionally changed class list is resolved by the tester updating the test, never by weakening an assertion.
10. `vendor/bin/phpunit -c phpunit-isolated.xml` Twig compilation tests (all `.twig` files) pass for the module templates.
11. If any PHP changed (not expected): phpcs, PHPStan (full codebase, no new baseline entries), rector dry-run, and `php -l` all exit 0. If no PHP changed, `git diff --name-only b4236e8be8 -- '*.php'` lists no product file.
12. `npm run lint:js` exits 0 (only relevant if JS changes; none is planned).
13. `npm run check:lane -- --role engineer --base <sha>` and `--role tester` exit 0.
14. Live visual check by the orchestrator on a throwaway stack (AGENTS.md recipe): Playwright screenshots saved under `tmp/omnisyn-form-styling/` of the Fee Sheet toolbar (closed, with "More OmniSyn fields" open, and with a result panel after a check, including one BLOCKED and one advisory scenario) and of the settings page, in the default light theme and the dark theme (per-user theme setting; one further theme is a bonus). Checks, by eye and by computed style: toolbar controls have the same height, font and border as the Fee Sheet's `form-control-sm` inputs; no element has a hard-coded light background on the dark theme; legends look like "Select Code"; text is readable in both themes. Pass criterion: no visible clash on any screenshot; the critic sees the screenshots.
15. During the live run the scenario dropdown still adds lines, fills fields and survives the reload (unchanged behaviour), and the "Continue" button is still disabled until the confirm box is ticked.
16. The stack and env file are deleted afterwards; `docker ps -a`, `docker volume ls` and `docker network ls` show none of the run's resources.

## 4. File ownership

- **Engineer may edit:** `M/templates/**`, `M/public/css/omnisyn.css`. Edit `M/public/js/omnisyn-fee-sheet.js` or `M/src/**` only if a class literal in JS-built HTML (lines creating `omnisyn-panel omnisyn-badge` and `badge badge-warning`) needs a class addition; report it to the orchestrator first.
- **Tester may edit:** `tests/**` only: `tests/Tests/Isolated/Modules/OmniSyn/**` (new class-contract test for criteria 4 to 7, in a file of its own; update of tests that assert the old class lists, if any), `tests/js/omnisyn-*.test.js` if a selector test needs a new case, and `tests/Tests/Isolated/Modules/OmniSyn/fixtures/baseline/**` only if the baseline comparison in `ResultPresenterErrCodesTest` shows a legitimate class-only drift. Twig fixtures under `tests/Tests/Isolated/Common/Twig/fixtures/render/` hold no OmniSyn templates; no regeneration is expected.
- **Critic:** read-only.
- **Nobody:** `interface/forms/**`, `interface/themes/**`, `public/themes/**`, `src/**` core, `.stylelintrc.json`, `.stylelintignore`, lint/phpunit/phpstan configs, `.github/**`, `docs/omnisyn/walkthrough/**`.

## 5. Invariants at risk

- Escaping and translation (`|text`, `|attr`, `|xlt`, `|xla`) must stay on every output: guarded by criterion 7 and the existing `ResultPresenterEscapingTest`.
- No inline script/style, CSP: guarded by criterion 6 (`style=` absent); no `<script>` added.
- Core must not name module classes: guarded by criterion 11 and by the file ownership above (no core edit).
- No direct output, strict types, PHPStan baseline: only relevant if PHP changes (not planned); criterion 11.
- Clinical/ACL/audit invariants: untouched; no PHP logic edit.
- Fail-open and Save behaviour: JS untouched; criterion 15.

## 6. Risks and open questions

- **Theme variance.** Themes differ (light, dark, manila, solar and others). Relying on Bootstrap classes plus theme variables is the only portable choice; the live check covers light and dark only. Say in the report which other themes were not checked.
- **Specificity and legacy rules.** Theme CSS styles bare `fieldset`, `legend`, `select` and `.table`. Our classes may be overridden unexpectedly; fix by class choice, not `!important`.
- **Fee Sheet `$('select').addClass('form-control')`** may double-size selects (non-small); if `form-control-sm` is overridden by theme rules, the live check will show it. Fallback is a scoped layout rule on `.omnisyn-toolbar select`.
- **Test coupling.** Existing PHP tests match on class substrings (`contains(@class,"omnisyn-...")`), jest tests on OmniSyn classes; keeping all OmniSyn classes avoids breakage. `ResultPresenterErrCodesTest` compares against `fixtures/baseline` templates and may need a tester decision if it compares full HTML.
- **Walkthrough screenshots go stale** (`docs/omnisyn/walkthrough/screenshots/*.png`, the README text and the PDF). Decision: recapture them in a separate follow-up task after this merges, not in this branch.
- **No blocking questions.** Defaults decided: keep `<details>`; small controls (`form-control-sm`); primary style for the check button; Bootstrap utilities over custom CSS. If the user prefers the check button to stay secondary, say so before the engineer starts.
