# Plan: content-hashed OmniSyn asset URLs

Branch `fix/omnisyn-asset-cache-bust`. PR title type and scope: `fix(omnisyn): ...` (not breaking, no `!`).

## 1. Goal and non-goals

**Goal.** Every static asset URL the OmniSyn module emits carries a query parameter derived from the file's content: the two fee-sheet assets (`public/js/omnisyn-fee-sheet.js`, `public/css/omnisyn.css`, registered through the filter events), the print stylesheet (`public/css/omnisyn-print.css`), the demo-login script (`public/js/omnisyn-demo-login.js`) and the settings script (`public/js/omnisyn-settings.js`). A deploy that changes a file then changes its URL, so a browser or CDN cache keyed on the full URL (Cloudflare, `max-age=14400`) cannot serve the old copy. Today the fee-sheet assets get only core's `v=<v_js_includes>` (the OpenEMR build counter), which does not change on a module redeploy; the other three use the same counter themselves.

**Non-goals.** No change to core (`src/Core/Header.php`, the filter events). No change to cache headers or Cloudflare settings, to asset contents, to when assets are registered (fee-sheet gating, kill switch), or to controller and listener constructor signatures. No build step or manifest file.

## 2. Design

Facts verified in code (how each URL is assembled today):

| Asset | Assembled in | Today's final URL | Who appends `v` |
|---|---|---|---|
| `js/omnisyn-fee-sheet.js`, `css/omnisyn.css` | `Bootstrap::addScript/addStyle` via `publicPath()` (webroot from `OEGlobalsBag::getWebRoot()`) | `<path>?v=<counter>` | core `Header::createElement` (`&v=` if the path has `?`, else `?v=`) |
| `css/omnisyn-print.css` | `ServiceFactory` (about line 203), passed as a string to `PrintController`, rendered by `templates/omnisyn/patient_estimate.html.twig` as `href="{{ stylesheetUrl\|attr }}"` | `<path>?v=<counter>` | `ServiceFactory` itself; the twig adds nothing |
| `js/omnisyn-demo-login.js` | `ServiceFactory::demoLoginPicker` (about line 363), a closure passed to `DemoLoginPickerListener`, rendered by `templates/login/demo_picker.html.twig` as `src="{{ ...scriptUrl\|attr }}"` | `<path>?v=<counter>` | `ServiceFactory`; the twig adds nothing |
| `js/omnisyn-settings.js` | `settings.html.twig` line 117: relative `js/omnisyn-settings.js?v={{ assetVersion\|attr_url }}`; `SettingsController::$assetVersion` (string) is fed by `ServiceFactory::settingsController` (about line 245) with `v_js_includes` | `js/omnisyn-settings.js?v=<counter>` | the twig; one `?` already |

Core keeps its `v` for the fee-sheet assets, so the hash needs a different parameter name (`h`), never a second `v`. Existing tests construct `Bootstrap` with three arguments (for example `tests/Tests/Isolated/Modules/OmniSyn/FeeSheetFirstOpenTest.php` lines 84 and 253), `SettingsController` with an `'asset-v1'` string (`SettingsControllerTest.php` line 99 asserts `js/omnisyn-settings.js?v=asset-v1`), `DemoLoginPickerListener` with a closure and `PrintController` with a URL string. Those signatures and the settings twig stay as they are, so all URL assembly changes happen in the composition code that builds the strings.

Changes (module only, under `interface/modules/custom_modules/oe-module-omnisyn/`):

1. New `src/Assets/AssetVersioner.php` (`final readonly`, `declare(strict_types=1)`, license header).
   - Constructor: `string $publicDirectory` (absolute path of the module's `public/` dir), `LoggerInterface $logger`, `?\Closure $reader = null`. The reader is `\Closure(string): ?string` returning the content or null. The default reader returns null unless the path is a readable file (`is_file`/`is_readable`, then `file_get_contents`, `false` treated as null), so there is no PHP warning and no error suppression.
   - `hashFor(string $relativePath): ?string`: first 12 lowercase hex characters of `hash('sha256', $content)`; null when the file cannot be read. Memoised per instance by relative path, failures included, so a file is read at most once per request (mutable memo held outside the readonly object, for example in a small holder; engineer decides, the class stays immutable to callers).
   - `versionedUrl(string $url, string $relativePath, ?string $buildCounter = null): string`: builds the query from `h=<hash>` (omitted if the hash is null) followed by `v=<rawurlencode($buildCounter)>` (omitted if the counter is null or empty), joined as `?first&second`. Exactly one `?`, `&` between parameters, no query at all when both are omitted. The fee-sheet call passes no counter (core adds `v`); the other two URL sites pass the counter so their existing `v` is kept.
   - A missing or unreadable file never throws. The URL then carries only the counter (or nothing), and one PSR-3 warning is logged per path with a context array (`['file' => $relativePath]`), with no interpolation and no exception text. A log line is the report: nothing clinical is dropped and the page still works. Empty content hashes normally.
2. `Bootstrap`: optional trailing constructor parameter `?AssetVersioner $assets = null`; when null, build the default from `dirname(__DIR__) . '/public'` with `Psr\Log\NullLogger`. `addScript` and `addStyle` pass their URL through `versionedUrl($url, 'js/omnisyn-fee-sheet.js')` and `versionedUrl($url, 'css/omnisyn.css')` (no counter). `publicPath()` is unchanged, so the webroot prefix is preserved.
3. `ServiceFactory`: one shared `AssetVersioner` (logger from `ServiceContainer::getLogger()`, the same source the rest of the factory uses). The three non-fee-sheet sites use it:
   - print stylesheet: `versionedUrl(<webroot>/interface/modules/custom_modules/oe-module-omnisyn/public/css/omnisyn-print.css, 'css/omnisyn-print.css', <v_js_includes>)`, giving `...omnisyn-print.css?h=<hash>&v=<counter>`.
   - demo-login script: same, with `js/omnisyn-demo-login.js`; the closure keeps evaluating at render time.
   - settings script: pass `$versioner->hashFor('js/omnisyn-settings.js') ?? v_js_includes` as the `assetVersion` argument. The twig is unchanged and renders `js/omnisyn-settings.js?v=<hash>`; the hash replaces the counter as the `v` value because the relative-path twig has a single `v` slot and a single `?`. If the engineer finds that cleaner, a `ModuleAssetUrls` helper may hold these three assemblies so they can be tested without `ServiceFactory` (see criterion 12); either way the output strings must be as specified.
4. `openemr.bootstrap.php`: pass the same versioner (with the module logger) to `Bootstrap`. Minimal edit.
5. README: one short note that asset URLs carry a content hash and why.

Rejected alternatives:
- Changing core `Header` so `v` is the hash: core change, affects every module.
- `filemtime`: changes on checkout or rebuild without a content change, differs across replicas.
- Build-time manifest or renamed files: adds a build step and breaks `tests/js` paths.
- Replacing `v` with `h` on the sites that assemble their own URL: drops the existing build-counter bust for no benefit; both parameters are kept.
- Changing the settings twig and controller to take two parameters: breaks `SettingsControllerTest` line 99 and widens the diff.
- A global static cache: not injectable, harder to test.

## 3. Acceptance criteria

Each is checked by an isolated PHPUnit test (`vendor/bin/phpunit -c phpunit-isolated.xml --filter OmniSyn`). Versioner unit tests use an in-memory reader closure; per-asset tests read the real files from the repository. Expected hashes are always computed in the test as `substr(hash('sha256', file_get_contents($realFile)), 0, 12)`, never typed in. The webroot and counter are test inputs (try `/openemr` and `''` for the webroot, and a counter with a character that needs encoding, such as `8 3`).

Versioner:
1. `versionedUrl(U, 'js/x.js')` for content `A` equals `U . '?h=' . substr(hash('sha256', 'A'), 0, 12)`, and matches `/\?h=[0-9a-f]{12}$/`.
2. Same content gives the same URL on two separate instances.
3. Different content (`A`, `B`) gives different `h` values.
4. After two calls for one path the reader has been called exactly once; the same holds when the first read failed (and only one log entry exists).
5. Reader returns null: with no counter the URL is returned byte-for-byte unchanged; with counter `83` the result is `U . '?v=83'`; nothing is thrown; a test PSR-3 logger holds exactly one warning with the relative path in its context and no path or exception text in the message.
6. Empty content is hashed (equals the sha256 prefix of `''`), not treated as missing.
7. Default reader against a temp directory: a real file gives the correct hash; a nonexistent file and a directory path give the fallback URL with no PHP warning or deprecation (the test fails on either).
8. With hash and counter, the result is `U . '?h=<hash>&v=<rawurlencoded counter>'`, with exactly one `?` and exactly one `h=` and one `v=`. If `U` already contains `?`, the parameters join with `&` instead (still one `?`).

Per asset (real files, final URL string compared in full):
9. Fee-sheet script: `Bootstrap::addScript` on a script name ending `/forms/fee_sheet/new.php` adds exactly one entry, equal to `<webroot>/interface/modules/custom_modules/oe-module-omnisyn/public/js/omnisyn-fee-sheet.js?h=<hash of that file>`. Entries already in the event are kept and the OmniSyn one is last. A non-fee-sheet script name adds nothing.
10. Fee-sheet style: `Bootstrap::addStyle` likewise gives `<webroot>/.../public/css/omnisyn.css?h=<hash of that file>`. For criteria 9 and 10, applying core's append rule (`&v=<counter>` when the path contains `?`) gives a URL with one `?`, one `h` and one `v`: assert the entry contains exactly one `?` and no `v=`.
11. Print stylesheet: the URL handed to `PrintController` equals `<webroot>/interface/modules/custom_modules/oe-module-omnisyn/public/css/omnisyn-print.css?h=<hash of that file>&v=<counter>`. Rendered through `patient_estimate.html.twig`, the `<link>` `href` attribute, after HTML-unescaping, equals that URL, which has one `?`.
12. Demo-login script: the URL returned by the closure given to `DemoLoginPickerListener` equals `<webroot>/.../public/js/omnisyn-demo-login.js?h=<hash of that file>&v=<counter>`. Rendered through `demo_picker.html.twig`, the `<script>` `src`, after HTML-unescaping, equals it. Settings script: the `assetVersion` value passed to `SettingsController` equals `<hash of public/js/omnisyn-settings.js>`, and the rendered settings page contains `js/omnisyn-settings.js?v=<that hash>"` with one `?`. Criteria 11 and 12 test the real composition, either through `ServiceFactory` if it can be exercised in isolation or through the helper the engineer extracts; the tester should check what is reachable and report any assembly it could not test.
13. For each of the three non-fee-sheet assets, with the file unreadable, the URL falls back to the build counter alone (`?v=<counter>` for print and demo-login, `?v=<counter>` for settings) and the page still renders.
14. Existing OmniSyn isolated tests pass unmodified (`KillSwitchTest`, `FeeSheetFirstOpenTest`, `FormStylingContractTest`, `ModuleStaticChecksTest`, `SettingsControllerTest`, `acceptance/*`). A three-argument `new Bootstrap(...)` still works, and with the kill switch off no listener is added.

## 4. File ownership

Engineer may edit (module only):
- `interface/modules/custom_modules/oe-module-omnisyn/src/Bootstrap.php`
- the new `src/Assets/AssetVersioner.php` (and an optional small `ModuleAssetUrls` helper beside it)
- `interface/modules/custom_modules/oe-module-omnisyn/src/ServiceFactory.php`
- `interface/modules/custom_modules/oe-module-omnisyn/src/Web/SettingsController.php` and `templates/omnisyn/settings.html.twig` (only if actually needed; the design expects neither to change)
- `interface/modules/custom_modules/oe-module-omnisyn/openemr.bootstrap.php`
- `interface/modules/custom_modules/oe-module-omnisyn/README.md` (one note)
- new unit-test files for its own new classes only.

**If an existing test asserts one of the old URLs** (for example a `?v=<counter>` form), the engineer must not edit it, delete it or work around it. It stops, reports the test path, the assertion and the new expected string to the orchestrator, and the orchestrator sends it to the tester, who updates the test. From reading the code, the existing tests build their own URL strings (`SettingsControllerTest` passes `'asset-v1'`, `DemoLoginRenderTest` and `DemoLoginPickerListenerTest` pass literals, `PrintRig` passes `/css/omnisyn-print.css`), so none is expected to break.

Tester may edit: new files under `tests/Tests/Isolated/Modules/OmniSyn/` only (including an `acceptance/` subfolder the engineer must not read), plus updates to existing OmniSyn tests the orchestrator routes to it.

Off limits for both: `src/Core/**`, `src/Events/**`, `phpunit*.xml`, `phpstan*`, `.phpstan/**`, `.claude/**`, `AGENTS.md`, `CLAUDE.md`, `public/js/**` and `public/css/**` (asset contents), `sql/**`, `version.php`. The engineer also must not touch any existing test or fixture.

## 5. Invariants at risk

- Core must not name module classes: no core file changes; guarded by the lane check and a diff showing module paths only.
- Strict types, native types, no `mixed` without narrowing, PHPStan level 10, no baseline entries: the new classes are typed throughout; full PHPStan gate.
- Catch rule: the design needs no `catch`; any added one names specific types or rethrows.
- No `$GLOBALS` or superglobals: webroot and counter still come from `OEGlobalsBag`; filesystem path from `dirname(__DIR__)`.
- No direct output; twig escaping: the print and demo-login URLs now contain `&`. They are rendered through `|attr`, which escapes it for the attribute; criteria 11 and 12 check the unescaped result. The settings twig is unchanged and its `|attr_url` encodes the hash (hex, so unchanged).
- Fail-open page: a hash failure must never break a page; criteria 5, 7 and 13.
- Never expose exception text to users: a log line with a context array is the only report; criterion 5.
- Not a breaking change: new constructor parameters are optional and trailing, and `Bootstrap` is final; criterion 14.

## 6. Risks and open questions

- The hash covers only the file itself. If `omnisyn.css` imports another asset or a JS file loads further files, those are not covered (engineer confirms by grepping `@import` in the CSS; none are expected).
- The settings page now uses the hash as the value of `v` (`v=<hash>`), unlike the other sites which use `h` plus `v`. This is deliberate to avoid changing the controller and twig; the user may prefer `h=<hash>&v=<counter>` there too, which costs a twig and controller change and an update to `SettingsControllerTest` line 99 (tester-owned).
- Print and demo-login URLs change shape from `?v=N` to `?h=..&v=N`. Anything outside the repo that matches the old string exactly (a CDN rule, a smoke script) would stop matching. None found in the repo; the orchestrator should grep `docs/` and `docker/` for the old strings once.
- Reading five small files per request (only those a request uses), memoised per request, no cross-request cache.
- A missing file logs a warning on every page load that uses it; acceptable, it signals a broken deploy.
- A CDN that ignores query strings in its cache key would not be fixed; Cloudflare's default caches by full URL, which matches the observed stale `?v=83`. Not verified live unless the orchestrator runs the walkthrough stack.

## 7. Gates the orchestrator runs

Throwaway Docker per AGENTS.md ("Running tests with throwaway Docker"); no `openemr-cmd`.

```bash
IMG=openemr/openemr:latest@sha256:31384b818bb4afec3abd6a2cbcf8531104e7f11f190f9ffcb3832f1f43246001
run() { sudo -n docker run --rm --user "$(id -u):$(id -g)" -e COMPOSER_HOME=/tmp/c -v "$PWD":/w -w /w --entrypoint sh "$IMG" -c "$1"; }
run 'composer install --no-interaction --no-progress --ignore-platform-req=ext-*'
run 'vendor/bin/phpcs <changed php files>'
run 'vendor/bin/phpunit -c phpunit-isolated.xml --filter OmniSyn'
run 'vendor/bin/phpunit -c phpunit-isolated.xml'
run 'php -l <each changed php file>'
run 'php -d memory_limit=-1 vendor/bin/phpstan analyse --no-progress --error-format=raw'   # full codebase, background
run 'php -d memory_limit=-1 vendor/bin/rector process --dry-run --no-progress-bar'
run 'vendor/bin/codespell <changed files>'   # if codespell is not in the image, say it was not run
npm run check:lane -- --role engineer --base <sha>
npm run check:lane -- --role tester --base <sha>
npm run check:lane -- --role planner --base <sha>
```

JS lint and Jest are not needed (no JS changed). DB-backed suites are not needed (no new DB access); say so in the report. Tests that shell out to `git` fail in the container; compare against clean `master` before blaming the change.
