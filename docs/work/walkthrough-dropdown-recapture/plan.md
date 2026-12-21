# Plan: recapture the walkthrough with the Demo scenario dropdown (README and PDF)

Branch: `docs/walkthrough-dropdown-recapture` (do not switch). Docs-only task, no product code (AGENTS.md rule 9 allows a trimmed pipeline: plan, engineer edits scripts and text, orchestrator runs the live capture, tester runs checks, one critic round).

## 1. Goal and non-goals

**Goal.** Re-run the whole walkthrough on fresh throwaway stacks so every screenshot shows the current module (Bootstrap-themed toolbar, result panel, badges and dialog from PR #26), so the fee-sheet steps that the dropdown can fill are driven through the "Demo scenario" dropdown (PR #27 behaviour: unsaved lines of the previous scenario removed, dropdown back on the placeholder), and so the README has a visible section that shows the dropdown itself. Regenerate `README.md` from the new `observed.json`, correct the hand-written prose that the module changes made stale, and reprint `omnisyn-walkthrough.pdf` from the new README.

**Non-goals.** No product change (module, `src/`, `library/`, `interface/` outside docs). No change to the 40-step structure, step slugs or the 80 `screenshots/NN-*.png` names. No new scenarios. The OmniSyn contract and expected statuses in `scenarios.json` are not edited to fit an observation. No shared demo API, no reuse of an existing stack. No commit of a PDF generator unless the user says so (open question 1).

## 2. Design

Today (`capture/capture.mjs`): every fee step is filled by hand. `runFeeStep` adds each code with `addCode` (code type radio, search, pick result) and `fillPanel` sets the toolbar from `scenarios.json`. The dropdown is only described in README text and in the coverage phrase "In the dropdown, checked live, not screenshotted". The new capture closes that gap.

### (a) Which steps use the dropdown, and the dropdown shots

- **Dropdown-driven fee steps.** In `runFeeStep`, when the page's `#omnisyn-demo-scenario` lists an option whose value equals `step.id`, select it, accept the native `confirm()` (Playwright `page.on('dialog')`, which also records the dialog text), wait for the lock to clear (busy text gone, select enabled, toolbar filled), then take the existing input shot. Codes and panel come from the dropdown, not from `addCode`/`fillPanel`. Rendering provider and the step's `encounterDate` handling stay as today (the dropdown does not set the visit date; the dropdown selects "Doctor, Demo" itself, the existing `selectProvider` before Save stays). Every other step keeps the manual path: the gap step S41 (not in the dropdown by design), `replay-late-1` and any step whose id is not listed (UNPRICED is listed only after the site-local code exists, so it follows the same rule, whichever way the run goes). Record `filledBy: "dropdown" | "manual"` per step in `observed.json`.
- **Cross-check, not trust.** After a dropdown fill, read back claim type, care setting, gross, extra fields, oncology rows and the code lines, and compare them with `scenarios.json`. Record `dropdownFillMatches` and the differing keys. A difference is a `PROBLEM` line (exit 1), not silently accepted; the known stand-ins (S05, S18 claim type left empty) are the module's documented behaviour and must be reconciled by the orchestrator, not hidden.
- **Dedicated dropdown shots (new, outside the 80).** Taken once, in group A, on SYN-P01's visit after the toolbar step, without pressing Check (no OmniSyn usage is drawn): (1) closed, placeholder "Demo scenario" visible with an empty toolbar; (2) open list; (3) after choosing S01: its line and toolbar filled, select back on the placeholder; (4) after then choosing S03 (two lines): S01's unsaved line gone from the page (not struck through), S03's lines and toolbar values only; (5) the busy state "Adding scenario lines...", if capturable (below). The confirm text is recorded as text in `observed.json` because a native dialog cannot be screenshotted.
  - Open list: a headless native `<select>` popup is not in page screenshots. Show it by setting `select.size` to the option count (capped to a readable number) just before the shot, and say so in the README caption. Do not fake it with an image edit.
  - Busy state: delay the fee-sheet form POST with `page.route` (about 2 s) so "Adding scenario lines..." is on screen when the shot is taken; remove the route afterwards. If it still cannot be captured, omit shot (5), record `busyShot: false` with the reason, and say so in the README; do not substitute a mock.
- **Where the files go.** `tests/Tests/Isolated/Modules/OmniSyn/acceptance/walkthrough/checks.mjs` pins `screenshots/` to exactly 80 PNGs, rejects non-PNG entries (so no subfolder) and requires every PNG to belong to a step. So the dropdown shots go in a new sibling folder `docs/omnisyn/walkthrough/screenshots-dropdown/` (named `D1-...png` to `D5-...png`), described by a new top-level key `dropdownDemo` in `scenarios.json` (id, file, caption, scenarios chosen), not by new `steps`. Rejected: adding steps (breaks the 80/40 pins and the c4 coverage numbering), putting them in `screenshots/` (breaks c3), a folder inside `screenshots/` (breaks c3).

### (b) Script and text changes (engineer)

- `capture/capture.mjs`: dropdown path in `runFeeStep` with manual fallback (an env switch `CAPTURE_FILL=manual` forces the old path, default dropdown); dialog handler for the confirm; read-back cross-check; `filledBy`/`dropdownFillMatches` in the record; the dropdown demo block in `runSetupGroup`; computed-style record for the toolbar (Check button and select carry Bootstrap classes `btn` and `form-control`, result panel badge carries `badge`) in `observed.json` as `styling`, so the Bootstrap claim is checked by data, not only by eye; usage text updated.
- `capture/scenarios.json`: add `dropdownDemo` only. `capture.mjs --check` must still exit 0 and keep validating `steps`.
- `capture/render-readme.mjs`: new generated block `dropdown-demo` (images from `screenshots-dropdown/`, captions, confirm text from `observed.json`); step text says "Chosen in the Demo scenario dropdown" when `filledBy` is `dropdown`, and the manual wording otherwise (`feeInput`); `--check` also verifies the new images (exist, PNG signature, under the existing size limit, each referenced once) and that no file in `screenshots-dropdown/` is unreferenced; `--prune-stale` covers the folder. `PHRASES` and `coverage.json` are unchanged (no scenario id changes status; the phrase "In the dropdown, checked live, not screenshotted" stays true for ids without a step).
- `capture/readme-text.json`: update the descriptions of steps that now use the dropdown only where they say the clerk adds the lines by hand; keep the fee-sheet-toolbar step text (manual search remains documented as the underlying way to add a code).
- `README.md` outside markers: add the `<!-- BEGIN dropdown-demo -->` / END pair under "Fill a scenario from the fee sheet".

### (c) Screenshots and prose

- **All 80 `screenshots/*.png` are recaptured** (styling changed everywhere: login picker aside, every toolbar, panel, badge and dialog). Plus the new `screenshots-dropdown/` set. Capture order and rules are unchanged: groups H, A, B, C, D, E, G, F, one run on fresh volumes (the dated H steps first, F last).
- **Stale prose to rewrite** (engineer, values taken from the repo, not from memory):
  - Bullet "Other lines are marked for deletion, not removed" and the sentence "Lines that were only on the page (not saved) disappear at the reload": now unsaved lines of an earlier scenario are removed from the page at once (also when no reload is needed); only saved lines are ticked for deletion and struck through until Save; billed lines are untouched.
  - Bullet "The page is locked while it reloads": add that the dropdown returns to the placeholder when an attempt ends without a reload (lock timer, cleanup timer, bfcache restore, failed submit), so the same scenario can be chosen again.
  - "Leftover lines" bullet under group B: mention that the dropdown clears unsaved leftovers.
  - Counts in "Fill a scenario" ("47 of the 48", "Only 20 of them have screenshots"): recompute from the module's scenario data file and `coverage.json`/`scenarios.json`, do not carry over.
  - Hand-written dates (for example "The 2026-12-19 capture ran on a stack provisioned with the overlay", the PDF note at line 11): set to the run date. Dates of 2026-12-14/15 that cite live evidence or the simulator probe stay.
  - Any appearance wording (badge, panel, dialog, button) in `README.md` and `readme-text.json`: `grep -n -i 'badge\|colou\?r\|green\|red \|amber\|border'` and reconcile with the new screenshots (badge text "OmniSyn: OK" etc. is already stated; check it still matches).
  - Any claim in `docs/omnisyn/walkthrough/README.md` that "the capture fills the toolbar by hand".

### (d) PDF

`omnisyn-walkthrough.pdf` has no committed generator. After the final `render-readme.mjs`, the orchestrator reprints the README the same way as before: render the markdown to HTML with images embedded (resolving `screenshots/` and `screenshots-dropdown/` paths), print with the Chromium from `~/.cache/ms-playwright` (A4, backgrounds on) through `page.pdf`. The script lives in `tmp/` outside the tracked tree and is not committed. Update the README's PDF note (date, image count: computed from the folders). Compare with the old PDF (`git show HEAD:docs/omnisyn/walkthrough/omnisyn-walkthrough.pdf`) for page count and size; a large size jump is reported, not hidden.

### Who does what

Orchestrator alone: builds and destroys both stacks, holds the integration key, runs `capture.mjs` per group, `record-outbox.mjs`, `render-readme.mjs --prune-stale`, the PDF print, all gates, `check:lane`, commits. Engineer: edits scripts and text only, never runs a live stack, never sees the key. If a live run exposes a script defect, the orchestrator sends the finding back to the engineer; a failed group on fresh volumes means both stacks are rebuilt and the whole set re-run (H, C, G, F are not repeatable on used stacks; A, B, D, E are).

Rejected alternatives: drive every step by hand again and only add dropdown shots (the user asked that the walkthrough show use of the dropdown, and the dropdown fill is the product's own path, so it should be the tested path); a mock page for the open list or the busy text (not a screenshot of the product); partial recapture of changed screens (styling touched all of them, and a partial run on a used stack gives wrong statuses).

## 3. Acceptance criteria

`W=docs/omnisyn/walkthrough`, run from the worktree root. Live items are shown by the orchestrator's raw log and files; the tester checks the files and runs the non-live commands.

1. `cd $W/capture && node capture.mjs --check` exits 0.
2. Capture ran on stacks created for this run (new compose project names, empty volumes, mount path of the OpenEMR container is this worktree per `docker inspect`): groups H, A, B, C, D, E, G, F each exit 0, in that order. After teardown, `sudo -n docker ps -a`, `docker volume ls` and `docker network ls` list nothing of the run's projects and the env file does not exist.
3. `cd $W/capture && node render-readme.mjs --check` exits 0 (links, images each referenced once, PNG signatures, size limit, README equal to the render of `observed.json`), and it now also covers `screenshots-dropdown/`.
4. `ls $W/screenshots/*.png | wc -l` prints 80, `git diff --name-only -- $W/screenshots | wc -l` prints 80 (every one rewritten, no names added or removed), none is over 400 KiB (`find $W/screenshots $W/screenshots-dropdown -name '*.png' -size +400k` prints nothing).
5. `ls $W/screenshots-dropdown/*.png | wc -l` equals the number of `dropdownDemo` entries with a file in `scenarios.json` (computed), and is at least 4 (placeholder, open list, first selection, second scenario replacing the first). The busy-state shot exists or `observed.json` and the README say why not.
6. `observed.json` parses; every record has `capturedOn` equal to the run date (`date +%F`, or the two days of a run across midnight); none has `failed: true`. For every fee step and `replay-late-1`: `observedStatus` equals the expected status in `scenarios.json` and `matchesExpectation` is true (the same rows that differed in the previous capture may differ again only for a reason the README status block states; zero new differences, computed by a script that prints id, expected, observed, verdict). The README status block is consistent with that script.
7. `observed.json` has `filledBy: "dropdown"` for every fee step whose id is listed in the dropdown and `"manual"` only for steps not listed (S41's gap step, `replay-late-1`, and UNPRICED if not listed); the list is printed by a script and matches the options in the module's scenario data file. Every `dropdown` record has `dropdownFillMatches: true`, or the differences are named in the README.
8. Dropdown demo: `observed.json` records the confirm text of the dialog and, for the "second scenario" shot, that the first scenario's line is no longer on the page (line count and codes read back) and the select value is empty. The tester opens shots D1 to D4 and states: placeholder text "Demo scenario" visible (D1); a list of scenario titles (D2); S01's line and filled toolbar (D3); only S03's lines, no struck-through line (D4).
9. Bootstrap styling: `observed.json.styling` shows the Check button with class `btn`, the dropdown with `form-control`, and a result badge with `badge`; a stranger opening `screenshots/04-fee-sheet-toolbar-output.png`, `05-s01-cleared-output.png`, `06-s02-screening-blocked-output.png` sees a button, form controls and a coloured status badge in the OpenEMR theme, and the same elements differ visibly from the previous version of those files (`git show HEAD:<path>` compared by eye or by a differing hash).
10. Stale prose: `grep -c 'disappear at the reload' $W/README.md` prints 0 for the statement about unsaved lines; the bullets named in section 2(c) state the new behaviour (unsaved lines removed at once, saved lines ticked and struck through until Save, dropdown returns to the placeholder). `grep -n 'capture of 2026-12-19' $W/README.md` prints nothing, and the hand-written run-date sentences carry the run date. The counts in the "Fill a scenario" paragraph equal the computed values (scenario data file option count, number of steps with `filledBy: dropdown` or `coverage.json` entries "Captured").
11. `README.md` contains the `dropdown-demo` block with each `screenshots-dropdown` image once, and the step text of dropdown-driven steps names the dropdown (`grep -c 'Demo scenario dropdown' $W/README.md` is at least 1 more than before).
12. PDF: `$W/omnisyn-walkthrough.pdf` exists, starts with `%PDF`, is newer than the final README, `pdfinfo` reports a page count not smaller than the old file's, `pdfimages -list` lists at least 80 plus the number of dropdown shots, and `pdftotext` finds "Demo scenario" and the run date. Size and page count are reported next to the old values.
13. Secret and personal-data hygiene, with key, id and base URL loaded from the env file without echo: `grep -rF` of each over `$W` (excluding `capture/node_modules`) prints nothing; the same `grep -a -F` over every PNG and over the PDF prints nothing; `git diff | grep -nE 'OMNISYN_INTEGRATION_KEY=|[Aa]uthorization:|[Bb]earer |BEGIN [A-Z ]*PRIVATE KEY'` prints nothing; the settings, test-connection and back-office shots (steps 22, 26, 29, 31, 34, 35, 36, 39) show base URL and integration id masked and the key field empty (manual look, recorded). Patients in every image are `SYN-P01` to `SYN-P16`; no real name, email or user home path appears in README, PDF text (`pdftotext | grep -E '/home/|@'` prints nothing but documented demo values) or `observed.json`.
14. Existing checks not worse: `node tests/Tests/Isolated/Modules/OmniSyn/acceptance/walkthrough/run-all.mjs` fails the same checks as on `master` and no more (c4_coverage fails on master since PR #23 for an unrelated phrase list; it may keep failing, no other check may start failing); `vendor/bin/phpunit -c phpunit-isolated.xml --filter OmniSyn` has no new failure compared with master; the walkthrough Jest or node tests, if any, are unchanged and green.
15. Scope: `git diff --name-only master...HEAD` lists only `$W/**` (README.md, screenshots, screenshots-dropdown, capture scripts and json, the PDF) and `docs/work/walkthrough-dropdown-recapture/`. `git ls-files $W/capture/node_modules | wc -l` prints 0; `package-lock.json` unchanged. `npm run check:lane -- --role engineer --base <sha>` and `--role tester` exit 0. No `.env`, key file or `tmp/` script is staged.
16. Total image weight is computed and reported (sum of `stat -c %s`), with the previous total; a rise above 1.25 times the previous total needs a stated reason.

## 4. File ownership

- **Engineer may edit:** `docs/omnisyn/walkthrough/capture/capture.mjs`, `render-readme.mjs`, `readme-text.json`, `scenarios.json` (only the new `dropdownDemo` key), `coverage.json` only if a counted fact changes, `docs/omnisyn/walkthrough/README.md` outside the generated markers plus adding the new marker pair. Must not edit: `tests/**`, `observed.json`, any PNG or the PDF by hand, any product path, `.claude/**`, `AGENTS.md`, `CLAUDE.md`, evaluator configs.
- **Orchestrator (generated artifacts, live runs):** `screenshots/*.png`, `screenshots-dropdown/*.png`, `capture/observed.json`, generated blocks of `README.md` via `render-readme.mjs`, `omnisyn-walkthrough.pdf`, `tmp/` scratch.
- **Tester may edit:** `tests/**` only (for example an isolated check that `screenshots-dropdown/` files match `scenarios.json.dropdownDemo`, or that every `filledBy: dropdown` record matches the module's scenario data file). Read-only verification of everything else. Must not see the engineer's report. If the existing `checks.mjs` needs a change to accept the new folder, the tester proposes it to the orchestrator; the engineer never edits it.
- **Critic:** read-only; opens a sample of PNGs (D1 to D4, 04, 05, 06, one each of groups C, D, G, F) and the PDF.

## 5. Invariants at risk

- Secrets and personal data never in the repo: guarded by `secrets.mjs` masking, the capture's refusal to screenshot a page showing a key, and criterion 13 on text, PNG bytes and PDF.
- No product code, ACL, schema or clinical-write change: guarded by criterion 15 and the lane check; PHP gates are no-ops (confirm with `git diff --name-only`).
- Observed values come from the run: the engineer cannot edit `observed.json` or generated blocks; `render-readme.mjs --check` fails when README differs from the render.
- Core must not name module classes, strict types, PHPStan baseline: not touched (no PHP changes).
- Conventional Commits and the attribution trailer on each commit (for example `docs(omnisyn): recapture the walkthrough with the demo scenario dropdown`), no `!`.

## 6. Risks and open questions

Open questions for the user:
1. Should the PDF print script be committed (for example `capture/print-pdf.mjs`)? Default: no, one-off in `tmp/`, as today. The README note says it is not reproducible by the repo.
2. Are dropdown shots in a separate folder `screenshots-dropdown/` acceptable? The alternative (extra steps in `screenshots/`) needs the tester to change the 80/40 pins in `checks.mjs`.
3. Is the "open list" shot acceptable as an inline expanded list (headless Chromium cannot screenshot the native popup)?

Risks:
- One visit per patient per day, and OmniSyn keeps usage and decided tasks: only fresh stacks give the expected statuses; a failed H, C, G or F group forces a full rebuild. The dropdown demo shots press no Check, so they draw no usage.
- Dropdown fill can differ from `scenarios.json` (stand-ins such as S05, claim type left empty in S18, S36/S44 visit dates not set by the dropdown); the read-back cross-check turns this into a visible finding rather than a wrong screenshot.
- The dropdown's confirm is a native dialog; a missing handler hangs the run. The busy state is short-lived and may need the route delay; if it cannot be captured it is omitted and stated.
- Screenshot size: Bootstrap styling can change PNG sizes; the 400 KiB per-file limit in `render-readme.mjs` may be hit by tall fee sheets (criterion 4, 16).
- The seed sets birthdays and ages relative to the run day, so images differ beyond styling; expected.
- Chromium only; Docker needs `sudo -n`; if no Chromium or no Docker is available the task stops with that report, no images are faked.
- Existing `checks.mjs` pins (80 PNGs, 40 steps, coverage phrases) constrain the design; c4_coverage is already red on master and must not be used as a signal for this change.
