# Addendum: the patient printout must show MAF so its numbers match the panel

Decision by the user (2026-12-23): the panel keeps showing Bill = gross before MAF (e.g. S$3,500) with a
"Claimable total" line. The patient printout (`patient_estimate.html.twig`, `PrintViewModel`) must show MAF too,
so that the figures on paper match the panel.

## Requirements
1. When the claim has `detail` with `maf_applied_sgd` > 0 AND `gross_before_maf` present (the same condition the panel
   uses in `PanelViewModel`), the printout:
   - shows **Total bill = gross before MAF** (S$3,500) in the items table, the "You pay today" note and the sentence;
   - adds a first row in "Who pays what": **Medication Assistance Fund (MAF)**, subline "Taken off the bill first",
     amount = MAF (S$1,120), before the employer plan row;
   - the payer rows plus "You" then add up to the Total bill.
   Without MAF (no detail, MAF null/0, gross missing) the printout is byte-for-byte what it is today.
2. Money format stays the printout format (`PrintMoney`).
3. The saved-fee-sheet matching (`FeeTotalMatcher`, items listed or withheld) must compare the saved lines against the
   same Bill figure the printout shows (gross when MAF applies), so the items still list when the fee sheet holds the
   gross bill. Check every other caller of the matcher/total comparison in the module (e.g. save-time checks, the
   panel's own comparison) and keep them consistent; report any you leave alone and why.
4. Add the label strings through `xlt` as the other labels are. No new core code; module only.
5. Update the module README if it describes the printout.
6. Patient-facing clinical/financial output: strict types, narrow don't cast, no exception text, PHPStan level 10 clean.

## Acceptance (tester writes, blind to the engineer)
- S31-shaped fixture (MAF 1120, gross 3500, corp 2000, ip 361, medisave 19, total 2380): printout Total bill S$3500,
  a MAF payer row S$1120 first, rows sum to the total, "You pay" S$0; no MAF fixture: unchanged output.
- Items listed when saved lines sum to 3500 with MAF; withheld when they sum to 2380 only if the matcher rule says so (state the rule in the test).
- Edge cases: maf 0, maf present but gross missing, gross lower than maf, floats, null detail.
