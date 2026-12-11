# Multi-agent workflow playbook (OpenEMR)

The rules live in `CLAUDE.md` ("Multi-agent workflow"). This file is the orchestrator's working kit: the round loop, one brief template per role, and the critic rubric. Fill every `<...>` before sending a brief. Never paste one role's narrative into another role's brief.

## Round loop

```
step 0   git switch master && git pull --ff-only && git switch -c <type>/<task-slug>
plan     planner   -> docs/work/<task>/plan.md
         orchestrator: read the plan; ask the user any open question it lists; npm run check:lane -- --role planner --base <step-0 sha>
         commit "plan"
round N  BASE_E=$(git stash create); BASE_E=${BASE_E:-$(git rev-parse HEAD)}
         engineer  (brief E)        } in parallel, blind to each other
         tester    (brief T)        }   (snapshot BASE_T the same way before the tester starts if they overlap in time;
                                    }    otherwise run them one after the other and use the round's start sha)
         orchestrator: every gate (`openemr-cmd psr12-report`, `openemr-cmd phpstan`, `openemr-cmd rector-dry-run`, `openemr-cmd php-parserror`, `openemr-cmd codespell`, `npm run lint:js`, `openemr-cmd phpunit-isolated`, then `openemr-cmd unit-test`, `openemr-cmd services-test`, `openemr-cmd api-test` (stack must be up))
                       npm run check:lane -- --role engineer --base <BASE_E>
                       npm run check:lane -- --role tester   --base <BASE_T>
         red gate or lane breach -> send the raw failure back to the role that owns it; do not commit
         critic    (brief C) -> score + blockers; npm run check:lane -- --role critic --base HEAD (must be clean)
         all green -> commit "round N"
         score > 9.0 and all gates green -> finish; else next round with the blockers (max 3)
finish   git push -u origin HEAD && gh pr create --base master [--draft if not passed]
```

Every round gets a fresh base: the commit (or `git stash create` snapshot) taken when that round starts, so earlier rounds' approved edits are never charged to the current one.

## Brief E: engineer

```
Objective: implement the plan at docs/work/<task>/plan.md (round <N>).
Branch: <branch>. Do not switch it, commit or push.
Inputs: CLAUDE.md, the plan. [Round 2+: the critic's blockers below, issue + required fix only.]
Allowed to edit: <engineer-owned paths from the plan>. You may add new test files for your new code.
Forbidden: existing tests and fixtures, acceptance/ (do not read it), evaluator configs, `sites/**`, `public/assets/**`, `swagger/**`.
Isolated resources: <your own scratch dir values>. Scratch dir: <path>.
Run before finishing: `openemr-cmd psr12-report`, `openemr-cmd phpstan`, `openemr-cmd php-parserror`, `openemr-cmd phpunit-isolated`; format with openemr-cmd psr12-fix.
Output: files changed; each command run with its exit code; what you could not do; any test you believe is wrong (do not edit it).
Done when: the plan's design is implemented and your gates exit 0, or you report the blocker.
[Blockers to fix:
 1. <issue> - required fix: <fix>  (file:line)]
```

## Brief T: tester

```
Objective: write and run tests for the acceptance criteria in docs/work/<task>/plan.md (round <N>).
Branch: <branch>. Do not switch it, commit or push.
Inputs: CLAUDE.md, the plan's acceptance criteria, the repo. You get no engineer report.
Allowed to edit: test-side paths only (`tests/**`, `**/*Test.php`). Held-out tests go under acceptance/.
Forbidden: product source, evaluator configs, `sites/**`, `public/assets/**`, `swagger/**`.
Isolated resources: <your own scratch dir values>. Scratch dir: <path>.
Run: `openemr-cmd psr12-report`, `openemr-cmd phpstan`, `openemr-cmd rector-dry-run`, `openemr-cmd php-parserror`, `openemr-cmd codespell`, `npm run lint:js`, `openemr-cmd phpunit-isolated`, then `openemr-cmd unit-test`, `openemr-cmd services-test`, `openemr-cmd api-test` (stack must be up). For UI or endpoint changes, exercise the change in the running dev stack (Selenium via panther, or an API call) as described in AGENTS.md.
Output: a table criterion -> test file:name -> pass/fail; each command with exit code and the exact failure text; criteria not covered and why.
Done when: every criterion has a value-checking test or a stated reason why it cannot.
```

## Brief C: critic

```
Objective: score round <N> of <task> 0-10 and list blockers. You are read-only.
Inputs (artifacts only):
  - plan goal + acceptance criteria: docs/work/<task>/plan.md (ignore any rationale section)
  - diff: git diff <round base>..HEAD plus the working tree (run it yourself)
  - tester's raw output: <path to a file with the raw command output>
Isolated resources: <your own scratch dir values>.
Run yourself: `openemr-cmd psr12-report`, `openemr-cmd phpstan`, `openemr-cmd rector-dry-run`, `openemr-cmd php-parserror`, `openemr-cmd codespell`, `npm run lint:js`, `openemr-cmd phpunit-isolated`, then `openemr-cmd unit-test`, `openemr-cmd services-test`, `openemr-cmd api-test` (stack must be up).
Rubric: score each dimension 0-10 - correctness, type safety (PHPStan 10), architecture and module boundaries, API/FHIR contract fidelity, security and ACL, data integrity and audit, test depth, docs and upgrade readiness. Overall score is strict, not an average.
Caps: any gate failing -> 6; fabricated/hard-coded values -> 6; fake or empty tests -> 6; engineer touched tests or evaluator config -> 5; a clinical-data or ACL invariant violated -> 5.
Output: overall score; dimension scores; one-paragraph verdict; ordered blockers, each {severity, area, file:line, required fix}.
A high score you cannot justify with file:line evidence is a failure. No praise.
```

When using the Workflow tool, give the critic a schema: `{ overall: number, dimensions: {name: string, score: number}[], verdict: string, blockers: {severity: "blocker"|"major"|"minor", area: string, evidence: string, fix: string}[] }`.

## What the orchestrator hands over (and what it never does)

| To | Gets | Never gets |
|---|---|---|
| planner | the user's request, CLAUDE.md | any code or opinion from you |
| engineer | plan path, critic blockers (issue + fix) | critic score, rubric, caps, tester output, acceptance/ |
| tester | plan path | engineer report or claims |
| critic | plan, diff, tester's raw output | engineer self-assessment, planner rationale, your opinion |
