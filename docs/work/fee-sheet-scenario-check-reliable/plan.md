# Plan: make "choose a demo scenario, then Check with OmniSyn" reliable

Branch: `fix/fee-sheet-scenario-check`. Builds on `docs/work/fee-sheet-scenario-dropdown/plan.md` (PR #19). Read `docs/architecture/interface-and-forms.md` first (fee sheet is a legacy form).

## 0. Findings (causes, from the code and `tmp/orch/evidence-scenfix.txt`)

1. **Check pressed right after the choice is lost (live: `immediate` mode, S01 and S08 gave no result in 20 s).** `onDemoChange()` (`public/js/omnisyn-fee-sheet.js`) ends in `form.submit()`, which navigates the frame. A Check click made before the new page is up starts a `fetch` that the navigation destroys, and the old toolbar is still clickable meanwhile. Nothing shows the presenter that a reload is under way. Clicks 1.5 s later, or once the new toolbar exists, work (`delay1500`, `toolbar-appears`: all correct). The dropdown "not working" is this timing: the fill is applied only after the reload, so any action taken on the old page is discarded.
2. **Lines from earlier scenarios stay on the sheet and are sent to the check (live: S22 and S26 got `ADVISORY` instead of `CLEARED`).** `missingCodes()` only adds. The core fee sheet re-renders posted `bill[n]` rows on every `newcodes` submit, so lines accumulate (evidence: `SA710B+SA702B+...+OSD-2B-POLYP` for S26) and `buildData()` posts all of them, so the check judges a mix. The capture script avoids this: `clearLines()` ticks every `bill[n][del]` box and saves with `bn_save_stay` before each scenario. A presenter doing several scenarios on one visit gets wrong results. (Scenarios that happened to match, e.g. S01 to ERR-18, only passed because the extra lines did not change the status.)
3. **A check already in flight when another scenario is chosen can paint a stale status** over the new scenario (same class of problem as 1, no guard exists).
4. Not causes (checked): fill application (`applyFill`, flag store, TTL, bfcache) works in all 28 live runs (`panelFilled=true`, no JS errors); the server parser already ignores `del`-flagged rows (`src/Mapping/FeeSheetPostParser.php:32`).

Billing rows: `newcodes` only adds unsaved rows to the re-rendered page (`interface/forms/fee_sheet/new.php`, around lines 695 and 1595, rows without `[id]`); nothing is stored until Save. Saved rows carry `[id]` and are deleted by the `[del]` box on Save only; the page preserves a ticked Delete across re-renders (`new.php` ~1347, 1520). The engineer must re-verify this in the live run and report if it differs (the earlier plan said "stores at once"; that wording is to be corrected in the walkthrough text).

## 1. Goal and non-goals

**Goal.** After a presenter chooses a scenario, pressing **Check with OmniSyn** (at any moment, including immediately) yields the status in `docs/omnisyn/walkthrough/capture/scenarios.json` for that scenario, whatever scenarios were chosen before on the same visit, and the presenter always sees what the page is doing.

**Non-goals.** No core fee sheet change. No new PHP, schema or endpoint unless the engineer proves it is needed (then stop and ask). No auto-run of Check after a choice. No physical deletion of saved billing lines by the dropdown. No change to scenario data.

## 2. Design (module only: `oe-module-omnisyn/public/js/omnisyn-fee-sheet.js`, `templates/omnisyn/toolbar.html.twig`, `public/css/omnisyn.css`)

**A. Other lines are marked for deletion, not removed.** When a scenario is chosen and confirmed, every billing row whose `TYPE|code` is not one of the scenario's codes gets its `bill[n][del]` checkbox ticked (and struck through by calling the page's own `toggleDeleteStrike` when it exists); a row that is one of the scenario's codes gets it unticked. This is done (i) before the `newcodes` submit, so the re-render keeps the ticks, and (ii) in place when nothing needs adding (no reload). Result: the check (which ignores `del` rows) sees exactly the scenario's lines, unsaved rows disappear from the check at once, saved rows are deleted only if the clerk presses Save (the same way the walkthrough's `clearLines` does) and the clerk can untick one. Rows already billed are untouched (no `[del]` box). The confirm text states it ("Other lines on this sheet will be marked for deletion; nothing is deleted until you Save"), via `xla` in Twig, with the existing `-fill` and `-nostore` variants updated alike. Rejected: really deleting (destructive, needs a Save, may hit real patient lines; the dropdown is demo-only but keep the confirm); leaving lines and hiding them from the check only (the sheet would show lines the check ignores); filtering at post time by scenario (hidden coupling, wrong if the clerk adds a line by hand).

**B. A scenario change locks Check and Save until the page is ready.** On confirmed change, set `scenarioBusy = true` immediately and synchronously: disable the Check button and the dropdown, set the toolbar's `aria-busy="true"`, and write "Adding scenario lines..." (`xla` attribute `data-msg-scenario-busy`) into the status area, replacing any old result. `onSaveClick` calls `preventDefault` and `stopImmediatePropagation` while `scenarioBusy` (Save is a core submit that would race the scenario submit). The new page starts clean (flag cleared, buttons enabled), applies the pending fill, then shows an enabled toolbar. If the reload never happens (storage/submit error path, `DEMO_CLEANUP_MS`, bfcache `pageshow persisted`, thrown error) the lock is released and the busy text removed. In the no-reload case the lock lasts only the synchronous fill. Rejected: queue the click and run Check after the reload (needs another carrier across the reload and silently runs a check the presenter may not expect); leaving the button live and aborting (the user sees nothing).

**C. Stale results are dropped.** A `checkGeneration` counter is bumped by every confirmed scenario change and by the Go back action; `runCheck()` captures it when it starts and, when the response arrives for an older generation, does not paint, store a marker, or let a pending Save proceed. A check in flight at the moment of the choice is also aborted (`AbortController` kept for it). The old result panel is cleared on a confirmed change (part of B).

**D. Presenter view meanwhile.** Choosing: confirm dialog (unchanged flow), then at once the busy text and greyed Check; after the reload: empty status area, filled toolbar, struck-through old rows, Check enabled. Check then answers.

## 3. Acceptance criteria

Jest (jsdom, `tests/js/`) A1 to A8; live (real browser, fresh stacks, patient and scenario ids from `capture/scenarios.json`, expected status = that file's `expected.status`) L1 to L5.

A1. After a confirmed change that needs new codes, and before the reload, the Check button is `disabled`, the Save buttons' clicks are default-prevented, the dropdown is disabled, and the status area shows the busy text from `data-msg-scenario-busy` (not an old result).
A2. A click on the Check button while A1 holds does not call `fetch`.
A3. On a form with rows `CPT4|X` (unsaved, no `[id]`) and `CPT4|Y` (with `[id]`), choosing a scenario whose codes are `CPT4|Y` and `CPT4|Z`: `bill[X][del]` ticked, `bill[Y][del]` not ticked, `newcodes` equals `CPT4|Z|` only. A row of the scenario that was ticked is unticked. A row with no `[del]` box (billed) is untouched.
A4. When every scenario code is already present: no `form.submit()`, ticks as in A3 applied in place, toolbar filled, lock released at the end.
A5. After the choice, a later Check posts the `bill[n][del]=1` field for every row that the choice ticked (the module's server-side parser skips rows marked for deletion, so they are not sent to OmniSyn). Ticked rows are never removed from the DOM.
A6. A check whose response arrives after a later confirmed scenario change does not change the status area text and does not call `proceed`/`requestSubmit`.
A7. Failure paths release the lock: `form.submit()` throwing, `DEMO_CLEANUP_MS` elapsing (fake timers), `pageshow` with `persisted: true`. Check is clickable again and the busy text is gone.
A8. All tests in `tests/js/omnisyn-fee-sheet.test.js` and `omnisyn-fee-sheet-demo.test.js` that exist today still pass unmodified (the tester may only add or extend for new behaviour), and `npm run lint:js` exits 0.

Live (set-up: `docs/omnisyn/walkthrough/README.md` "Fresh start with a local OmniSyn stack", `demo_clerk`, a new encounter per patient, confirm dialogs accepted; no JS console error throughout):
L1. Chain on one visit of `SYN-P01` with no manual cleanup: S01, S02, S03, ERR-18, S22, S26 in that order, each followed by Check after the reload: statuses equal the file (CLEARED, BLOCKED, ADVISORY, BLOCKED, CLEARED, CLEARED). Today S22 and S26 give ADVISORY.
L2. Immediate click: `selectOption` then Check click with no delay, for S01 on `SYN-P01` and S08 on `SYN-P09`: the Check button is disabled right after the choice, then enabled after the reload; a (second) Check press gives CLEARED and BLOCKED. No click ever ends with no result within 20 s.
L3. During the reload the toolbar shows the busy text; after it, the status area is empty until Check is pressed.
L4. After the chain in L1, the sheet shows the earlier lines struck through with Delete ticked and only the current scenario's lines un-ticked; reloading the sheet without Save shows no deletion in the database (the rows saved before are still there); pressing Save stay then removes the ticked saved rows.
L5. The remaining rows of `results-all.json` (P06 S18, S34, S35, S37, S38, S39, S40; P04 ERR-15; P03 S10, S25; P05 S12; P14 S31, ERR-25; P15 S33) still match the file after the fix, each chain on its own patient with no manual cleanup.

## 4. File ownership

**Engineer** (under `interface/modules/custom_modules/oe-module-omnisyn/`): `public/js/omnisyn-fee-sheet.js`, `templates/omnisyn/toolbar.html.twig`, `public/css/omnisyn.css`; `docs/omnisyn/walkthrough/README.md` (subsection "Fill a scenario from the fee sheet": new behaviour, correct the "stored at once" claim; run `node render-readme.mjs --check`). Nothing else; PHP only if proven needed and reported first.
**Tester:** `tests/js/**`, `tests/**`, `acceptance/**` (Jest additions for A1 to A8 in new files or additions to the two existing files; live driver script under `tmp/` or `acceptance/`). Never product source.
**Off limits to the engineer:** all tests and fixtures, evaluator configs (`phpunit*.xml`, `phpstan*`, `eslint.config.mjs`, `jest.config.js`, `.github/**`, `.claude/**`), `AGENTS.md`, `sql/**`, `version.php`, `interface/forms/fee_sheet/**`, `library/**`, core `src/**`.

## 5. Invariants at risk

- Core untouched, module boundary: only module paths; check `git diff --name-only master` shows nothing outside the module (and `docs/work`, `docs/omnisyn`, tests).
- Clinical data: nothing is deleted by the dropdown; only ticks that Save acts on, behind the confirm. Guard: A3, L4, confirm text.
- Twig only, `xla`/`xlt` for new strings; Twig compilation tests must still pass.
- Strings: no patient data into storage; no change to flag content.
- Gates: `npm run lint:js`, jest, the Twig isolated tests, `node render-readme.mjs --check`, `phpunit-isolated`.

## 6. Risks and open questions (defaults chosen)

- **Marking rows for deletion versus leaving them.** Default: mark (A). If a presenter wants an earlier line kept, unticking is one click. Alternative for the user: tick nothing and only warn.
- **Saved rows ticked then page abandoned**: nothing is deleted, no risk; but pressing Save later on that sheet deletes them. Disclosed in the confirm text.
- **`toggleDeleteStrike`** is a core page function; used only if `typeof` is a function, otherwise ticking alone.
- **Core re-render preserving `[del]` for unsaved rows** is by reading `new.php`, not run: if live L4 shows an unsaved row losing its tick or reappearing, the engineer reports and the fallback is to remove unsaved rows (no `[id]`) from the DOM directly before the submit.
- **Queue-then-run Check** was rejected for now; ask if a presenter wants one-click choose-and-check (it would be a separate option).
- Not verified here: Safari/Firefox behaviour of a disabled button during navigation.
