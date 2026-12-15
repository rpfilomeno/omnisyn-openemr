# Plan: OmniSyn module step-by-step test walkthrough with screenshots

Branch: `rpfilomeno/docs-omnisyn-test-walkthrough`. Docs plus a capture script only. No PHP, SQL or module behaviour changes.

## 1. Goal and non-goals

**Goal.** A reader with a browser and the demo accounts can reproduce every clerk scenario the OmniSyn module supports from the OpenEMR fee sheet. For each scenario the walkthrough shows what to type (input screenshot) and what the OmniSyn badge/banner/dialog answers (output screenshot), with the expected status and a note where live behaviour is known to diverge. The credentials review is part of it: which variables hold OmniSyn credentials, which logins exist, which are missing. The result is committed under `docs/omnisyn/` with a re-runnable capture script, so the screenshots can be regenerated.

**Non-goals.** No change to module code, mapping, settings, tests or fixtures. No new test coverage of the module. No fix for the recorded divergences (S33, ERR-25, UNPRICED). No Dokploy use and no touching of the deployed demo containers. No identity/PHI probes against the API. No copy of any secret value into docs, script defaults, logs or images.

## 2. Design

### 2.1 Target stack (decision)

**Use an isolated second compose project**, not the deployed demo. Start it from the module's own file `interface/modules/custom_modules/oe-module-omnisyn/docker/docker-compose.yml` with `sudo -n docker compose -p omnisyn-walkthrough up --detach` and its own ports (`HTTP_PORT`, `HTTPS_PORT` set to values that are free on the host; the engineer picks them by checking `ss -ltn`, not by assumption). Required env in the orchestrator's shell: `OMNISYN_BASE_URL`, `OMNISYN_INTEGRATION_ID`, `OMNISYN_INTEGRATION_KEY` (already present), plus `OMNISYN_SEED_DEMO=1`, `OMNISYN_DEMO_LOGIN_PICKER=1`, `OMNISYN_ROLE_MAP` is not needed (the seed adds the demo role map).

Why: (a) the deployed demo (`omnisyn-openemr-zmoegx-*`, the stack behind https://openemr.omnisynpoc.site) is shared; every scenario writes encounters and billing rows and Reset demo deletes and re-creates the demo patients with possibly new pids, which would disturb whoever uses it. (b) The isolated stack has a known admin login (`admin` with `OE_PASS`, default per the compose file header) so the settings page, Test connection and Reset demo can be captured, which the deployed demo does not allow because no admin credential is in the environment. (c) It is torn down afterwards with `sudo -n docker compose -p omnisyn-walkthrough down --volumes`, so the walkthrough leaves nothing behind. (d) It exercises the exact module files in this branch, not whatever is mounted in the deployed stack. Cost: first boot of OpenEMR takes minutes and pulls images; it still calls the live OmniSyn demo API, so API-side usage rows (accident refs) are shared and persist (risk 3).

Rejected: running against the deployed demo (shared data, no admin login, Reset demo disrupts others); the local OmniSyn demo at `:8090` (a different deployment than the live API the evidence was recorded against, and its credentials are unknown); the `development-easy` stack (does not carry the module provisioning/seed flow).

Docker needs `sudo -n` on every call, and the sub-agents may not have sudo. **Only the orchestrator runs docker.** The orchestrator brings the stack up, passes the engineer and tester the base URL and the env variable names (never values) and tears it down at the end. The engineer and tester use only a browser/HTTP against `OPENEMR_BASE_URL`; neither needs docker. Capture and replay runs happen on the host with headless Chromium (`~/.cache/ms-playwright/chromium-1255/chrome-linux64/chrome`) and `playwright-core`.

### 2.2 Scenarios covered

Scenario facts (codes, gross, claim type, optional fields, expected status) are NOT retyped by the planner. The engineer reads them at authoring time from one source: the OmniSyn fixture file `scenarios_43.json` (`/home/ubuntu/workspace/omnisyn-poc/packages/contracts/test/fixtures/scenarios_43.json`, read-only), and checks the observed status against `docs/evidence/clerk-parity-live-2026-12-14.json` and `docs/CLERK_PARITY.md` (both in the module). The expected-status table is derived from them and states the class (R/P/G) from `CLERK_PARITY.md`.

Concrete list (one capture pair each), patient = `SYN-Pxx`, pid = `xx` (confirm pids in the isolated stack; ids are not stable across resets):

| Step group | Scenario | Patient | Expected (from the sources above) |
|---|---|---|---|
| A. Setup | login as `demo_clerk` through the demo-account picker; patient search; New Encounter; Fee Sheet with the OmniSyn toolbar | P01 | toolbar visible |
| B. Core statuses | S01 | P01 | CLEARED |
| | S02 (screening, ERR-03) | P01 | BLOCKED, Save kept on page |
| | S03 (unbundling) | P01 | ADVISORY, 2 corrections |
| | S38 (disputed work injury) | P06 | REFERRED, Save NOT blocked |
| | S18 (statutory override) | P06 | STATUTORY_OVERRIDE (status text as shown) |
| C. Clerk fields | ERR-14/S08 minor no guardian | P09 | BLOCKED ERR-14 |
| | ERR-15 named doctor | P04 | BLOCKED ERR-15 |
| | ERR-18 approved e-LOG amount | P01 | per sources |
| | S10 CDMP (scheme, chronicity, enrolled clinic) | P03 | per sources |
| | S12 referral | P05 | per sources |
| | S25 exclusion | P03 | per sources |
| | S31 oncology line rows | P14 | per sources |
| | S44 accident reference | P01 | per sources, first run only (usage draw persists) |
| D. Recorded divergences | S33 | P15 | live ADVISORY ERR-21, fixture says CLEARED |
| | ERR-25 | P14 | live REFERRED, fixture says BLOCKED |
| | UNPRICED (code 7C) | P01 | live CLEARED, preset says UNPRICED |
| E. Gap by design | S41/ERR-28: screenshot of the "More OmniSyn fields" panel showing no name/NRIC input; cite the recorded HTTP 422 ERR-28 from CLERK_PARITY.md | P06 | no payload can be sent; not run live |
| F. Admin (isolated stack, `admin`) | settings page (key field empty, write-only); Test connection; fail-open (set a closed-port base URL, Save a fee sheet, "not checked" badge, restore URL); Reset demo with typed `RESET DEMO` (run last) | n/a | per module README |

The isolated stack makes fail-open capturable (group F) because breaking its base URL harms nobody. Role refusal needs a user with no mapped group; creating one is allowed only on the isolated stack and only if cheap, otherwise it is listed as not captured.

Grouping: the 57 rows of `CLERK_PARITY.md` (48 engine scenarios plus ERR/UNPRICED/REPLAY) are not all captured. One representative per mechanism is captured; the rest are listed in a coverage table mapping each id to its captured step, or "same mechanism as step N, not captured" (R rows with the same fields), "outside OpenEMR" (P rows S22, S26, S34-S37, S39, S40, ERR-27, REPLAY: the fee-sheet check equals a captured step, the extra step happens in OmniSyn Screen 6 or e-LOG) or "gap" (S41, ERR-28). The table is derived from the ids in `CLERK_PARITY.md`; every id there appears exactly once.

### 2.3 Layout (engineer-owned)

- `docs/omnisyn/walkthrough/README.md`: credentials section (variable names only), prerequisites and stack bring-up commands (with `sudo -n`, `-p omnisyn-walkthrough`), one section per step group, coverage table, divergence notes, cleanup and teardown, how to regenerate.
- `docs/omnisyn/walkthrough/screenshots/NN-<slug>-input.png` and `NN-<slug>-output.png`, NN two digits in README order.
- `docs/omnisyn/walkthrough/capture/`: `capture.mjs`, `scenarios.json` (picked scenario facts with source ids), `package.json` (dependency `playwright-core` only). Do not name any directory `test`, `tests`, `e2e`, `fixtures` or `acceptance` (the lane check would class it as test-side).

**Capture script rules.** Reads values only from `process.env`: `OPENEMR_BASE_URL` (no secret; unset means print usage and exit 2 before any network call), `OPENEMR_DEMO_PASSWORD` (falls back to the README's documented default `demo`), `OPENEMR_ADMIN_USER` and `OPENEMR_ADMIN_PASSWORD` (for group F; unset means those steps are skipped and listed as "not captured"), `PLAYWRIGHT_CHROMIUM_PATH` optional. Fixed viewport, PNG, no long full-page shots. Before each screenshot it masks the OmniSyn base URL and integration id fields and never types or reads the integration key. It never logs an env value. It exits non-zero if the observed status differs from the expected one on a non-divergent step, and records the observed status for divergent ones. The failure-injection step in group F restores the stored base URL in a finally block.

Rejected: hand-taken screenshots without a script (not repeatable); screenshots of the OmniSyn Screen 8 reference app (wrong product); capturing all 57 scenarios (many rows, flaky `+` encounter button, heavy writes to the shared live API); recommitting the evidence JSON (already in the module).

## 3. Acceptance criteria

1. `docs/omnisyn/walkthrough/README.md` exists, and every relative image or file link in it resolves to an existing file (a link checker over the file exits 0).
2. Each step group A-F has a heading. Every captured scenario has exactly one `NN-<slug>-input.png` and one `NN-<slug>-output.png`; both are valid PNGs (magic bytes, non-zero width and height) and are referenced from the README.
3. The input screenshot of each scenario shows the fee-sheet code line(s) and the filled OmniSyn panel; the output screenshot shows the OmniSyn status badge, banner or dialog.
4. The README's per-scenario expected status equals the status for the same id in `docs/CLERK_PARITY.md` and `docs/evidence/clerk-parity-live-2026-12-14.json` except the three divergences S33, ERR-25, UNPRICED, where the README states both the fixture expectation and the observed live status, and the output screenshot matches the observed one.
5. The coverage table lists every id of the 57 rows of `CLERK_PARITY.md` exactly once, and its R/P/G class equals that file's class.
6. Secrets: the values of `OMNISYN_INTEGRATION_KEY`, `OMNISYN_INTEGRATION_ID`, `DOKPLOY_API_KEY`, `DOKPLOY_URL` and `OPENEMR_ADMIN_PASSWORD` if set (read from the environment at check time, never printed) occur in no file under `docs/omnisyn/walkthrough/`, including the capture script. The folder contains no JWT-shaped string (`eyJ`), `Bearer ` token or `x-omnisyn` header value. The README names variables only.
7. The settings-page screenshot shows the integration key field empty or masked, and no screenshot shows the OmniSyn base URL or integration id (visual check; script masking is the mechanism).
8. The README has a cleanup section: Reset demo with the typed confirmation `RESET DEMO`, and the stack teardown command `sudo -n docker compose -p omnisyn-walkthrough down --volumes`. It states that scenarios write encounters and billing rows. If admin steps were not captured the README says so and why.
9. `node capture.mjs` exits 2 with a usage message and makes no network call when `OPENEMR_BASE_URL` is unset; with the isolated stack up it exits 0.
10. Every PNG is at most 400 KB (proposed limit, a policy choice); the README states the actual maximum and total.
11. `codespell` is clean on the new files; `npm run lint:js` is clean if the repo config lints the capture script; the license-header check passes on the new `.mjs` with a valid `@license` header (the engineer does not edit `.license-headers.yaml`).
12. `git diff --stat` against the base shows changes only under the paths in section 4, and `node scripts/check-lane.mjs --role engineer --base <sha>` exits 0.

How the tester checks without the engineer's report: criteria 1, 2, 4, 5, 6, 10 are file-parsing checks against the README, `CLERK_PARITY.md`, the evidence JSON and the process environment (compare in memory, never print). Criteria 3 and 7 are done by opening the PNGs. Criterion 9: run the script with and without `OPENEMR_BASE_URL`. Independent replay: the tester re-runs S01, S02 and S38 with its own script against the isolated stack the orchestrator provides and compares the observed statuses to criterion 4.

## 4. File ownership

Engineer may edit: `docs/omnisyn/walkthrough/**` and, for one pointer link only, the "Demo scenarios" section of `interface/modules/custom_modules/oe-module-omnisyn/README.md`. It must not read `tests/Tests/Isolated/Modules/OmniSyn/acceptance/walkthrough/` and must not edit anything else, including `docs/omnisyn/openapi.json`, the module's `docs/CLERK_PARITY.md` and evidence, `.license-headers.yaml`, `eslint.config.mjs`, `.github/**`, `AGENTS.md`, `CLAUDE.md`, `.claude/**`. It does not run docker.

Tester may edit: only `tests/Tests/Isolated/Modules/OmniSyn/acceptance/walkthrough/**` (a node or PHPUnit check for criteria 1, 2, 4-6, 10, and a replay for 9). Scratch output goes outside the repository (the scratchpad), because untracked files inside the repo count in the lane check. It must not edit `docs/**`, the capture script or the module. It does not run docker. Defects go to the orchestrator, who sends them to the engineer.

Orchestrator only: docker (`sudo -n` on every call), the stack bring-up and teardown, the gates, commits.

Forbidden for all: `sites/**`, `public/assets/**`, `swagger/**`, `/home/ubuntu/workspace/omnisyn-poc` (read-only reference), the deployed demo containers and `/etc/dokploy`.

Lane notes: `docs/omnisyn/walkthrough/**` is classified "product" (not test, evaluator or plan), so the engineer passes `check-lane --role engineer`; the tester cannot touch it (`--role tester` fails on any docs path), hence the `tests/**` path above. Use a `git stash create` snapshot per role as the base when both run in one round. The weakener scan skips binary files, so PNGs do not trip it. If a root workspace or lint config picks up the capture `package.json`, the engineer reports it and does not edit that config.

### Gates the orchestrator runs without `openemr-cmd`

`openemr-cmd` is not on PATH. Run each gate inside the isolated stack's openemr container with `sudo -n docker exec` (find its name with `sudo -n docker ps --filter name=omnisyn-walkthrough`), working directory `/var/www/localhost/htdocs/openemr`. For a pure docs/script change the relevant gates are: codespell (`codespell` on the new paths, or on the host if installed), `npm run lint:js` on the host (needs the repo `node_modules`), the license-header check (`php bin/console --skip-globals openemr:license-headers <files>` in the container), and `vendor/bin/phpunit --testsuite` or `--filter` for the tester's isolated test if it is PHPUnit (the repo's isolated config is the one `composer phpunit-isolated` uses). phpcs, phpstan, rector and `php -l` apply only if the tester adds PHP, and run as `sudo -n docker exec <container> composer phpcs`, `composer phpstan` (full codebase), `composer rector-check`. Note the module is bind-mounted read-only in the stack, so the container sees the module but the `docs/omnisyn` and `tests` paths of this worktree may not be present there; for those, copy the files in with `sudo -n docker cp` or run the gate on the host. `unit-test`, `services-test` and `api-test` are not needed (no PHP product change); the orchestrator states that they were not run.

## 5. Invariants at risk

- No secret in the repo: criterion 6 and the script reading env only.
- Synthetic data only: screenshots show only `SYN-Pxx` patients and demo accounts (criterion 3 and visual check); the isolated stack holds no real data and uses the documented default admin/demo passwords, which are public by the module's own README, so they may be named but must not be the `OPENEMR_ADMIN_PASSWORD` value actually used if the user overrode it.
- Core/module boundary, schema, ACL, clinical-write, audit invariants: untouched (no product code). Scenario writes go through the UI on the throwaway stack.
- Conventional Commits: `docs(omnisyn): ...` with the `Generated-By` trailer, by the orchestrator.

## 6. Risks and open questions

1. **Isolated stack boot (decide if it fails).** It needs image pulls and free ports; if it cannot start, fall back to the deployed demo for groups A-E only (login `demo_clerk`/`demo`, no admin steps, cleanup by whoever holds admin). Recommendation: do not fall back without the user's say, because it writes to shared data.
2. **Shared live OmniSyn API.** Even on the isolated stack the OmniSyn API is the live demo. Accident-reference usage draws persist across runs, so S44 diverges on a re-run unless the API owner clears them; mark S44 "first run only". The three recorded divergences may change; the README records the observed value with the capture date. Rate limits are unknown; keep the run to roughly one check per scenario listed and pause between them.
3. **Flaky UI.** "+ New Encounter" is flaky when a patient already has a same-day encounter, and encounters save only in the tabbed UI. The script retries once and fails loudly rather than capturing a wrong page.
4. **Time and ages.** `service_date` is today; ages are set at seed time and drift after a birthday (Reset demo repairs).
5. **Image text cannot be scanned automatically.** Masking plus visual review is the only guard against the OmniSyn base URL or id showing; the tester must open the settings screenshot.
6. **Process cost.** The multi-agent pipeline is built for code; here the gates are mostly not applicable and the tester's contribution is the checker plus an independent replay. The orchestrator states which gates were not applicable.
