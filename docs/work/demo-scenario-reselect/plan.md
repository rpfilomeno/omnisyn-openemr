# Plan: demo scenario dropdown must re-apply and clear on every change (new fee sheet)

Branch: fix/demo-scenario-reselect. Module: interface/modules/custom_modules/oe-module-omnisyn.

## 1. Goal and non-goals

Goal: on a new fee sheet (fresh encounter, no saved billing lines), choosing a demo scenario and then any other scenario, any number of times, must each time (a) leave only the chosen scenario's billing lines on the page (the previous scenario's unsaved lines are removed, not just struck through), (b) fill the toolbar with exactly the chosen scenario's claim type, care setting, gross SGD, extra fields, lines and provider, with nothing left over from an earlier scenario, and (c) leave the dropdown usable so the next change fires.

Non-goals: no change to the OmniSyn API contract, the check/confirm flow, the scenario data file, confirm texts or the styling just shipped. Saved lines are still only deleted when the clerk presses Save. No change to core OpenEMR. No PHP change (live check showed none is needed).

## 2. Design

Path per selection in `public/js/omnisyn-fee-sheet.js`: `onDemoChange` -> `missingCodes` -> confirm -> `acquireScenarioLock` -> `startScenario` -> `markOtherLines`; then either (no missing codes) `applyFill` in place, or (missing codes) flag, `newcodes`, `form.submit()`, and `applyPendingDemo` -> `applyFill` after the reload.

Live findings (orchestrator, throwaway stacks, 9 consecutive changes with repeats, with and without Check):
- Reload path: PASS. Core drops unsaved rows ticked for deletion, so exactly the chosen scenario's rows remain; toolbar claim type, care setting and gross are correct each time; select reset; no JS errors.
- No-reload path (all codes already present): the dropped row stays visible, struck through and ticked, e.g. S11 [OS-CDMP-CX, OS-LAB-CHR] then S09 [OS-CDMP-CX] on patient SYN-P03 leaves OS-LAB-CHR on the page. The user wants this to clear.

Confirmed by reading: `applyFill` clears all toolbar inputs and line rows first; the parser skips rows with `del`; the lock is released on every path.

Fixes (JS only, same file):
1. `markOtherLines`: a row that would be ticked for deletion and is unsaved (empty `bill[n][id]`) is removed from the DOM (its table row, with its inputs, so it is not posted). Saved rows (non-empty id) stay ticked-only until Save. Rows with no Delete box, or a disabled one (billed), are untouched. A wanted row is never removed. Engineer to confirm in `interface/forms/fee_sheet/new.php` (and the fee sheet HTML helper it uses) how core marks an unsaved row (the `bill[n][id]` value, or its absence) and to use that exact signal. `missingCodes` must be evaluated against the rows before removal, and the removal must happen before `form.submit()` as well, so both paths behave the same.
2. Reset the dropdown to the placeholder whenever a scenario attempt ends without the page navigating (30 s lock timer, 120 s cleanup timer, persisted `pageshow`, throwing submit), so the same option can be chosen again.

Rejected: reload on every change (slow, loses clerk input); JS-side list of scenario rows (duplicates DOM state); server-side clearing (parser already skips deleted rows).

## 3. Acceptance criteria

1. `npx jest tests/js/omnisyn-fee-sheet` exits 0 with no existing test modified, skipped or removed; `npm run lint:js` exits 0.
2. New Jest test, N>=4 sequential changes with all codes present (no reload), including a repeat of the first scenario at the end: after each change the toolbar claim type, care setting, gross, extra fields and line rows equal exactly that scenario's data file values; the page holds exactly the scenario's bill rows (no leftover row of an earlier scenario, struck or not); select value is empty, select and check button enabled, `aria-busy` absent, `form.submit` never called.
3. New Jest test, unsaved removal: a row with empty id whose code is not in the chosen scenario is gone from the form (`form.elements` has no `bill[n][...]` for it) and absent from `buildData` output; a wanted unsaved row stays, unticked.
4. New Jest test, saved row kept: a row with non-empty id whose code is not wanted stays in the DOM with Delete ticked, and is absent from the check payload.
5. New Jest test, billed row untouched: a row with no Delete box (or a disabled one) stays in the DOM, unticked and unchanged.
6. New Jest test, reload simulation, N>=4 changes with missing codes: for each change, assert `newcodes` lists exactly the missing codes and the unsaved rows of the previous scenario are already removed before `form.submit()`; then build a fresh DOM holding only the posted rows, run init and `applyPendingDemo`, and assert the toolbar shows only the chosen scenario's values and no flag is left in sessionStorage or `window.name`.
7. New Jest test: with the lock released by the 30 s timer, the 120 s cleanup timer, a persisted `pageshow` or a throwing submit, the select is on the placeholder and choosing the same scenario again asks the confirm again.
8. Live check on throwaway stacks (recipe in `docs/omnisyn/walkthrough/README.md`; fresh volumes, own project names, torn down afterwards), seeded patient with no saved lines, at least 6 changes in one session mixing reload and no-reload paths, including S11 then S09 on SYN-P03: after each change only the chosen scenario's rows are on the page (none struck through), toolbar values equal the data file, dropdown enabled, and Check sends exactly the scenario's codes. Then save one encounter with lines, reopen it, select another scenario: saved rows not in it stay on the page ticked for deletion and are deleted only after Save.
9. The diff touches no `.php` file.

## 4. File ownership

- Engineer: only files under `interface/modules/custom_modules/oe-module-omnisyn/` (expected `public/js/omnisyn-fee-sheet.js`; `docs/omnisyn/walkthrough/README.md` only if behaviour text there changes, orchestrator to confirm).
- Tester: only `tests/**` (new `tests/js/omnisyn-fee-sheet-demo-reselect.test.js`). Must not edit existing tests to pass or touch product source. Live scratch under `tmp/`, not `docs/omnisyn/`.
- Off limits to both: `.claude/**`, `AGENTS.md`, `CLAUDE.md`, `.github/**`, lint and test configs, `sites/**`, `public/assets/**`, `swagger/**`.

## 5. Invariants at risk

- Clinical data: removal applies only to unsaved rows; saved and billed rows are never removed (criteria 4, 5, 8).
- Core must not name module classes: change is inside the module.
- No suppressions, baseline entries or skipped tests: guarded by `npm run check:lane`.
- Demo is offered for seeded synthetic patients only; confirm text unchanged.

## 6. Risks

- Removing a row from the DOM must not break core's row numbering on the next submit (indices may have gaps); live check covers a save after removal.
- If the core's unsaved-row signal differs from empty `bill[n][id]`, the engineer uses core's actual signal and reports it.
- The live check uses the sandbox Chromium, not Chrome 159.
