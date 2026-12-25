# Plan: pair each OpenEMR step with the OmniSyn step that shows its result

Branch: `docs/omnisyn-walkthrough-pair-per-scenario` (already checked out; nobody switches, commits or pushes except the orchestrator).
Paths below are relative to `docs/omnisyn/walkthrough/` unless they start with `tests/`.

## 1. Goal and non-goals

**Goal.** A reader of `README.md` and `omnisyn-walkthrough.pdf` sees an OpenEMR action (a fee-sheet Check or Save, a task answer, an admin step) and, right after it, the OmniSyn screen that shows its result (claim on Screen 4, task on Screen 6, accident record on Screen 2, e-LOG desk on Screen 7, audit on Screen 3). Today the 51 claim views (group L, steps 79 to 129) sit in one block far from the fee steps they show, and the user wants "OpenEMR, then immediately OmniSyn".

**Non-goals.**
- No recapture. `capture.mjs` is not run. Nothing under `screenshots/`, `screenshots-dropdown/`, `screenshots-start/` changes, and neither do `capture/observed.json`, `capture/scenarios.json` or `capture/capture.mjs`.
- No renumbering and no rename: the 131 step ids, the capture numbers (step N = position in `scenarios.json`) and the PNG names `NN-<slug>-input|output|printout.png` stay as they are.
- The text inside each step (description, expected, observed, tables, images) does not change; only an anchor line and a pair line are added to each step.
- No change to OmniSyn module PHP, to the capture order, or to the group letters of `scenarios.json`.

## 2. Design

**Numbers stay capture numbers (recommended and chosen).** Screenshots, `observed.json`, coverage text, `{step:id}` tokens and the existing tests all key on them. The README therefore reads in pair order with non-ascending numbers. It already does that today (K and L stand before F; I and J come last), so readers are used to it. A reader's note explains it. Rejected: renumbering in reading order (breaks PNG names, observed.json, recapture); duplicating steps (breaks "every step appears once").

**Where the order lives.** The README body is hand-placed `<!-- BEGIN step:ID -->` blocks that `render-readme.mjs` fills in place, so the order is a property of `README.md`. To stop it drifting, a new data file `capture/pairs.json` states the blocks (below) and `render-readme.mjs --check` verifies the README against it. Rejected: generating the whole body from `pairs.json` (the section intros between steps are hand text and would have to move into JSON); adding fields to `scenarios.json` (the capture reads it, and the capture version must not change).

**Pair block.** A block is a run of consecutive steps: its OpenEMR steps first, then the OmniSyn steps that show them. Rules:
1. A fee step is followed immediately by its claim view (`kind: claimview`, found through `scenario`, the existing `viewOfFee()` relation).
2. A cluster whose OmniSyn step covers several scenarios (Screens 2, 6, 7) keeps its OpenEMR steps together, then its OmniSyn steps, in this order: Screen 2/6/7 step, then claim views in fee-step order. The order is causal: the claim decisions of S38 and S39 cite the dismissal made on Screen 6 in step 29, so step 29 must be read first.
3. Group K stays one block in its current order (its OmniSyn steps 75 to 78 already follow the trail); it only gains links.
4. Steps with no OmniSyn partner are one-step blocks marked "OpenEMR only" with the reason.
5. Steps 130 and 131 summarise several scenarios and have no single partner. They form a closing section "OmniSyn after the whole run" with links back to the steps they summarise (130: steps 22, 29, 31; 131: the task decisions of 22, 29, 31 and the claim decisions of 92, 98, 99, 117, 122, 126). Rejected: attaching 130 after step 31 (its capture is taken after all claim decisions, so it is a whole-run view; see open question 1).

**Section layout of `README.md`** (H2 headings; step headings stay `### Step NN: ...` at H3 and unchanged):
`How the steps are paired` (new reader's note) -> `L. The insurer in OmniSyn` (kept, now an overview: the existing `insurer-intro` and `insurer-claims` blocks and prose, no step blocks, text edited to say the steps stand next to their fee step) -> `A. Setup` -> `B` -> `C` -> `D` -> `E` -> `G` (with its L steps interleaved) -> `K` -> `F` -> `I and J` (each fee step followed by its claim view) -> `OmniSyn after the whole run` (no group letter, so it does not collide with the single-capital group heading pattern) -> the existing Coverage, Divergence, Cleanup and Regenerate sections. L-step blocks stay under whichever H2 holds their partner. Section intros that say "stands before section F" or "README order, not run order" are updated by the engineer; sentences that existing checks quote (for example "Decisions are posted only in steps 22, 29 and 31 ...") are kept verbatim.

**Pair line and cross-reference links.** `stepBlock()` in `render-readme.mjs` emits, for every step, an anchor line `<a id="step-NN"></a>` directly above the `### Step NN:` heading and, under the `**System:**` line, one pair line built from `pairs.json` and new label templates in `readme-text.json` `labels`:
- OpenEMR side: `**Pair NN, OpenEMR side.** Result in OmniSyn: [step MM](#step-MM) (Screen S).`
- OmniSyn side: `**Pair NN, OmniSyn side.** Shows the result of [step KK](#step-KK) (OpenEMR).`
- Unpaired: `**Pair NN, OpenEMR only.** <reason from pairs.json>.`
- Summary steps: `**Whole-run view.** Summarises [step 22](#step-22), ...`

`NN` is the number of the first step of the block (two digits), computed, not typed. Existing sentences (`insurerViewLink`, `tokenOnBill`) stay as they are.

**PDF.** `make-pdf.mjs` prints `README.md`, so the PDF follows the README order with no ordering code. Two small changes: `markdownToHtml` must pass a line that is only `<a id="..."></a>` through as a real anchor (today `inline()` would print it as escaped text), and in-page `#step-NN` links then work in the PDF. The "links are not clickable between files" note stays true. The page count changes; `make-pdf.mjs` rewrites `pdf.pages`, `pdf.printedOn` in `readme-text.json` and re-renders until stable (existing loop).

## 3. Mapping of the 131 steps (step number = capture number; role = system of the step)

`O` = openemr (clerk or admin), `S` = omnisyn. Block id = number of the block's first step. The order of the table is the README order.

| Block | Steps in README order (role) | Notes |
|---|---|---|
| 01 | 01, 02, 03, 04 (O) | Setup, OpenEMR only |
| 05 | 05 (O), 79 (S, Screen 4) | S01 |
| 06 | 06, 80 | S02 |
| 07 | 07, 81 | S03 |
| 08 | 08, 82 | S18 |
| 09 to 19 | each `N` then `N + 74`: 09/83, 10/84, 11/85, 12/86, 13/87, 14/88, 15/89, 16/90, 17/91, 18/92, 19/93 | one pair each; the scenario of each is the `scenario` field of the claimview step |
| 20 | 20 (O) | S41 gap: no claim exists, OpenEMR only |
| 21 | 21 (O), 22 (S, Screen 6), 94 (S, Screen 4) | S34 task, then claim |
| 23 | 23, 95 | S35 |
| 24 | 24 (O), 25 (O), 26 (S, Screen 2), 96 (S), 97 (S) | S36 and S37; 26 shows both accident records |
| 27 | 27 (O), 28 (O), 29 (S, Screen 6), 98 (S), 99 (S) | S38 and S39; rulings before claim decisions |
| 30 | 30 (O), 31 (S, Screen 6), 100 (S) | S40 |
| 32 | 32 (O), 33 (O), 34 (S, Screen 7), 101 (S), 102 (S) | S22 and S26 |
| 68 | 68 to 74 (O), 75 to 78 (S) | Group K, order unchanged; 75, 78 link to 69, 71, 72, 74; 76, 77 link to 74 |
| 35 | 35, 36 (O) | Admin, OpenEMR only |
| 37 | 37 (O), 38 (O admin), 39 (S, Screen 3) | REPLAY; 39 is the audit of the late delivery |
| 40 | 40 (O) | Reset demo, OpenEMR only |
| 41 to 67 | each fee step `N` then `N + 62`: 41/103 ... 67/129 | one pair each, S04 ... S48 |
| 130 | 130 (S, Screen 6) | whole-run view |
| 131 | 131 (S, Screen 3) | whole-run view |

Every step 01 to 131 appears in exactly one row. Fee step to claim step pairs for blocks 05 to 19 and 41 to 67 are derived from `scenarios.json` (`kind: fee` with `scenario` equal to the id of a `claimview`); `pairs.json` holds only the clusters, K, F, the unpaired steps and the summaries, and the render script fills the simple pairs itself.

## 4. Changes by file

Engineer (`capture/**` and README hand text only):
- `capture/pairs.json` (new): clusters, K, F block, unpaired steps with a reason, summary steps with the steps they summarise.
- `capture/render-readme.mjs`: read `pairs.json`; derive the simple pairs; emit anchor and pair line in `stepBlock()`; extend `check()` with: README step order equals the order derived from `pairs.json` plus the derived pairs; every step has exactly one `<a id="step-NN">`; every `](#step-NN)` link resolves to an anchor; each block is contiguous with OpenEMR steps before OmniSyn steps; claim view directly after its fee step in simple blocks. No change to how any existing block body is produced.
- `capture/readme-text.json`: new `labels` keys for the four pair-line templates; `pdf.*` is rewritten by `make-pdf.mjs`.
- `capture/make-pdf.mjs`: pass `<a id>` lines through; nothing else.
- `README.md`: move the step marker blocks into the order above; add the reader's note; turn section L into an overview; add the closing section; edit hand prose that states the old placement; then regenerate.

Regenerate (never `capture.mjs`), from `docs/omnisyn/walkthrough/capture`:
`node render-readme.mjs --prune-stale` (prune must remove nothing), `node render-readme.mjs --check`, `node make-pdf.mjs --check`, `node make-pdf.mjs`, `node make-pdf.mjs --verify`. The PDF needs `pdfinfo` and the Chromium named in `make-pdf.mjs`; if missing the engineer reports it and does not hand-edit the page count.

## 5. Acceptance criteria

Run from the repository root unless stated.

1. `git diff --quiet <base> -- docs/omnisyn/walkthrough/screenshots docs/omnisyn/walkthrough/screenshots-dropdown docs/omnisyn/walkthrough/screenshots-start docs/omnisyn/walkthrough/capture/observed.json docs/omnisyn/walkthrough/capture/scenarios.json docs/omnisyn/walkthrough/capture/capture.mjs` exits 0.
2. `README.md` has exactly 131 lines matching `^### Step (\d{2,3}): `, one per step of `scenarios.json`, and the set of heading lines is identical to the base README's (same numbers, same titles).
3. Every step `NN` has exactly one line `<a id="step-NN"></a>` and it sits directly above its heading; every `(#step-NN)` link in the README points to an existing anchor.
4. For every fee step that has a claim view (51 of them), the next `### Step` heading after it in the README is its claim view in blocks 05 to 19, 23 and 41 to 67 (the heading of step 79 follows step 05, 103 follows 41, and so on, up to 129 after 67). In the clusters 21, 24, 27, 30 and 32 all OpenEMR steps of the cluster precede all its OmniSyn steps, the heading sequence is exactly that of section 3, and no step of another block lies between them. Step 29 precedes steps 98 and 99.
5. The README heading sequence of steps 68 to 78 is unchanged and in that order; steps 37, 38, 39 are consecutive; step 130 and step 131 are the last two step headings before `## Coverage of CLERK_PARITY.md`.
6. Each step's pair line states the right partner: for each of the 131 steps, the number in its pair line (or the "OpenEMR only" or "Whole-run view" form) matches section 3. Unpaired steps are 01 to 04, 20, 35, 36, 40 only.
7. Apart from the added anchor line and pair line, the body of every `<!-- BEGIN step:ID -->` block equals the base README's block for that id, byte for byte.
8. The H2 sequence of the README is: reader's note, L overview, A, B, C, D, E, G, K, F, I and J, "OmniSyn after the whole run", then the base README's later sections. No step heading appears under the L overview.
9. `node docs/omnisyn/walkthrough/capture/render-readme.mjs --check` exits 0 (inside `capture/`, or by path), and `--prune-stale` prints no "removed stale" line.
10. `node make-pdf.mjs --check` exits 0, `node make-pdf.mjs --verify` exits 0, and `pdfinfo docs/omnisyn/walkthrough/omnisyn-walkthrough.pdf` reports the same `Pages:` as `pdf.pages` in `capture/readme-text.json`. The old page count (292 at the base) and the new one are both stated in the engineer's report.
11. The text of the PDF (`pdftotext`) holds the 131 `Step NN:` headings once each, in the same order as in the README, and the PDF contains internal link annotations for the pair lines (`pdfinfo` or a link dump shows more than zero `GoTo` links).
12. The module acceptance suite (`node tests/Tests/Isolated/Modules/OmniSyn/acceptance/walkthrough/run-all.mjs`) exits 0 after the tester has adapted the order checks, and no check was removed, skipped or loosened (every check that pinned the old order now pins the new one with the same strictness).
13. `npm run lint:js` on changed `.mjs` files exits 0; `codespell` on the changed files exits 0; `npm run check:lane -- --role engineer --base <sha>` and `--role tester` exit 0.

## 6. File ownership

- **Engineer may edit:** `docs/omnisyn/walkthrough/README.md`, `docs/omnisyn/walkthrough/omnisyn-walkthrough.pdf` (by running `make-pdf.mjs` only), `docs/omnisyn/walkthrough/capture/{pairs.json (new), render-readme.mjs, make-pdf.mjs, readme-text.json}`. Run `render-readme.mjs` and `make-pdf.mjs` only.
- **Engineer must not touch:** `capture/scenarios.json`, `capture/observed.json`, `capture/capture.mjs`, `capture/coverage.json`, any PNG, `tests/**` (including `tests/.../acceptance/**`, which it must not read), `.claude/**`, `AGENTS.md`, `CLAUDE.md`.
- **Tester may edit:** `tests/Tests/Isolated/Modules/OmniSyn/acceptance/**` only. Known checks that pin the old order and must be updated to the new one without weakening: `checks.mjs` around lines 244 to 270 (README step order, `GROUP_ORDER`, K before L before F, step under the heading of its group), `checks-k.mjs` around 699 to 713 (K between G and F, steps under K) and 1560 to 1562, `checks-l.mjs` around 1209 to 1237 and 1374 to 1376 (step order, `## L.` between K and F, L steps under `## L.`), and any other check that fails after the move. New checks from criteria 2 to 8 and 11 belong in the same folder. The tester writes from this plan and the repository, not from the engineer's report.
- **Planner:** only this file. **Critic:** read-only.

## 7. Invariants at risk (from `CLAUDE.md`)

- Lane rules: engineer must not modify an existing test, fixture or evaluator config; guarded by `check:lane` and by giving the order checks to the tester.
- "No skip/only/todo, no dropped assertions": the tester's rewrite of the order checks must keep the assertion count; guarded by `check:lane`.
- No product PHP, schema, ACL, FHIR or clinical-data code is touched; compliance and portal documents are not relevant.
- Docs facts must not go stale: the page count, PNG counts and dates in the README come from `make-pdf.mjs` and `render-readme.mjs`, never typed. Guarded by criteria 9 and 10.
- Secrets: no capture runs, so no key can reach `observed.json` or the README.
- JS style: new `.mjs` code has the license header and passes `eslint`; no new dependency.

## 8. Risks and open questions

Risks:
1. A hand edit that moves a marker block can change its body. Criterion 7 catches this.
2. Anchors: GitHub renders `<a id>` but a different Markdown viewer may show it as text. Accepted; the PDF is handled in `make-pdf.mjs`.
3. The claim decisions of S38 and S39 cite step 29, which is why the clusters put the Screen 6 step first; a different order would make the README read backwards.
4. The L overview sits before section A, so the reader meets the insurer text before the first claim view. If the user prefers it after K, only the position of that heading changes.
5. The PDF page count may move by a few pages from added lines; no fixed figure is required, only consistency.
6. Hand prose in sections K, L and the top of the README says "README order, not run order" and names the old group sequence; it must be reread in full, not only grepped.

Open questions for the user (defaults are in the plan; do not invent others):
1. Should step 130 (queue after the decisions) stay in the closing section (default) or follow step 31 in group G?
2. Is the pair id "Pair NN", the number of the first step of the block, acceptable as the label?
3. Is it acceptable that the K trail keeps its current order (OpenEMR steps 68 to 74, then OmniSyn 75 to 78) rather than interleaving 75 and 76 to 78 around 74?
