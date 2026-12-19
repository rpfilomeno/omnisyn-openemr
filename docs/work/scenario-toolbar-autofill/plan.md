# Plan: scenario-toolbar-autofill (outcome recorded)

Branch: `fix/scenario-toolbar-autofill`. Module root (M): `interface/modules/custom_modules/oe-module-omnisyn/`.

## 1. Goal and non-goals

**Goal.** Choosing a demo scenario on the OmniSyn fee-sheet toolbar fills claim type, care setting and Gross SGD, plus the scenario's other fields. Cause (live reproduction, raw output `tmp/orch/runlive8-before.txt`): the fill code works; the blanks are exactly the fields `panel` omits in `data/demo_scenarios.json`. Fix: complete the data. One exception, S18 (see below).

**Non-goals.** No change to the fill/lock/flag JS, the server, the check request, codes, extra fields, oncology lines or encounter dates. No status line, typed-value protection or bfcache messaging (H2 to H4 were not reproduced). Existing gross values are unchanged.

## 2. Design

Data only, in lock-step files:
- `M/data/demo_scenarios.json` (`panel` of each of the 24 scenarios).
- `docs/omnisyn/walkthrough/capture/scenarios.json` (same `panel` blocks; its `expected` blocks are NOT edited).
- `docs/omnisyn/walkthrough/README.md`: each "Panel:" sentence names the values; the "Fill a scenario from the fee sheet" section says claim type, care setting and gross are filled (S18 excepted).

Values: claim type from `ResultPresenter::CLAIM_TYPES`, care setting from `CARE_SETTINGS` (`M/src/Web/ResultPresenter.php:32-33`). Claim type follows the scenario meaning (`claim_type=` hints in `M/data/catalogue/services.json`, walkthrough step text); surgical TOSP bands use `DAY_SURGERY`; consultation and service scenarios use `OUTPATIENT`. Gross is unchanged except S31: the sum of its three line fees in `services.json`, equal to the sum of its oncology line amounts.

**S18 outcome.** With claim type `DAY_SURGERY`, the live capture returned ADVISORY instead of the expected STATUTORY_OVERRIDE (raw evidence is in the PR description, not committed). S18 therefore keeps claim type blank on purpose, and its dropdown title carries "claim type stays empty on purpose".

| Scenario | Claim type | Care setting | Gross SGD |
|---|---|---|---|
| S01 | DAY_SURGERY | DAY_SURGERY | 2200 |
| S02 | DAY_SURGERY | DAY_SURGERY | 1600 |
| S03 | DAY_SURGERY | DAY_SURGERY | 4800 |
| S18 | none (on purpose) | DAY_SURGERY | 3800 |
| S08 | DAY_SURGERY | DAY_SURGERY | 6200 |
| ERR-15 | DAY_SURGERY | DAY_SURGERY | 210 |
| ERR-18 | DAY_SURGERY | DAY_SURGERY | 6200 |
| S10 | CDMP | OUTPATIENT | 110 |
| S12 | SOC_OUTPATIENT | OUTPATIENT | 580 |
| S25 | DAY_SURGERY | DAY_SURGERY | 5200 |
| S31 | ONCOLOGY | OUTPATIENT | 3500 (sum of the three line fees) |
| S44 | PERSONAL_ACCIDENT | OUTPATIENT | 1350 |
| S33 | PRE_POST | OUTPATIENT | 640 |
| ERR-25 | COB | OUTPATIENT | 5200 |
| UNPRICED | DAY_SURGERY | DAY_SURGERY | 4800 |
| S34 | WORK_INJURY | OUTPATIENT | 450 |
| S35 | WORK_INJURY | OUTPATIENT | 450 |
| S36 | WORK_INJURY | OUTPATIENT | 5000 |
| S37 | WORK_INJURY | OUTPATIENT | 3200 |
| S38 | WORK_INJURY | OUTPATIENT | 800 |
| S39 | WORK_INJURY | OUTPATIENT | 250 |
| S40 | WORK_INJURY | OUTPATIENT | 180 |
| S22 | DAY_SURGERY | DAY_SURGERY | 6200 |
| S26 | DAY_SURGERY | DAY_SURGERY | 8750 |

Rejected alternatives: JS defaults (hide data); server-side derivation at check time (changes requests); documenting the blanks only (the user asked for all three).

## 3. Acceptance criteria

1. PHPUnit isolated (`vendor/bin/phpunit -c phpunit-isolated.xml --filter DemoScenario` exits 0): all scenarios except S18 fill a claim type that is a value of `ResultPresenter::CLAIM_TYPES`; S18 has none. Every scenario has a care setting from `CARE_SETTINGS` and a numeric `gross` greater than zero with at most two decimals. The count is read from the file.
2. `DemoScenarios::fromFile` drops no scenario; `fillData()` is non-empty for care setting and gross everywhere and for claim type everywhere except S18.
3. Parity: each `panel` in `demo_scenarios.json` equals the same id's `panel` in `capture/scenarios.json`; no `expected` block there differs from master.
4. S31 gross equals the sum of its three codes' fees in `services.json` and the sum of its `oncologyLines` amounts (computed in the test).
5. Jest (`npx jest tests/js`): for a scenario with all three (S01 from the data file), the in-place path and the reload path (`applyPendingDemo`) set the three fields to the data values; S31 also builds three oncology rows with gross filled; S18 leaves claim type empty. Existing tests pass; those asserting "S01 claim type empty" or "S31 gross empty" are rewritten by the tester.
6. README "Panel:" sentences match the data file per scenario; the "Fill a scenario" section no longer says fields stay empty (S18 noted).
7. Live (fresh throwaway stacks): choosing each scenario fills the three fields equal to the data; Check/Save returns the scenario's `expected`.
8. Gates: phpcs, PHPStan, rector, codespell on changed files; `npm run check:lane -- --role engineer` passes.

## 4. File ownership

Engineer: `M/data/demo_scenarios.json`, `docs/omnisyn/walkthrough/capture/scenarios.json` (`panel` blocks only), `docs/omnisyn/walkthrough/README.md`, `M/docs/` where it describes blanks. No product PHP or JS.

Tester: `tests/**` only (parity test near lines 196-240, `DemoScenariosTest.php`, `tests/js/omnisyn-fee-sheet-demo.test.js`, new data test and Jest checks). The engineer must not read `tests/**/acceptance/`.

Off limits: `expected` blocks, `src/**`, `public/**`, `templates/**`, `AGENTS.md`, `CLAUDE.md`, `.claude/**`, `.github/**`, `phpunit*.xml`, `jest.config.js`.

## 5. Invariants at risk

Compliance-governed output untouched; values pass the existing `FeeSheetMapper` allow-list. The engineer edits no test. Demo data is synthetic; no secrets in the repo. No schema, ACL or PHP code change.

## 6. Verification actually done, and not done

Done: real capture groups H, A, B, C, D, E, all expected statuses held (with S18 claim type blank); 21 scenarios through the dropdown with strict panel equality.

NOT run: capture groups G and F; S44, S36 and UNPRICED through the dropdown (verified by the capture only).

## 7. Open points

1. Existing grosses far from line fees (S44 1350 vs fee 480) are kept because their expected results depend on them.
2. `SOC` stays in `CLAIM_TYPES` against the contract enum (`M/docs/CLERK_PARITY.md`); no scenario uses it.
3. S41 has no dropdown entry; unchanged.
