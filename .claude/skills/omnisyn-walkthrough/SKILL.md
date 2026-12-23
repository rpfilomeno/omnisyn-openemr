---
name: omnisyn-walkthrough
description: Refresh the OmniSyn fee sheet walkthrough in docs/omnisyn/walkthrough (screenshots, printouts, README, PDF) after a change to the OmniSyn module or its UI. Use when the user asks to redo, recapture, refresh or update the walkthrough or its screenshots.
---

# OmniSyn walkthrough refresh

The walkthrough in `docs/omnisyn/walkthrough/` is generated. Pictures, `observed.json`, the README and the PDF come from live stacks, never from hand edits. Read `docs/omnisyn/walkthrough/README.md` sections "Fresh start with a local OmniSyn stack", "Prerequisites and stack bring-up", "Why a fresh volume for every full run" and "Regenerate the screenshots" first: they are the source of truth for commands and variables. This skill is the order of work and the traps.

## Decide the scope first

| Change | What to run |
|---|---|
| Only text in the README | edit `capture/readme-text.json` or `capture/render-readme.mjs`, run `node render-readme.mjs`, then `node make-pdf.mjs`. No stack |
| The module's panel, toolbar, print page or dropdown changed | a full recapture of groups `H J A B I C D E G F` on one fresh pair, then group `K` on its own fresh pair |
| One scenario's data changed | that group alone on a fresh pair. G needs H first on the same pair (H creates `WICA-P06-CAP`). B and D can run after H |
| The capture script itself must change | the multi-agent workflow of AGENTS.md (engineer edits `capture/*.mjs`, tester owns `tests/Tests/Isolated/Modules/OmniSyn/acceptance/walkthrough/`, critic reviews). Plain recapture with no code change does not need it |

Step numbers are positions in `capture/scenarios.json`. Group K (steps 68 to 78) is opt-in and not in the default run, because it uses `SYN-P01` and `SYN-P06`, which other groups also use (one visit per patient per day, OmniSyn keeps usage).

## Rules that always apply

- Throwaway Docker only (`sudo -n docker`, no host PHP, no `openemr-cmd`). Every attempt gets a NEW pair of stacks with new project names, new volumes and its own ports. Run `docker ps -a` first and never reuse, restart or connect to a stack you did not start. Never use Dokploy `omnisyn-openemr-*` or `omnisyn-demo-*`.
- The OmniSyn API comes from `https://github.com/OmnisynSG/omnisyn-poc` (the clone is kept outside the repo; it is pinned to the commit the images were built from, so the existing `*:walkthrough` images are started with `--no-build`). Do not pull newer commits unless asked: the captured screens would change.
- The integration key is shown once by `integration:create <id> "SYN-<name>"`. Keep id and key in a mode-600 env file outside the repository, pass them by name (`set -a; . file; set +a`, `sudo -n --preserve-env`), never print them. `unset OMNISYN_INTEGRATION_*` before starting the OmniSyn stack. Delete the env file at the end.
- The module accepts plain http only for `localhost`: join the OpenEMR container to the OmniSyn network and run an `alpine/socat` sidecar in its network namespace (`TCP-LISTEN:8090,bind=127.0.0.1,fork` to `<omnisyn api container>:8090`). Test with `curl http://localhost:8090/health` inside the container (busybox `wget` resolves IPv6 and reports a false failure).
- Back up first: `tar czf tmp/<name>.tgz docs/omnisyn/walkthrough`. A failed run leaves a mix of old and new pictures. Revert only after a failed single attempt that started from a committed tree (`git checkout -- docs/omnisyn/walkthrough/capture/observed.json docs/omnisyn/walkthrough/screenshots docs/omnisyn/walkthrough/screenshots-dropdown`, `git clean -fd` on the two folders). If the tree holds an uncommitted recapture, do not revert: rerun the failed group on a fresh pair instead.
- Work on a branch and open a PR (`docs/omnisyn-walkthrough-...`); never commit to `master`. Commit trailers: `Generated-By: Claude Code`.

## Recipe

1. **Branch and baseline.** Start from `origin/master`. Run `node docs/omnisyn/walkthrough/capture/capture.mjs --check` and the acceptance checks (below) to see what is green before you start. `npm ci` in `capture/` if `node_modules` is missing.
2. **Fresh OmniSyn stack.** From the OmniSyn clone: `API_PORT=<p> WEB_PORT=<p+1> sudo -n -E docker compose -p omnisyn-local-<slug> -f docker-compose.yml -f <override.yml> up --no-build --detach`. Create the integration with `... run --rm -T migrate node node_modules/@omnisyn/db/bin/omnisyn-db.js integration:create openemr-<slug> "SYN-OpenEMR <slug>"` and write `OMNISYN_BASE_URL=http://localhost:8090`, the id and the key to the env file.
3. **Fresh OpenEMR stack.** From `interface/modules/custom_modules/oe-module-omnisyn/docker/`: `sudo -n --preserve-env env HTTP_PORT=<p+2> HTTPS_PORT=<p+3> OMNISYN_SEED_DEMO=1 OMNISYN_DEMO_LOGIN_PICKER=1 docker compose -p omnisyn-<slug> up --detach`, then `docker compose -p omnisyn-<slug> wait omnisyn-provision`. The module directory is bind-mounted: confirm the mount shows this worktree.
4. **Bridge** (see rules), then check the health call.
5. **Capture.** From `docs/omnisyn/walkthrough/capture/`, with these variables (the `OMNISYN_*` ones sourced from the env file): `OPENEMR_BASE_URL=http://localhost:<p+2>`, `OPENEMR_ADMIN_USER=admin`, `OPENEMR_ADMIN_PASSWORD=pass`, `OMNISYN_WEB_URL=http://localhost:<p+1>`, `OMNISYN_WEB_USER=superuser.sg` (only SUPER_USER holds every capability the back-office steps need), `PLAYWRIGHT_CHROMIUM_PATH=$HOME/.cache/ms-playwright/chromium-1255/chrome-linux64/chrome`.
   - Full run: `for g in H J A B I C D E G F; do node capture.mjs --group "$g" || break; done`. Takes about 70 minutes; run it in the background with a long timeout and write each group's output to a log in `tmp/`.
   - Group K: `node capture.mjs --group K` on its own fresh pair, about 5 minutes.
   - The capture stops at the first failed assertion ("PROBLEM ..."). Never weaken an assertion to get green: fix the capture to match the real UI, or report the finding.
6. **Group F needs the outbox counts.** Steps 37 to 39 replay a queued check. The capture waits 420 s for the retry service. While it runs, poll the OpenEMR database (`docker exec <mysql container> mariadb -uroot -proot openemr -N -e "SELECT SUM(recorded_at IS NULL), SUM(recorded_at IS NOT NULL) FROM omnisyn_outbox"`, counts only) and, when the group is done, record them: `node record-outbox.mjs --step replay-late-1 --waiting 1 --delivered 0 --failed 0` and `--step replay-late-2 --waiting 0 --delivered 1 --failed 0` (use the numbers you read). Without this the README says the counts were not recorded.
7. **Secrets scan, then tear down.** Grep the key value in `docs`, `tests` and `tmp` and in the PNGs (`grep -rl`), then in this order: remove the bridge sidecar, `docker compose -p <openemr project> down --volumes`, `docker compose -p <omnisyn project> down --volumes`, delete the env file. Check `docker ps -a`, `docker volume ls` and `docker network ls` for leftovers of your projects.
8. **Regenerate the README and the PDF.** `node render-readme.mjs` (the README text between the `BEGIN/END` markers is generated from `scenarios.json`, `readme-text.json`, `coverage.json`, `observed.json` and the PNG folders; text outside the markers is hand-written). Then `node make-pdf.mjs` (prints with headless Chromium, reads page and screenshot counts from `pdfinfo` and the folders, and reprints until they are stable). The PDF is not byte-reproducible (creation date) and is tens of MB: mention the size in the PR.
9. **Gates.** `node capture.mjs --check`, `node render-readme.mjs --check`, `node make-pdf.mjs --verify`, `node make-pdf.mjs --check`, `npx eslint capture/*.mjs` (0 errors; the `process` no-undef warnings are old), and the acceptance checks: `cd tests/Tests/Isolated/Modules/OmniSyn/acceptance/walkthrough && node run-all.mjs`. Isolated PHP tests (`vendor/bin/phpunit -c phpunit-isolated.xml --filter OmniSyn` in a throwaway container) only when PHP changed. With the multi-agent workflow also run `npm run check:lane -- --role <role> --base <sha>`.
10. **Look at the pictures.** Open a sample of PNGs from every group, the printouts and a few PDF pages (`pdftoppm -r 60 -f N -l N ...` into `tmp/`). Check they show the current panel (navy header, status pill, payer table, Print button on panels that offer it, Demo scenario dropdown, locked toolbar on a saved sheet) and no key, base URL or integration id (the settings page screenshots hide them on purpose).
11. **PR.** Body: what changed, scores and gate results, what was not verified, and a Time spent note (start and end from `date -u +%FT%TZ`). Do not merge; after the user says it is merged, sync and delete the branch locally and remotely.

## What the output looks like (so you can spot regressions)

- 78 steps, two PNGs each in `screenshots/`, plus one `<NN>-<slug>-printout.png` for every fee scenario whose panel offers the Print button, plus 5 dropdown pictures in `screenshots-dropdown/`.
- A printout after Save lists the saved items only when they add up to the OmniSyn Total. Otherwise the module asks for a confirm and prints the total only (the README flags a zero-total printout as a weak illustration). BLOCKED and UNPRICED answers have no Print button. Steps with a dated visit (S44, S36, S29, S46) have no printout and say why.
- OmniSyn has no "Settlement Desk" screen and the module sends no e-LOG request for new checks; the README states both.
- Re-checking identical content returns the same claim reference and one audit row (OmniSyn is idempotent).
- Checks live in the acceptance folder. They pin counts, file names, field names in `observed.json` and README wording. A real UI change may need the checks updated by the tester role, not loosened by the engineer.

## Traps seen before

- A recapture on a stack that is not fresh fails or duplicates rows: one visit per patient per day, accident references and Screen 6 tasks are used up.
- `render-readme.mjs --check` reporting "not up to date" after a capture just means run `render-readme.mjs`; one reporting a missing field means the capture did not record it: fix the capture, do not hand-edit `observed.json`.
- The pdf-note figures, PNG counts and sizes are derived from the folders; do not type them.
- Chromium not found: set `PLAYWRIGHT_CHROMIUM_PATH`.
- Group K and group H/G draw on the same patients: never run them on the same pair.
