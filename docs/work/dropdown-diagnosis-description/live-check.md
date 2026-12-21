# Live check: criteria 6 to 9

Setup: fresh throwaway OmniSyn and OpenEMR walkthrough stacks (own project names, empty volumes), as in
`docs/omnisyn/walkthrough/README.md`. Confirm the bind mount points at this worktree and that the container copy of
`omnisyn-fee-sheet.js` contains the description step. Log in as `demo_clerk`.

## Criterion 6: description shows after the reload
1. Open the new fee sheet of demo patient SYN-P15, encounter of the day.
2. Choose scenario S33 in the demo dropdown and confirm the prompt.
3. Expected after the reload: the ICD10 row `K80.20` shows, in its description cell, the text stored in
   `icd10_dx_order_code.long_desc` for `formatted_dx_code = 'K80.20'` (active, valid_for_coding; newest revision).
   Read the expected text from the DB, do not copy it from a doc.
4. Expected: the HCPCS row `OS-POSTOP` still shows its own description, and the toolbar fills as before
   (claim type PRE_POST, care setting OUTPATIENT, gross 640).
5. Expected: no second K80.20 row, no row ticked for delete.

## Criterion 7: Save stores the description
1. Press Save on that encounter, then reopen it.
2. Expected: exactly one ICD10 `K80.20` line and one `OS-POSTOP` line; no line duplicated or lost.
3. Query: `SELECT code_type, code, code_text FROM billing WHERE pid = <SYN-P15 pid> AND encounter = <enc> AND activity = 1`.
   Expected: the K80.20 `code_text` equals the description shown on screen in step 6.3 (non-empty). If it is empty,
   stop and report: the problem is larger than display (plan risk 4).

## Criterion 8: re-select after a saved scenario
1. On the same encounter choose a second scenario that adds an ICD10 line (pick one from
   `data/demo_scenarios.json` for the same patient with an ICD10 code other than K80.20, or another patient's
   encounter with a prior unsaved scenario).
2. Expected: the first scenario's unsaved rows are gone from the page; saved rows not in the new scenario are ticked
   for delete; the new scenario's ICD10 rows show their descriptions; `newcodes` lists only the missing lines.

## Criterion 9: scenario without an ICD10 line
1. On a fresh encounter choose a scenario whose codes are all CPT4/HCPCS (for example S44).
2. Expected: behaviour as before the change: same lines added, CPT4/HCPCS descriptions as before, toolbar values filled,
   no console error, no text added to any other cell.

Not exercised unless done: an ICD10 code absent from `icd10_dx_order_code` (expect blank description, no error).
