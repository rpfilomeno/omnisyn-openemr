# Plan: demo scenario dropdown must re-apply on every change (new fee sheet)

Branch: fix/demo-scenario-reselect. Module: interface/modules/custom_modules/oe-module-omnisyn.

## 1. Goal and non-goals

Goal: on a new fee sheet (fresh encounter, no saved billing lines), choosing a demo scenario and then any other scenario, any number of times, must each time (a) leave only the chosen scenario's billing lines active (the previous scenario's lines are removed or marked for deletion and do not count), (b) fill the toolbar with exactly the chosen scenario's claim type, care setting, gross SGD, extra fields, lines and provider, with no value left over from an earlier scenario, and (c) leave the dropdown usable (not disabled, no stuck busy state) so the next change fires.

Non-goals: no change to the OmniSyn API contract, the check/confirm flow, the scenario data file, the confirm texts, or the styling just shipped. No change to saved-encounter behaviour (saved lines are still only deleted when the clerk presses Save). No change to core OpenEMR. No PHP change unless the live check proves one is needed (see section 6).

## 2. Design

Findings from reading `public/js/omnisyn-fee-sheet.js` (nothing was run).

Path per selection: `onDemoChange` -> `missingCodes` -> confirm -> `acquireScenarioLock` -> `startScenario` -> `markOtherLines`; then either (no missing codes) `applyFill` in place and release the lock, or (missing codes) write the flag, set `newcodes`, `form.submit()`, and on the reloaded page `applyPendingDemo` -> `applyFill`.

Confirmed by reading (no defect, behaviour is as the user needs):
- `applyFill` begins with `clearToolbarInputs` (claim type, care setting, gross, every `data-omnisyn-key` field, line rows) so no toolbar value is carried over. Jest already covers S10->S01 and S31->S12.
- `markOtherLines` ticks Delete on every bill row not in the scenario's code set and unticks the wanted ones, so rows of an earlier scenario are ticked, and a row ticked for an earlier switch is unticked when its scenario returns.
- `FeeSheetPostParser::parse` skips rows with `del` set, and `buildData` skips unchecked checkboxes, so ticked rows never reach the check request.
- `missingCodes` counts a row ticked for deletion as present, but `markOtherLines` runs right after and unticks any such row that the new scenario wants, so the outcome is correct.
- The lock is released on every no-reload path and on the 30 s timer; the reload creates a fresh page, so `scenarioBusy` and `select.disabled` do not survive it. One pending-cleanup handle exists per page, and a second selection cancels the first (Jest covers this).

Confirmed by reading, minor defect (to fix):
- In the reload path `select.value` is never reset. It stays on scenario N when the lock is released without a navigation (30 s lock timer, 120 s cleanup timer, bfcache `pageshow` with persisted, or a throwing submit). Choosing the same scenario again then fires no `change` event, so the dropdown looks dead for that option. The no-missing, cancel and bad-fill paths already reset it.

Needs a live reproduction (cannot be settled by reading; depends on core fee sheet behaviour):
- L1. Whether the core fee sheet submit with `newcodes` really drops unsaved rows whose Delete box is ticked, so scenario 1's lines vanish on the scenario 2 reload. The code comment says yes. If they stay (struck through but present), check that they stay ticked after the re-render and still do not count.
- L2. Whether the reloaded page's rows keep the `bill[n][del]` checkbox and `bill[n][code_type]` inputs for unsaved rows (the selectors in `markOtherLines`/`missingCodes` depend on that), including after the second and later re-renders where row indices are renumbered.
- L3. Whether Chrome form restoration or the core re-render leaves the select on a scenario after the reload, or the toolbar with stale values before `applyPendingDemo` runs (flag consumed in the right frame scope after several consecutive reloads, `DEMO_FLAG_TTL_MS` 30 s and `window.name` fallback not leaving a stale flag that re-fills on the next load).
- L4. The no-reload path (all of scenario 2's codes already present): rows of scenario 1 stay visible, struck through, until Save or the next re-render. This matches the documented design; decide with the user whether "clear" must mean they disappear (see open questions).

Minimal fix (JS only, same file):
1. Reset the dropdown to the placeholder whenever a scenario attempt ends without the page navigating (lock timer, cleanup timer, `onPageShow` persisted, catch in `onDemoChange`/`startScenario`), so the same option can be chosen again.
2. Any further defect proven by L1 to L3 gets the smallest fix in the same file, with a Jest regression test. If L1 shows unsaved ticked rows are not dropped by core, tick-only is already correct for the parser and the check, so the fix is then to remove those unsaved rows from the DOM in `markOtherLines` (rows with empty `bill[n][id]` only), never saved rows.
Rejected: reload the whole fee sheet on every change (slow, loses clerk input); keep a JS-side list of scenario-applied rows (duplicates state the DOM already holds); moving the clear logic server-side (not needed, parser already skips deleted rows).

## 3. Acceptance criteria

1. Jest, existing suites `tests/js/omnisyn-fee-sheet*.test.js`: `npx jest tests/js/omnisyn-fee-sheet` exits 0 with no test modified, skipped or removed.
2. New Jest test, N>=4 sequential changes with all codes present (no reload): choose scenarios A, B, C, D, E in turn (include a repeat, A again at the end), each confirmed. After each change the toolbar claim type, care setting, gross, extra fields and line rows equal exactly that scenario's data file values (nothing from earlier ones); bill rows of the scenario have Delete unticked and every other row Delete ticked; the select value is empty, the select and check button are not disabled, `aria-busy` is absent, and `form.submit` was never called.
3. New Jest test, N>=4 sequential changes with missing codes (simulate the reload by building a fresh DOM from the submitted `newcodes`, carrying over the flag carrier, then running init/`applyPendingDemo`): after each change the submitted `newcodes` lists exactly the codes not already present, the reloaded toolbar shows only the chosen scenario's values, and no flag is left in sessionStorage or `window.name` once consumed.
4. New Jest test: with the lock released by the 30 s timer, the 120 s cleanup timer, a persisted `pageshow`, or a throwing submit, the select is back on the placeholder and choosing the same scenario again calls `onDemoChange` and asks the confirm again.
5. New Jest test: a row ticked for deletion by an earlier change and then wanted by a later scenario is unticked, and the parsed check payload (`buildData`) contains it once; a row of a dropped scenario is absent from the payload.
6. `npm run lint:js` exits 0.
7. Live check on throwaway local OmniSyn and OpenEMR stacks (recipe in `docs/omnisyn/walkthrough/README.md`; fresh volumes, own project names, torn down afterwards): as `demo_clerk` open a new encounter for a seeded patient with no saved lines, then select S01 (confirm; page reloads; its codes appear and the toolbar shows its data file values), then S12, then S31, then S01 again, then S10 (at least 5 changes in one session without reloading the tab by hand). After each change, read the DOM (screenshot plus script): only that scenario's bill rows are un-struck, the toolbar fields equal the data file values for that scenario, the dropdown is enabled, and pressing the check button sends a request whose lines are exactly the scenario's codes (observed in the module's request or in the OmniSyn API log). Report what L1 to L4 showed.
8. If PHP changes: `vendor/bin/phpunit -c phpunit-isolated.xml --filter OmniSyn` exits 0, PHPStan and phpcs show nothing new. If none, the diff touches no `.php` file.

## 4. File ownership

- Engineer: only files under `interface/modules/custom_modules/oe-module-omnisyn/` (expected: `public/js/omnisyn-fee-sheet.js`). The module walkthrough doc `docs/omnisyn/walkthrough/README.md` only if observed behaviour text changes (orchestrator to confirm).
- Tester: only `tests/**` (new file `tests/js/omnisyn-fee-sheet-demo-reselect.test.js`, and PHP isolated tests only if PHP changes). Must not edit existing tests to pass; must not touch product source. The tester runs the live check, writing scratch under `tmp/`, not under `docs/omnisyn/`.
- Off limits to both: `.claude/**`, `AGENTS.md`, `CLAUDE.md`, `.github/**`, lint and test configs, `sites/**`, `public/assets/**`, `swagger/**`.

## 5. Invariants at risk

- Core must not name module classes: the change is inside the module; guarded by no edits outside it.
- Clinical data: removing unsaved rows (fix 2) must never remove saved rows or rows without a Delete box (billed). Guarded by an acceptance test on a saved row and a billed row staying untouched.
- No suppressions, no baseline entries, no skipped or deleted tests: guarded by `npm run check:lane`.
- Seeded synthetic demo patients only: the confirm text and the demo-only offer are unchanged.

## 6. Risks and open questions

- Reading alone found one minor defect (select not reset); the user's symptom may come from L1 to L3, which need the live run. If the live run shows no failure beyond that, report it honestly rather than inventing a fix.
- PHP: not needed on current evidence. A PHP change would be needed only if the live check shows the server-side parser or the check endpoint counting deleted rows; reading says it does not.
- Open question for the user: on the no-reload path (all codes present), should the previous scenario's unwanted rows disappear from the page, or is "struck through and ticked for deletion until Save" acceptable? The plan keeps the current behaviour unless the user says otherwise.
- Open question: the user tested in Chrome 159 only; the live check uses the Chromium available in the sandbox, so it is not an exact version match.
