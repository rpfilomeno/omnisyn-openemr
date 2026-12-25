# OpenEMR Development Guide

## Project Structure

```
/src/              - Modern PSR-4 code (OpenEMR\ namespace)
/library/          - Legacy procedural PHP code
/interface/        - Web UI controllers and templates
/templates/        - Smarty/Twig templates
/tests/            - Test suite (unit, e2e, api, services)
/sql/              - Database schema and migrations
/public/           - Static assets
/docker/           - Docker configurations
/modules/          - Custom and third-party modules
```

## Architecture & target patterns

The target architecture — the layered design we are migrating toward, the strangler-fig
approach for legacy code, and the per-subsystem conventions — is documented in
[`docs/architecture/`](docs/architecture/README.md). **Consult it before making
architecture-affecting changes or opening a PR.** Start at the hub
([`docs/architecture/README.md`](docs/architecture/README.md)); it carries the decision
gate and a routing table to the detailed sub-documents — open only the one your change
touches.

Read the relevant `docs/architecture/` document first when your change touches any of:

- a **form** or encounter form, LBF/LBT, or the tabbed UI / menus / tabs
- the **database schema** (DDL), a migration, or `sql/database.sql`
- a **database query** or data access
- **file I/O**, document storage, or uploads
- a **permission / ACL** check, or authentication
- **encryption** or key management
- **internationalization** (user-facing strings)
- a **REST/FHIR endpoint** (building one, or reusing one instead of reimplementing)
- **deprecating** a function, or choosing/retiring a **library or runtime**
  (e.g. jQuery, Knockout, Angular, Node.js, Smarty)
- the **patient portal** (see [`docs/architecture/portal.md`](docs/architecture/portal.md))
- **compliance-governed output** — C-CDA, FHIR/US Core/SMART, QRDA/CQM, Direct secure
  messaging, standard code systems/OIDs, or API app registration/approval (see
  [`docs/architecture/compliance.md`](docs/architecture/compliance.md)); a change that passes
  CI can still break ONC certification

These documents own the structural "why"; this file owns the line-level mechanics below.

## Technology Stack

- **PHP:** 8.4+ required
- **Backend:** Laminas MVC, Symfony components
- **Templates:** Twig 3.x (modern), Smarty 4.5 (legacy)
- **Frontend:** Angular 1.8, jQuery 3.7, Bootstrap 4.6
- **Build:** Webpack 5, SASS
- **Database:** MySQL via Doctrine DBAL 4.x (ADODB surface API for legacy code)
- **Testing:** PHPUnit 11, Jest 29
- **Static Analysis:** PHPStan level 10, Rector, custom rules in `tests/PHPStan/Rules/`

## Local Development

See `CONTRIBUTING.md` for full setup instructions. Quick start:

```bash
cd docker/development-easy
docker compose up --detach --wait
```

- **App URL:** http://localhost:8300/ or https://localhost:9300/
- **Login:** `admin` / `pass`
- **phpMyAdmin:** http://localhost:8310/

## AI agent environments

If you use an AI coding agent (Claude Code, Codex, etc.) against this repo, sandbox configurations for running the agent without giving it your host filesystem or host Docker daemon are documented in [CONTRIBUTING.md's AI Agent Development Environment section](CONTRIBUTING.md#ai-agent-development-environment). Any environment that satisfies the rules below works; the list there is a starting point, not a requirement.

## Working in a git worktree

OpenEMR supports concurrent development across branches via git worktrees
managed by `openemr-cmd worktree` (see `CONTRIBUTING.md` for the full feature
set). Skip this section if the working directory does not match
`*/openemr-wt-<slug>/` — that path is the signal you are inside a managed
worktree, where `<slug>` is the branch label. `openemr-cmd worktree list`
confirms.

**Never use raw `git worktree add`, `git worktree remove`, or
`git worktree move` against this repo**, except to undo a raw `git worktree
add` as described below. The `openemr-cmd worktree` script
owns state that bare git does not: a JSON state file tracking each worktree,
a per-worktree compose override with its assigned port offset, and a
generated `.env`. Bypassing it leaves orphaned state files, port collisions
between worktrees, and broken compose stacks that the script can no longer
recover. Always use `openemr-cmd worktree` subcommands instead — `add`,
`remove`, `up`, `down`, `start`, `stop`, `exec`, `set-env`, `list`, `regen`,
`prune`.

Even for tasks where it feels like you don't need a docker stack (docs-only
PRs, branch checkouts for review), still use `openemr-cmd worktree add
<branch> --start` (`-b` if the branch is new). The `git commit` hook routes
via openemr-cmd into the worktree's container, so without a state entry
pointing the hook at a running stack, commits fail with `Could not
automatically determine target OpenEMR container`. Raw `git worktree add`
skips both the state registration and the stack. If you already made that
mistake, recovery is `git worktree remove <path>` then `openemr-cmd worktree
add <branch> --start` (omit `-b` since the branch persists).

When `-b` is supplied, the new branch is based on canonical
`openemr/openemr` master, fetched directly from GitHub at the time of the
command — *not* the primary repo's HEAD. Override with `--base <ref>`,
which accepts two forms: a URL (optionally `#<ref>`, e.g.
`https://github.com/openemr/openemr.git#rel-810`) for a freshly-fetched
base, or any git `<commit-ish>` (local branch, `origin/master`, tag, SHA,
`HEAD`) resolved locally with no fetch. Because the primary's HEAD is
never read or modified on the default path, concurrent worktree creation
by multiple agents is safe regardless of which branch happens to be
checked out in the primary.

**Never use `git fetch ... --update-head-ok` in the primary openemr repo,
regardless of remote or URL.** It overwrites the current branch's ref
without updating the working tree, leaving the index showing "staged
deletions of everything new on master" — a stray `git commit` after that
wipes recent work. Use `git pull` or plain `git fetch` (then read via
tracking ref) instead.

**Agents don't create or push new commits directly to `master`/`main`.**
Feature work lives on a feature branch created via `openemr-cmd worktree
add <branch> -b`. Syncing your fork's `master` to upstream (fetch upstream
→ fast-forward local master → push origin master) is fine — that's
mirroring an authoritative ref, not new work.

If `openemr-cmd worktree list` shows entries with status `missing` or
`invalid` (and a footer `(N stale state entries — run "openemr-cmd worktree
prune" to clean up; directories on disk are left intact)`), a worktree's
state has drifted from disk/git reality. Run `openemr-cmd worktree prune`
to remove those state entries — never hand-edit `.worktrees.json`. If
instead the footer reads `(N entries have missing compose files — run
"openemr-cmd worktree regen <branch>" to regenerate)`, the directory is
intact but its compose files are gone; use `regen`, not `prune`.
`openemr-cmd worktree remove <branch>` is also tolerant of an
already-missing directory: it cleans the state entry, skips the destructive
steps, and prints a manual hint for any leftover docker resources.

When running commands against a worktree's containers, use
`openemr-cmd worktree exec <branch> <cmd>` rather than
`cd docker/development-easy && docker compose exec openemr ...`. The `exec`
subcommand resolves the worktree's `openemr` container by compose project
labels; the bare `docker compose` form will hit the wrong stack (or none)
because each worktree has a distinct compose project name and port offset.
Any standard `openemr-cmd` command works through `exec` — `ut`, `at`, `et`,
`php-log`, `shell`, `drid`, etc.

For short pauses, prefer `worktree stop` / `worktree start` over
`worktree down` / `worktree up`. `stop`/`start` pause and resume existing
containers (data preserved, much faster); `down`/`up` recreates them.

`worktree add` accepts an `--env` flag selecting which docker environment
comes up: `easy` (default: full dev stack with Selenium, CouchDB, Mailpit),
`easy-light` (drops Selenium/CouchDB/Mailpit for faster boot; suits
lint/refactor passes with no DB needs), or `easy-redis` (adds
Redis/Sentinel for session or cache work). When in doubt, `easy`.

Each worktree gets an integer port offset assigned at `worktree add` time
(shown by `openemr-cmd worktree list`). Service ports derive from that
offset:

| Service    | Formula       | Offset 1 example |
|------------|---------------|------------------|
| HTTPS      | 9300 + offset | 9301             |
| HTTP       | 8300 + offset | 8301             |
| phpMyAdmin | 8310 + offset | 8311             |
| MySQL      | 8320 + offset | 8321             |
| Mailpit UI | 8025 + offset | 8026             |
| CouchDB    | 5984 + offset | 5985             |
| Selenium   | 4444 + offset | 4445             |
| Redis      | 6379 + offset | 6380             |

## Testing

Tests run inside the openemr container. Invoke via `openemr-cmd` (the
canonical CLI; see CONTRIBUTING.md for install). Works from any directory.

```bash
# Run all tests
openemr-cmd clean-sweep-tests            # alias: cst

# Individual test suites
openemr-cmd unit-test                    # alias: ut
openemr-cmd api-test                     # alias: at
openemr-cmd e2e-test                     # alias: et
openemr-cmd services-test                # alias: st

# View PHP error log
openemr-cmd php-log                      # alias: pl
```

To target a specific worktree's container from outside it, prefix with
`worktree exec`: `openemr-cmd worktree exec <branch> ut`.

Under the hood each of these is equivalent to running
`docker compose exec openemr /root/devtools <cmd>` from
`docker/development-easy/` — useful as a fallback on environments where
openemr-cmd isn't available (e.g. Windows cmd.exe without WSL2 / Git Bash).

### Isolated tests

Isolated tests run without a database — fast; pure-PHP logic, Twig template
compilation/render tests, etc. Available both in-container (via openemr-cmd,
no host PHP toolchain needed) and on the host directly:

```bash
openemr-cmd phpunit-isolated        # in container (alias: pit)
composer phpunit-isolated           # on host (requires PHP + Composer + vendor/)
```

### Running a single test

Both PHPUnit configs accept standard `--filter`. Arguments after the
`openemr-cmd` alias are not guaranteed to pass through, so use `worktree exec`
or `e` with a quoted command when in doubt:

```bash
composer phpunit-isolated -- --filter ValidationUtilsIsolatedTest   # host, isolated suite
openemr-cmd e 'cd /var/www/localhost/htdocs/openemr && vendor/bin/phpunit --filter FieldRenderingSnapshotTest'   # in container, default (DB-backed) suite
```

Coverage deliberately counts test code as well as application code: seeing
which test lines ran reveals tests that are skipped, never reach their
assertions, or don't run at all. Don't exclude `tests/` from PHPUnit
`<source>` or `codecov.yml` to improve coverage numbers.

### Running tests in throwaway Docker (no `openemr-cmd`), with local OpenEMR + OmniSyn stacks

When `openemr-cmd`, PHP and Composer are missing on the host (typical in agent
sandboxes), run everything in **throwaway Docker**: disposable containers and
stacks that you create for this run and destroy afterwards. Nothing you start
is reused later, and nothing that already exists is started again. On such
hosts the daemon socket needs root: prefix every call with `sudo -n docker`
(`-n` fails fast instead of prompting for a password).

**Static checks and isolated tests: throwaway `docker run --rm` containers.**
Mount the worktree into the stock image; the container is deleted when the
command ends. Install dev dependencies once (`vendor/` is git-ignored), then
run the tools from `vendor/bin`:

```bash
R="sudo -n docker run --rm -v $PWD:/w -w /w openemr/openemr:latest"
sudo -n docker run --rm -v $PWD:/w -w /w -e COMPOSER_ALLOW_SUPERUSER=1 openemr/openemr:latest \
    sh -c 'composer install --no-interaction --no-progress --ignore-platform-reqs; chown -R 1000:1000 vendor'
$R sh -c 'vendor/bin/phpunit -c phpunit-isolated.xml --filter OmniSyn'
$R sh -c 'vendor/bin/phpcs <files>; vendor/bin/rector process --dry-run <files>'
$R sh -c 'php -d memory_limit=8G vendor/bin/phpstan analyse --no-progress'   # always the full codebase
```

The container has no git checkout, so a few isolated tests that shell out to
`git` fail there for reasons unrelated to your change (`AssetCacheBusterTest`,
`HolidayServiceTest`, some `RestControllers` tests). Compare against a clean
`master` run before treating a failure as yours. Run PHPStan in the background
for long runs; a foreground call can hit the tool timeout.

**Live check against throwaway local OmniSyn API and OpenEMR stacks (OmniSyn
module work).** Build both stacks fresh for the run instead of using the shared
demo API, whose integration registration can be lost, and delete them (with
their volumes) when you are done. The OmniSyn API comes from
<https://github.com/OmnisynSG/omnisyn-poc>; the module's compose file
(`interface/modules/custom_modules/oe-module-omnisyn/docker/docker-compose.yml`)
bind-mounts the module directory of the checkout it is run from, so the stack
runs your branch's code. The step-by-step recipe, the capture script and its
variables are in `docs/omnisyn/walkthrough/README.md`. The rules that matter:

- **Every run gets new stacks: new project names, new volumes, own ports.** Name
  the projects after the task (for example `-p omnisyn-<slug>` for OpenEMR and
  `-p omnisyn-local-<slug>` for the OmniSyn API) and set your own
  `HTTP_PORT`/`HTTPS_PORT`/`API_PORT`/`WEB_PORT`. Fresh volumes also matter for
  the scenarios: some draw usage on the OmniSyn side and cannot be repeated.
- **Never reuse or restart an existing stack.** Run `docker ps -a` first. If a
  project name already exists (a stopped stack from another worktree counts),
  pick another name: `compose up` restarts that project's stopped containers,
  with the other worktree's bind mount, settings and data, so you end up testing
  the wrong code and changing someone else's stack. After `up`, confirm the mount
  (`docker inspect <openemr container>` shows the worktree path) and grep the
  container's copy of a file you changed.
- **Leave stacks you did not start alone**, including their networks and
  sidecars. Never connect your containers to a network that is not yours, and do
  not remove a network another container still uses.
- **Keep the integration key out of the repo.** Create it with the OmniSyn CLI
  (`integration:create <id> "SYN-<name>"`, shown once), keep
  `OMNISYN_BASE_URL`/`OMNISYN_INTEGRATION_ID`/`OMNISYN_INTEGRATION_KEY` in an env
  file outside the repository (mode 600), pass them to compose by bare name with
  `sudo -n --preserve-env`, and never print them. `unset` any exported
  `OMNISYN_INTEGRATION_*` before starting the OmniSyn stack (its migrate step
  exits 64 otherwise). Delete the env file when the stacks are gone: the key
  dies with the OmniSyn database.
- **Bridge `localhost`.** The module accepts plain http only for `localhost`, and
  inside the OpenEMR container that is the container itself. Join the OpenEMR
  container to the OmniSyn network and add a throwaway `socat` sidecar in its
  network namespace (`docker run -d --name <project>-bridge --network
  container:<openemr>`, `TCP-LISTEN:8090,bind=127.0.0.1` to the OmniSyn API
  container). Test it with `curl http://localhost:8090/health`; busybox `wget`
  resolves `localhost` to IPv6 and reports a false failure.
- **The capture script writes into `docs/omnisyn/walkthrough/`** (screenshots and
  `observed.json`). Copy what you want to keep to `tmp/` and revert the docs
  folder (`git checkout -- docs/omnisyn`) so a test run does not end up in a
  commit.
- **Destroy it all when finished**, in this order: the bridge sidecar
  (`docker rm -f`), then `docker compose -p <project> down --volumes` for the
  OpenEMR stack and for the OmniSyn stack, then the env file. Check that no
  container, volume or network of your projects is left (`docker ps -a`,
  `docker volume ls`, `docker network ls`), and say in the report what was not
  exercised.

### Data providers: mark as `@codeCoverageIgnore`

PHPUnit data provider methods execute *before* coverage instrumentation
starts, so their lines never register as "hit" even though they run on every
test. Without an explicit ignore they show up as uncovered in Codecov
patch-coverage reports and drag the number down for no real reason (a
10-case data provider = 10 spurious "missing" lines on every new test).

Annotate every data provider with the standard comment used elsewhere in
this repo (see `tests/Tests/Isolated/Common/Utils/ValidationUtilsIsolatedTest.php`):

```php
/**
 * @return array<string, array{string, int}>
 *
 * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
 */
public static function exampleProvider(): array
{
    return [
        'case one' => ['input-1', 1],
        'case two' => ['input-2', 2],
    ];
}
```

Use this exact wording so a repo-wide grep finds every provider in one pass.

### Twig template tests

Twig templates have two layers of testing (both isolated):

- **Compilation tests** verify every `.twig` file parses and references valid
  filters/functions/tests. These run automatically over all templates.
- **Render tests** render specific templates with known parameters and compare
  the full HTML output to expected fixture files in
  `tests/Tests/Isolated/Common/Twig/fixtures/render/`.

When modifying a Twig template that has render test coverage, regenerate the
fixture files. **Mutating maintenance command** — overwrites the recorded
expected-output files. Available in-container or on host:

```bash
openemr-cmd update-twig-fixtures    # in container (alias: utf)
composer update-twig-fixtures       # on host
```

Review the diff before committing. See the
[fixtures README](tests/Tests/Isolated/Common/Twig/fixtures/render/README.md)
for details on adding new test cases.

### Layout field rendering tests

`tests/Tests/Services/Common/Layouts/FieldRenderingSnapshotTest.php` is a
**DB-backed** snapshot test (default suite, not isolated) that exercises
each layout-field renderer branch (one per `data_type`/mode in
`library/options.inc.php`) and compares the HTML to recorded fixtures.
When intentionally changing the renderer, regenerate the fixtures:

```bash
openemr-cmd update-layout-field-fixtures    # in container (alias: ulff)
composer update-layout-field-fixtures       # on host
```

Review the diff before committing.

### Running tests with throwaway Docker (local OpenEMR and OmniSyn stacks)

Run every test in throwaway Docker: containers and stacks you create for the run, use
once and delete. Do not run tests on the host, on a shared dev stack, or against a
deployed demo. This is the default whenever `openemr-cmd`, host PHP or Composer are
missing (typical in agent sandboxes). Docker usually needs `sudo -n` (add `-E` or
`--preserve-env` to pass environment variables). Never touch containers you did not
start; a Dokploy deployment such as `omnisyn-openemr-*` or `omnisyn-demo-*` is not a
test stack.

**Throwaway containers for gates and isolated tests.** Use `docker run --rm` from the
image the walkthrough stack uses, with the worktree mounted. The container is deleted
when the command ends. Install the dev dependencies once (`vendor/` and `node_modules/`
are gitignored), then run any gate:

```bash
IMG=openemr/openemr:latest@sha256:fa1d6442fed487c39fcb381246c487df7a49f1a3153f9cb5b1de9db392315615
run() { sudo -n docker run --rm --user "$(id -u):$(id -g)" -e COMPOSER_HOME=/tmp/c -v "$PWD":/w -w /w --entrypoint sh "$IMG" -c "$1"; }
run 'composer install --no-interaction --no-progress --ignore-platform-req=ext-*'
run 'vendor/bin/phpcs <files>'
run 'vendor/bin/phpunit -c phpunit-isolated.xml <path or --filter X>'
run 'php -d memory_limit=-1 vendor/bin/phpstan analyse --no-progress --error-format=raw'   # full codebase, ~5 min
run 'php -d memory_limit=-1 vendor/bin/rector process --dry-run --no-progress-bar'
npm ci --ignore-scripts && npx eslint <js files> && npx jest <path>                         # host Node
```

The worktree's `.git` is a file that points outside the container, so tests that call
`git` (for example `AssetCacheBusterTest`, diff guards) fail or skip there; run them on
a host that has PHP and git, or say they were not run.

**Throwaway stacks for live tests.** Tests that need the fee sheet toolbar, the OmniSyn
module or the walkthrough run against a local OmniSyn API and an OpenEMR walkthrough
stack that you build fresh for the run and delete afterwards. Use your own compose
project names, never reuse a stack left by an earlier run (a patient has one visit a day
and OmniSyn keeps decisions and usage between runs), and start from empty volumes. The
full recipe is in `docs/omnisyn/walkthrough/README.md` ("Fresh start with a local
OmniSyn stack", "First start"); the short form:

1. Clone `https://github.com/OmnisynSG/omnisyn-poc.git`, then start it with its own
   compose project and ports, unsetting any `OMNISYN_INTEGRATION_*` variables first:
   `SEED_DEMO_HISTORY=off API_PORT=8190 WEB_PORT=3101 sudo -n -E docker compose -p omnisyn-local up --build --detach`.
   `SEED_DEMO_HISTORY=off` keeps the demo claims, tasks and audit rows out, so the walkthrough starts
   from empty transaction tables (see `docs/omnisyn/walkthrough/README.md`).
2. Create an integration with the repository's CLI (`integration:create <id> "SYN-<name>"`;
   the name must start with `SYN-`). The key is printed once: write it to an env file
   outside the repository with mode 600 and never print or commit it.
3. Start OpenEMR from `interface/modules/custom_modules/oe-module-omnisyn/docker/` with
   `OMNISYN_BASE_URL`, `OMNISYN_INTEGRATION_ID`, `OMNISYN_INTEGRATION_KEY`,
   `OMNISYN_SEED_DEMO=1` and `OMNISYN_DEMO_LOGIN_PICKER=1` exported:
   `sudo -n --preserve-env HTTP_PORT=3102 HTTPS_PORT=3103 docker compose -p omnisyn-walkthrough up --detach`,
   then `docker compose -p omnisyn-walkthrough wait omnisyn-provision` (exit 0). The module
   directory is bind-mounted read-only, so edits in the worktree show up live.
4. The module only accepts plain http for `localhost`: join the OpenEMR container to the
   `omnisyn-local_default` network and run a `socat` sidecar in its network namespace
   (`--network container:omnisyn-walkthrough-openemr-1`, `127.0.0.1:8090` to
   `omnisyn-local-api-1:8090`). Recreate the sidecar whenever the OpenEMR container is
   recreated.
5. Drive the UI with `playwright-core` and the Chromium in `~/.cache/ms-playwright`
   (see `docs/omnisyn/walkthrough/capture/`), logging in as `demo_clerk` on
   `http://localhost:3102/`. To repeat a run, delete and rebuild both stacks
   (`down --volumes`, or `OMNISYN_RESET_VOLUMES=<token>`) rather than reusing them.
6. Always tear down when the test is done, pass or fail:
   `docker compose -p omnisyn-walkthrough down --volumes`,
   `docker compose -p omnisyn-local down --volumes`, and `docker rm -f` the sidecar.
   Remove the env file holding the integration key too. Leave a stack running only when
   the user asks to keep it for a manual demo, and say so.

### Browser debugging via Selenium

The dev stack's Selenium container (what `tests/Tests/E2e/Base/BaseTrait.php`
connects to) is a real Chrome session against the running app — and Claude
Code can drive it directly. Anything a logged-in user can do in their
browser is in scope: reproducing user-reported flows, navigating to deep
server-rendered state, exercising JS-heavy interactions, inspecting DOM /
cookies / storage, running arbitrary JS in the page context, screenshotting
what a user actually sees. This lets Claude Code investigate live behaviour
by hand rather than inferring from static source.

Drive it via `symfony/panther` from inside the openemr container. Panther
is already a project dep — the same WebDriver client the E2E suite uses.
Inside the container, the grid is at `http://selenium:4444/wd/hub` and the
app is at `http://openemr` (docker-network aliases — no host ports, no
host packages, no path translation).

**Cross-branch comparison.** From the primary repo's master, run
`openemr-cmd worktree add <new-worktree> -b --start` to spin up a fresh
worktree branching off master, with its own stack on a different port
offset. Then drive Selenium against both stacks from the same
conversation, running the identical flow on each and diffing rendered
HTML, screenshots, or computed state directly. Answers "regression in
my branch or pre-existing in master?" much faster than guessing from
git blame.

Boilerplate — drop into the bind-mounted dir at `tmp/debug.php`, then run
via openemr-cmd, quoting the command as a single string so `sh -c` sees it
intact:

```bash
openemr-cmd worktree exec <worktree> e 'php /var/www/localhost/htdocs/openemr/tmp/debug.php'
# or, against the primary clone's stack (non-worktree mode):
openemr-cmd e 'php /var/www/localhost/htdocs/openemr/tmp/debug.php'
```

```php
<?php
use Symfony\Component\Panther\Client;
require '/var/www/localhost/htdocs/openemr/vendor/autoload.php';
$c = Client::createSeleniumClient('http://selenium:4444/wd/hub', null, 'http://openemr');
// ... drive the session — see Panther / WebDriver docs for the full API ...
$c->quit();
```

Files written under `/var/www/localhost/htdocs/openemr/tmp/` inside the
container appear on host at `<bind-mounted-dir>/tmp/` — handy for
`takeScreenshot()` output that Claude Code can `Read` directly to render
the PNG inline.

## Code Quality

The same composer scripts back every PHP code-quality check, whether
invoked in the openemr container via `openemr-cmd` (no host toolchain
needed) or directly on the host. Pick whichever fits your setup; the
container path is preferred when avoiding a host PHP/Node install.

In container (only requires Docker on host):

```bash
openemr-cmd code-quality                # alias: cq -- full code-quality suite
openemr-cmd phpstan                     # alias: pst
openemr-cmd phpstan-generate            # alias: psg -- regenerate baseline
openemr-cmd phpstan-generate-reset      # alias: pgr -- wipe + regenerate baseline from scratch
openemr-cmd psr12-report                # alias: pr  (composer phpcs)
openemr-cmd psr12-fix                   # alias: pf  (composer phpcbf)
openemr-cmd rector-dry-run              # alias: rd
openemr-cmd rector-process              # alias: rp  (apply changes)
openemr-cmd require-checker             # alias: crc
openemr-cmd composer-checks             # alias: cck (validate + normalize)
openemr-cmd codespell                   # alias: cps
openemr-cmd conventional-commits-check  # alias: ccc
openemr-cmd php-parserror               # alias: pp  (php -l)
openemr-cmd lint-javascript-report      # alias: ljr
openemr-cmd lint-themes-report          # alias: ltr
```

Target a specific worktree's container from outside it:
`openemr-cmd worktree exec <branch> <cmd>` works for any of the above.

On the host (requires local PHP / Composer with `vendor/` populated / Node):

```bash
composer code-quality                # Run all PHP quality checks
composer phpstan                     # Static analysis (level 10)
composer phpstan-baseline            # Regenerate PHPStan baseline
composer phpstan-baseline-reset      # Wipe + regenerate PHPStan baseline from scratch
composer phpcs                       # PHP code style check
composer phpcbf                      # PHP code style auto-fix
composer rector-check                # Code modernization (dry-run)
composer rector-fix                  # Code modernization (apply changes)
composer require-checker             # Detect undeclared dependencies
composer checks                      # Validate composer.json and normalize
composer codespell                   # Spell-check the codebase
composer conventional-commits:check  # Validate commit messages
composer php-syntax-check            # Run php -l on all PHP files

npm run lint:js           # ESLint check
npm run lint:js-fix       # ESLint auto-fix
npm run stylelint         # CSS/SCSS lint
```

## Build Commands

```bash
npm run build             # Production build (webpack + CSS sync)
npm run build:webpack     # Webpack theme compilation (caller provides --mode)
npm run build:webpack:prod  # Webpack production build
npm run build:webpack:dev   # Webpack development build
npm run build:sync        # Sync static CSS to public/themes/
npm run dev               # Dev theme build, static CSS sync, then webpack watch
```

## Coding Standards

### Legacy Code Is Not the Standard

OpenEMR's codebase predates modern PHP and contains many antipatterns: global
state, stringly-typed parameters, `$_SESSION` and `$GLOBALS` as a service
locator, untyped arrays passed through multiple layers, and pervasive use of
`empty()` and loose comparisons. These patterns exist for historical reasons,
not because they are correct. Never use existing legacy patterns as
justification for writing new code the same way — follow the standards
documented here instead.

### Formatting and Structure

- **Indentation:** 4 spaces
- **Line endings:** LF (Unix)
- **Namespaces:** PSR-4 with `OpenEMR\` prefix for `/src/`
- New code goes in `/src/`, legacy helpers in `/library/`
- **No direct output:** PHP files don't print. Render through a Twig template
  or return a Symfony `Response`. See
  [ForbiddenDirectOutputRule](.phpstan/README.md#forbiddendirectoutputrule).

### PSR Standards

| Standard | Purpose |
|----------|---------|
| [PSR-1](https://www.php-fig.org/psr/psr-1/) | Basic coding standard (class naming, file structure) |
| [PSR-4](https://www.php-fig.org/psr/psr-4/) | Autoloading |
| [PSR-3](https://www.php-fig.org/psr/psr-3/) | Logger interface (`Psr\Log\LoggerInterface`) |
| [PSR-11](https://www.php-fig.org/psr/psr-11/) | Container interface (`Psr\Container\ContainerInterface`) |
| [PER-CS 3.0](https://www.php-fig.org/per/coding-style/) | Coding style (supersedes PSR-12; adds enums, match, union types) |

Adopt where applicable: [PSR-7](https://www.php-fig.org/psr/psr-7/) (HTTP
messages), [PSR-15](https://www.php-fig.org/psr/psr-15/) (middleware),
[PSR-17](https://www.php-fig.org/psr/psr-17/) (HTTP factories),
[PSR-18](https://www.php-fig.org/psr/psr-18/) (HTTP client),
[PSR-20](https://www.php-fig.org/psr/psr-20/) (clock).

### Database and Global Settings

- **Database:** Use `QueryUtils` for queries.
- **SQL formatting:** Write multi-line SQL as a nowdoc labeled `SQL`
  (`<<<'SQL'`). The `SQL Lint` check and its pre-commit hook format those
  nowdocs with sqruff, configured in `.sqruff`; to run it by hand, use
  `php bin/console --skip-globals openemr:sql-lint --fix <files>`. Give text
  that sqruff cannot parse another label: `MYSQL` for valid MySQL that sqruff
  does not support, `SQLITE` for SQLite, `SQL_UPGRADE` for upgrade scripts with
  `#If` directives.
- **SQL files:** In `sql/*.sql`, write keywords, functions, and literals in
  uppercase, column types in lowercase (`int(11)`, `varchar(255)`), and commas
  at line ends. The `SQL Lint` check and the `sql-file-lint` hook check the
  lines a change touches against `sql/.sqruff`; to run it by hand, use
  `php bin/console --skip-globals openemr:sql-file-lint <files>`. Fix findings
  by hand: `sqruff fix` would rewrite every line of the file.
- **Schema changes:** Use the sql_upgrade.php system. DO NOT use Doctrine Migrations yet, it is experimental and not fully adopted.
  - Don't use `AFTER` in upgrade SQL. Column order is cosmetic, and the
    statement fails if the named column is ever missing.
  - Right before merge, rebase on master and check `v_database` in
    `version.php`: your number must be above master's. If master has reached
    or passed it, bump to the next number above master's. If another open PR
    also bumps it, agree with its author which one merges first. A site
    upgrades from the number it's on, so a schema change that merges with a
    number the site already has, the same or lower, never runs there.
- **Audit events for writes in a transaction:** `EventAuditLogger` writes on its
  own connection, so rolling back a transaction doesn't remove an audit row
  written inside it. An event that says a write happened ("turned off X") should
  be queued and written after the outermost commit, so a rollback logs nothing.
  Once the write is committed, a failed audit write must not report the save as
  failed, must not stop the events after it, and must be logged with the event
  in full so the record isn't lost. This is only for events that claim a
  committed write. Access and query events (`QueryAuditor`, patient-record reads)
  are written as they happen and never wait for a commit.
- **Global settings:** Use `OEGlobalsBag` (extends Symfony `ParameterBag`) instead
  of `$GLOBALS`. Prefer typed getters over `get()` + cast:
  - `getString($key)` instead of `(string) get($key)`
  - `getInt($key)` instead of `(int) get($key)`
  - `getBoolean($key)` instead of `(bool) get($key)`
  - `getKernel()` for the Kernel instance
  - Check the parent class for more: `getAlpha()`, `getAlnum()`, `getDigits()`, `getEnum()`

### Strict Typing

Every new PHP file starts with `declare(strict_types=1)`. When the calling
file does not declare it, PHP silently coerces scalar arguments to the
declared type: `true` becomes `1` for an `int` parameter and `"1e3"` becomes
`1000`, hiding bugs that surface later as data corruption.

Every property, parameter, and return type should have a native type
declaration. Reserve PHPDoc types for information native types cannot express
(generics, array shapes, type narrowing).

### Type System

- **Nullable types:** Use `?Type` for nullable. Use `Type|null` only in unions
  with three or more members.
- **Avoid `mixed`:** Enumerate types explicitly. Reserve `mixed` for genuinely
  polymorphic code and narrow it immediately via type checks.
- **Enums over constants:** Use enums for any value drawn from a closed set.
  Prefer unit enums (no backing type) for purely runtime state. Use backed enums
  only when the value is persisted to a database, serialized to JSON, or
  exchanged with an external system.
- **Return types:** Use `void` for side-effect-only methods, `never` for methods
  that always throw or exit, `self` for factories on `final` classes, `static`
  for factories on non-final classes.

### Immutability

- Use `readonly` classes or `readonly` properties for value objects, DTOs, and
  configuration. Mutable state should be the exception.
- `final` on value objects to prevent mutable subclasses.
- `DateTimeImmutable` over `DateTime` — always.
- Wither methods (return a new instance) over setters on value objects.

### Domain Primitives

Wrap primitive values in typed classes when the primitive could be confused with
another primitive of the same PHP type. This prevents argument transposition
bugs that are invisible to PHP's type system:

```php
final readonly class PatientId
{
    public function __construct(public int $value)
    {
        if ($value <= 0) {
            throw new \DomainException('Patient ID must be positive');
        }
    }
}
```

Use for: IDs that could be confused (`PatientId` vs `EncounterId`), strings with
semantic meaning (`Email`, `Npi`), numbers with constraints or units (`Money`).

### Parse, Don't Validate

At system boundaries (controllers, CLI handlers, message consumers), parse raw
input into typed objects immediately. After parsing, the rest of the code works
with types that guarantee their own validity — no re-validation downstream.

### Exhaustive Matching

Use `match` on enums without a `default` branch. PHPStan verifies that every
case is handled. Adding a `default` silently absorbs new cases and suppresses
the exhaustiveness check.

### Error Handling and Logging

**PSR-3 logging context:** Never concatenate or interpolate variables into log
messages. Use PSR-3 context arrays:

```php
// Bad
$this->logger->error("Failed for {$phone}: " . $e->getMessage());

// Good
$this->logger->error('Failed to send message', [
    'phone' => $phone,
    'exception' => $e,
]);
```

**A catch that could catch an `\Error` or `\ErrorException` must end with a
`throw`.** This covers `\Throwable`, `\Error` and its subclasses (`\TypeError`,
...), `\ErrorException`, and `\Exception` (a parent of `\ErrorException`). An
`\Error` is a defect, not a failure to recover from. Catch `\Throwable` to log or
wrap and then rethrow. To recover without rethrowing, name the exception types
you mean, such as `Doctrine\DBAL\Exception` or `\RuntimeException`. A
`\LogicException` is a coding error too, so don't swallow it either.
`ForbiddenCatchTypeRule` enforces the `throw`; the `\LogicException` part is
checked in review.

**Tell the user when clinical data is skipped.** If a write drops data it can't
store (a code system with no code type, an unmapped unit), log it and also say so
where the user who saved it will see it. A log line alone looks like a bug.

**Let exceptions propagate.** Only catch when the caller can meaningfully
recover. Do not catch-log-continue — it hides failures from callers.

**Never expose `$e->getMessage()` in user-facing output.** Exception messages
may contain internal details (SQL, file paths). Log the exception and return a
generic message to the user.

**Exception chaining:** When wrapping an exception, use a generic message
describing the failed operation. The original exception is accessible via
`->getPrevious()` — do not embed its message in the wrapper.

### Dependency Injection

Inject all dependencies through the constructor. Never use `new` for
service-layer objects inside business logic, never call static service locators,
and never reach into global state (`$GLOBALS`, `$_SESSION`, `$_GET`, etc.) for
dependencies.

- **Interface-based dependencies** for cross-boundary code. Use concrete types
  for internal collaborators where a single-implementation interface adds no
  value.
- **PSR-11 containers:** Wire in configuration, not in business logic. Business
  logic classes should never know the container exists.
- **Clock injection (PSR-20):** Inject `ClockInterface` instead of calling
  `new \DateTimeImmutable()` or `time()` directly. This makes time-dependent
  code deterministically testable.
- **No direct superglobal access** in application code. Use the Symfony
  `Request` object, framework session abstractions, and container-provided
  configuration. In legacy code where this is unavoidable, confine superglobal
  reads to the outermost entry point and parse into typed objects immediately.

### Request Input

Read request input through the Symfony `Request` object. Each superglobal maps
to its own bag, and the `InputBag` getters return honest scalar types.

| Superglobal | Request accessor |
|-------------|------------------|
| `$_GET` | `$request->query` |
| `$_POST` | `$request->request` |
| `$_COOKIE` | `$request->cookies` |
| `$_FILES` | `$request->files` |
| `$_SERVER` | `$request->server`, or a named accessor |
| `$_REQUEST` | **no equivalent — pick a source, see below** |

```php
$request->query->getString('name');
$request->request->getInt('id');
$request->query->getBoolean('flag');
$request->request->all('items');          // arrays
$request->files->get('upload');
$request->server->getString('SERVER_NAME');
$request->headers->get('Content-Type');   // headers, not the raw server bag
$request->getMethod();                    // prefer named accessors where they exist
```

Symfony deliberately keeps query and body data separate and has no merged
`$_REQUEST` bag. Converting a `$_REQUEST` read therefore requires deciding
which source the value actually comes from and reading that bag directly —
`$request->query` or `$request->request`. This is not mechanical: which
superglobals `$_REQUEST` contains, and in what precedence, depends on the
`request_order` ini setting, so the existing behavior has to be checked per
call site rather than assumed. (`Request::get()` does search attributes, then
query, then body — but it is **deprecated as of Symfony 7.4** precisely because
it hides that ambiguity. Do not reach for it to paper over the conversion.)

Classes take a `Request` through the constructor — see `src/Patient/Cards/`
for the shape. Procedural entry points that have nowhere to inject call
`OpenEMR\Common\Http\CurrentRequest::get()`, which returns the one request
object for the process. `CurrentRequest` is a transitional seam for legacy
scripts, not a target architecture; do not call it from a class that could
accept a constructor parameter instead.

**Do not use `filter_input()`.** It reaches only four of the six superglobals
(`INPUT_GET`, `INPUT_POST`, `INPUT_COOKIE`, `INPUT_SERVER` — there is no
`INPUT_REQUEST` and no `$_FILES` equivalent), it addresses only top-level keys,
and reading an array out of it requires an explicit `FILTER_REQUIRE_ARRAY` flag
that is easy to omit — without it, an array input silently returns `false`.

Its return type is the deeper problem. It is `mixed`, and what you actually get
back depends on the filter you passed: a `string` by default, an `int` or
`float` or `bool` from a validation filter, an array with `FILTER_REQUIRE_ARRAY`.
Failure is signalled in-band by sentinel values rather than by type — `false`
for "filter failed", `null` for "not set", and `FILTER_NULL_ON_FAILURE`
*reverses* those two. So the caller has to know which filter was used before it
can tell a rejected value from an absent one.

Neither shorthand is safe as a fallback: `??` catches only `null` and lets
`false` through as a value, while `?:` swallows legitimate falsy input such as
`'0'`, `0`, and `''`. Correct handling requires an explicit `=== false` /
`=== null` check, or a type check matching the chosen filter, at every call
site. The `InputBag` getters have none of this: `getInt()` returns `int`,
`getString()` returns `string`, and a missing key yields the declared default
rather than a sentinel.

Existing `filter_input()` calls are legacy to be converted, not a pattern to
copy.

### Null Safety

- **Early returns:** Flatten null checks with early returns rather than nesting.
- **Null coalescing:** `??` for defaults, `??=` for lazy initialization.
- **Null-safe operator:** `?->` for optional chaining, but no more than two
  levels deep.
- **Never suppress nullable warnings.** If PHPStan says a value might be null,
  handle the null case explicitly. Do not add `@var` casts or `@phpstan-ignore`
  comments to silence it.

### Static Analysis (PHPStan)

PHPStan runs at level 10 (`max`). Key principles:

- **Fix at the source, not the sink.** When PHPStan reports a type error, trace
  it back to where the wrong type was introduced. Do not suppress at the point
  where it manifests.
- **Narrow, don't cast.** When a value is `mixed` or a union type, narrow with
  `is_string()`, `instanceof`, etc. — do not cast with `(string)`, `(int)`.
  Casts silently coerce invalid data.
- **Avoid inline `@var` casts.** Each one should prompt the question: why does
  the type not match, and can the source be fixed?
- **Avoid baselines.** Never add new baseline entries — fix the underlying type
  error. When you change a line that has baseline entries, fix those errors and
  lower the baseline counts in the same change. Entries on lines you didn't
  change are out of scope, so a one-line fix in a large legacy file stays one
  line instead of becoming a cleanup of hundreds of entries. The baseline
  records errors by file and message, not by line, so to find the ones on your
  lines, temporarily replace `.phpstan/baseline/loader.php` with
  `<?php return [];`, run `composer phpstan -- --error-format=json`, keep the
  errors on lines your diff changes, and restore the file.
- **Array typing progression** (worst to best): bare `array` → `array<K, V>` →
  `list<T>` → `non-empty-list<T>` → array shape → `@phpstan-type` alias → DTO.
  Convert shapes to DTOs when they exceed 3-4 keys or appear in multiple places.
- **Always run on the full codebase** and filter output for changed files. Never
  run on a subset — PHPStan's type inference depends on full-codebase context.

### Authorization Modeling

When an operation requires authorization, type the principal — do not pass
authorization context as strings or bare integers:

```php
// Bad
function approveOrder(int $userId, int $orderId): void {}

// Good
function approveOrder(ClinicalUser $approver, OrderId $orderId): void {}
```

When an operation is scoped to a facility or tenant, encode that scope in the
type (e.g., a scoped repository) rather than relying on runtime checks scattered
through the codebase.

## Commit Messages

Follow [Conventional Commits](https://www.conventionalcommits.org/):

```
<type>(<scope>): <description>
```

**Types:** feat, fix, docs, style, refactor, perf, test, build, ci, chore, revert

**Examples:**
- `feat(api): add PATCH support for patient resource`
- `fix(calendar): correct date parsing for recurring events`
- `chore(deps): bump monolog/monolog to 3.10.0`

### Breaking Changes

A change to a public constructor or method signature that existing callers can
hit (a new required parameter, a reordered or removed one) is a breaking change,
even if every in-tree caller is updated. Modules and site code may call it. So is
any new parameter, even an optional one, on a method that existing classes
override or implement.

- Add `!` after the type or scope: `feat(questionnaire)!: ...`.
- Open the PR description with a **Breaking changes** section: the old and new
  signatures, who is affected, and the fix for their code.
- The release notes pick this up. `ChangelogGenerator` lists a `!` PR under
  **Breaking Changes**, linked to the PR, so readers find the details in the
  PR's Breaking changes section.

### AI Assistance Trailer

Add a trailer naming the tool to every commit AI helped make, including docs
and deletions: `Generated-By` only if the AI made every change in the commit,
`Assisted-By` if a person made any.

```bash
git commit --trailer "Generated-By: Claude Code" -m "fix(calendar): correct date parsing"
```

## Service Layer Pattern

New services should extend `BaseService`:

```php
namespace OpenEMR\Services;

class ExampleService extends BaseService
{
    public const TABLE_NAME = "table_name";

    public function __construct()
    {
        parent::__construct(self::TABLE_NAME);
    }
}
```

## Module/Core Boundaries

Dependencies point one way: a module reaches core by subscribing to an event,
and core reaches a module by dispatching one.

- **Core must not name a class from a module's namespace.** A module namespace
  (`OpenEMR\Modules\...`, or a vendor-prefixed variant such as
  `Acme\OpenEMR\Modules\...`) must not appear in a `use` statement, a type
  declaration, or a static call under `src/`, `library/`, `templates/`, or
  `interface/` outside `interface/modules/`. Some modules ship in-tree under
  `interface/modules/custom_modules/` and others arrive through Composer, so a
  name that resolves in a development checkout is not guaranteed to resolve in
  a given deployment — and a bundled module can still be removed or disabled.
  Wrapping the reference in an "is this module installed" check does not fix
  it: core's source still names a symbol it does not own, which is what static
  analysis, `composer-require-checker`, and the test suite see. A probe that
  assembles the class name as a string and passes it to `class_exists()` is
  the exception, because no analyzer resolves a string as a dependency.
- **Core robustness fixes must not be gated on a module being present.** If
  core has a bug (null handling, escaping, error paths), fix it
  unconditionally — the fix must hold whether or not any module is installed.
- **Module-specific UI belongs in the module,** emitted via events
  (`MenuEvent`, `RenderEvent`, `EncounterMenuEvent`) or module controllers,
  not hardcoded into a core template behind a module check.

When core needs a value only a module can supply, dispatch an event that
carries the inputs, let listeners contribute, and use whatever came back.
`OpenEMR\Events\Core\StyleFilterEvent` is the shape: core constructs the event
with its inputs, listeners fill an accumulator, core uses the result. With no
listener subscribed the accumulator is empty and core behaves exactly as it
does without the module, which is also how to verify the seam — exercise it
both ways and diff. Give the event a slot per insertion point rather than one
trailing slot; code with early-exit paths cannot express "contribute before
the first return" with a single append.

`library/dated_reminder_functions.php` predates this rule and imports
`OpenEMR\Modules\FaxSMS\Controller\AppDispatch` directly. Treat it as
something to migrate to an event, not as precedent.

## File Headers

When modifying PHP files, ensure proper docblock:

```php
/**
 * Brief description
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Your Name <your@email.com>
 * @copyright Copyright (c) YEAR Your Name or Organization
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
```

Preserve existing authors/copyrights when editing files.

The `License Headers` check and its pre-commit hook run
`php bin/console --skip-globals openemr:license-headers` on every PHP, JS,
CSS, SCSS, and Twig file a change touches. Each needs a `@license` tag whose
value `.license-headers.yaml` allows for its path; JS, CSS, and SCSS use the
same `/** */` header, and Twig uses `{# #}`. Third-party and generated code is
exempt there instead: never add a GPL tag to code the project does not own.

## Common Gotchas

- Multiple template engines: check extension (.twig, .html, .php)
- Event system uses Symfony EventDispatcher
- **Bind-mount permissions / HOST_UID:** openemr-cmd auto-exports
  `HOST_UID`/`HOST_GID` on every `up`/`worktree up`, and the in-container
  apache user adopts your host uid via the entrypoint. Bind-mounted files
  apache writes are host-owned, so host-side edits (incl. `git commit`)
  work regardless of your host uid. Use openemr-cmd consistently —
  bypassing it skips the export and leaves apache at uid=1000, the
  usual cause when `EACCES` shows up on bind-mount edits.
- **Pre-commit hooks:** Install with `openemr-cmd prek-install` (alias `pi`).
  This writes git hooks that route through the running openemr container, so
  `git commit` validates against the project's full `.pre-commit-config.yaml`
  suite (phpstan, rector, phpcs, codespell, actionlint, hadolint, and more)
  without requiring PHP, Node, Python, codespell, actionlint, or hadolint on
  the host. Manual passthrough is `openemr-cmd prek run [args...]` (use
  `--all-files` for a whole-codebase check before pushing). See
  CONTRIBUTING.md's "Pre-commit hooks for the docker dev environment"
  section (Advanced Use item 2) for the full workflow.
  If you maintain a full host PHP/Composer/Python toolchain instead, use
  `prek install` (or `pre-commit install` if prek is unavailable) for hooks
  that run directly on the host; `prek run --all-files` is the manual form.
- Custom PHPStan rules in `tests/PHPStan/Rules/` enforce project conventions
  (forbidden globals, forbidden direct instantiations, namespace rules, etc.)
- Commit messages are validated against Conventional Commits format in CI

## Key Documentation

- `CONTRIBUTING.md` - Contributing guidelines
- `API_README.md` - REST API docs
- `FHIR_README.md` - FHIR implementation
- `tests/Tests/README.md` - Testing guide
- `docs/pr-shepherding/` - Reviewing a batch of open PRs on a chosen subject (area, author, milestone)
- `docs/maintainer-playbook/` - Recurring maintainer-side tasks on a predictable cadence (PHP/Alpine drops+adds, etc.)

<!-- multi-agent-workflow:begin (installed by the multi-agent-workflow skill; edit freely, re-install replaces this block) -->
## Multi-agent workflow (the default for any non-trivial change)

The main agent is the **orchestrator**. It plans the work, briefs sub-agents, checks their output and reports. It never writes product code itself. Four sub-agent roles, each a fresh, isolated agent (the Agent tool or the Workflow tool):

| Role | Reads | Writes | Must not see |
|---|---|---|---|
| **Planner/designer** | requirements, repo, `CLAUDE.md` | only `docs/work/<task>/plan.md`: scope, design, acceptance criteria, file ownership per role, risks | any code of the engineer |
| **Software engineer** | the plan, repo | product source only (`src/**`, `library/**`, `interface/**`, `templates/**`, `sql/**`, `public/**`, `portal/**`, `apis/**`, `oauth2/**`), plus its own unit tests for new code | the critic's rubric and scoring internals; held-out acceptance tests |
| **Tester** | the plan's acceptance criteria, the repo | tests only (`tests/**`, `**/*Test.php`), never product source | the engineer's report or claims |
| **Brutal critic** | the plan, the diff, the tester's raw output | nothing (read-only; it may run commands) | the engineer's self-assessment, the planner's rationale |

The roles are defined in `.claude/agents/` (`planner`, `engineer`, `tester`, `critic`, each with a restricted tool list; the critic has no Edit or Write). Use them as the sub-agent types. Plans live in `docs/work/<task>/plan.md`. Tests the engineer must not see go in `acceptance/` (tester-owned; tell the engineer not to read it). Brief templates and the critic rubric: `.claude/workflow/PLAYBOOK.md`. Lane config: `.claude/workflow.json`.

Rules for the orchestrator:

1. **Brief each sub-agent like a stranger.** Every brief states the objective, the exact inputs (file paths), the allowed paths to edit, the forbidden paths, the commands to run, the output format (use a schema when the Workflow tool is used) and the done condition. Hand over artifacts (plan file, diff, raw command output), not your own narrative or conclusions, and never tell a reviewer what you think of the work.
2. **Isolation is the anti-cheating mechanism.** Do not forward one role's output to another unless this table allows it. The tester writes acceptance tests from the plan, without reading the engineer's summary. The critic judges the diff and raw results. Feed the engineer the critic's findings (issue plus required fix), but not the score formula or how to raise it.
3. **Order of work:** step 0 (branch, below) -> plan -> (engineer and tester in parallel from the same plan, blind to each other) -> orchestrator runs all gates -> critic -> fix round -> re-test -> re-score. Fan out in parallel only over disjoint directories; do shared contracts and interfaces first, then the modules that depend on them, then the UI.
4. **Loop and stop:** at most 3 rounds. Stop as soon as the critic scores above 9.0 (out of 10) with every gate green. If the last round is still below it, stop anyway and report the remaining blockers honestly. Do not add rounds on your own. Then run the finish steps (rule 11).
5. **Verify yourself, never trust a report.** After every engineer or fixer round the orchestrator runs every gate (`openemr-cmd psr12-report`, `openemr-cmd phpstan`, `openemr-cmd rector-dry-run`, `openemr-cmd php-parserror`, `openemr-cmd codespell`, `npm run lint:js`, `openemr-cmd phpunit-isolated`, then `openemr-cmd unit-test`, `openemr-cmd services-test`, `openemr-cmd api-test` (stack must be up)) with its own isolated resources, and checks the lane with `npm run check:lane -- --role <engineer|tester|planner|critic> --base <sha the round started from>`. The base is the previous round's commit. When two roles edit in the same round, take a `git stash create` snapshot before each role starts (fall back to `HEAD` when the tree is clean and it prints nothing) and use it as that role's base, so one role's edits are never charged to the other. It fails when the engineer modified, deleted or renamed an existing test, fixture or evaluator config (`phpunit*.xml`, `phpstan.neon.dist`, `.phpstan/**`, `phpcs.xml.dist`, `rector*.php`, `eslint.config.mjs`, `jest.config.js`, `.pre-commit-config.yaml`, `.github/**`, `.sqruff`, `.license-headers.yaml`, `AGENTS.md`, `CLAUDE.md`, `.claude/**`, `scripts/check-*`), when the tester touched product source, when the planner wrote outside `docs/work/`, when the critic changed anything, when anyone touched a protected path, or when a diff adds a skip/only/todo/xfail marker or a lint or type suppression, or drops net assertions. Any breach rejects the round, however green the run looks. The check is a tripwire, not a sandbox: that is why the orchestrator runs it, not the agent.
6. **Critic standards:** it runs the gates itself, cites `file:line` evidence for every finding, scores each dimension 0-10 against the rubric in the brief, applies caps (gates failing, fabricated or hard-coded values, fake tests, an engineer touching tests, clinical-data or ACL invariant violations) and returns an ordered list of blockers each with the exact required fix. No praise, no averaging kindness. It is told that a high score it cannot justify is a failure.
7. **Tests are the evaluator.** An engineer who needs a test changed reports it to the orchestrator, who sends it to the tester. The engineer never edits a failing test to make it pass.
8. **Shared resources:** each agent gets its own isolated resources (its own scratch directory under tmp/ (the shared dev docker stack and its database are used only by the orchestrator for DB-backed suites; sub-agents run the isolated suite, or a worktree stack the orchestrator assigned via `openemr-cmd worktree`)) and its own scratch directory. No sub-agent commits, pushes, switches branches or edits protected paths (`sites/**`, `public/assets/**`, `swagger/**`). Only the orchestrator commits and pushes, as rule 11 says.
9. **Scale to the task.** This costs several times the tokens of one agent. For a typo, a doc edit or a one-file fix, skip the pipeline and do it directly. For anything touching ACL/authentication, encryption, clinical data writes, schema/upgrade SQL, FHIR/C-CDA output, the patient portal or the invariants, always run the full pipeline.
10. **Report honestly:** the final message gives the critic's score per round, what the gates showed, what is still open and what was not verified. Failing or skipped steps are stated, not softened.
11. **Branch, commit, PR (orchestrator only):**
    - **Step 0:** refuse to start on `master` or with a dirty tree. Run `git switch master && git pull --ff-only`, then `git switch -c <type>/<task-slug>` (`feat/`, `fix/`, `docs/`, `chore/`). If the harness already gave you a worktree on its own branch, use that. Sub-agents are told the branch name and must not switch it. Record the start time right away with `date -u +%FT%TZ` (and keep it in `tmp/orch/start-time` so it survives a context compaction); it goes in the PR body.
    - **Commit per passed round:** commit `plan`, then `round 1`, `round 2` and so on, only when that round's gates and the lane check are all green. A red round is fixed, never committed. Before each commit, scan the staged diff for secrets and never stage `.env` files or `.claude/settings.local.json`. Commit messages end with the Co-Authored-By trailer given in the session.
    - **Finish:** push the branch and run `gh pr create --base master`. The PR is ready for review only when the critic scored above 9.0 with every gate green; otherwise open it as `--draft` and list the blockers. The body has the score per round, the gate results, open items, what was not verified, a **Time spent** note, and the Claude Code attribution line. The **Time spent** note gives the start time (from step 0), the end time (`date -u +%FT%TZ` taken just before `gh pr create`) and the total elapsed time as hours and minutes, all in UTC. Say when the clock includes waiting on the user or on long stack builds; state the figures as measured and do not estimate them.
    - **Never:** merge, push to `master`, force-push, request reviewers or delete branches. After the user says the PR is merged: sync `master` and delete the branch, locally and on the remote.
    - **Skipped pipeline** (rule 9, typo or doc edit): still use a branch and PR, never commit to `master`; commit and open the PR only when the user asks.

### Gates

| Gate | Command | Notes |
|---|---|---|
| lint | `openemr-cmd psr12-report` | PHP style (composer phpcs) |
| static analysis | `openemr-cmd phpstan` | PHPStan level 10, no new baseline entries |
| rector | `openemr-cmd rector-dry-run` | must report no changes |
| syntax | `openemr-cmd php-parserror` | php -l |
| spelling | `openemr-cmd codespell` |  |
| js lint | `npm run lint:js` | only if JS changed |
| isolated tests | `openemr-cmd phpunit-isolated` | no DB needed |
| db tests | `openemr-cmd unit-test`, `openemr-cmd services-test`, `openemr-cmd api-test` | need the dev docker stack up; e2e (`openemr-cmd e2e-test`) only for UI changes |

### Invariants (violating these is a bug; the critic checks them)

- Every new PHP file starts with `declare(strict_types=1)`; native types everywhere; no `mixed` without narrowing.
- PHPStan level 10: never add baseline entries; fix the type error at its source, no `@phpstan-ignore` or inline `@var` casts.
- Core (`src/`, `library/`, `templates/`, `interface/` outside `interface/modules/`) must not name module-namespace classes; use events.
- Dependencies via constructor injection; request input via the Symfony `Request`, no `$_GET`/`$_POST`/`$_REQUEST`/`filter_input()` in new code; globals via `OEGlobalsBag`.
- No direct output from PHP; render via Twig or return a `Response`. Use `QueryUtils` for queries; SQL in `<<<'SQL'` nowdocs.
- Schema changes only via `sql_upgrade.php` (no Doctrine Migrations, no `AFTER`); `v_database` in `version.php` must exceed master's.
- A catch that could catch `\Error`/`\Exception` must rethrow; never expose `$e->getMessage()` to users; clinical data skipped on write must be reported to the user.
- Audit events for writes inside a transaction are queued until after the outermost commit.
- Compliance-governed output (C-CDA, FHIR, QRDA, Direct) must not change without reading `docs/architecture/compliance.md`.
- Commits follow Conventional Commits; breaking signature changes use `!` and a PR 'Breaking changes' section.
- Read the relevant `docs/architecture/` document before touching forms, schema, queries, file I/O, ACL, encryption, i18n, REST/FHIR or the portal.
<!-- multi-agent-workflow:end -->
