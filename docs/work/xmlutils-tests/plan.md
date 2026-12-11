# Plan: XmlUtils strict types and isolated tests

## Goal and non-goals

Goal: add `declare(strict_types=1)` to `src/Common/Utils/XmlUtils.php` and add an isolated PHPUnit test class that pins the observable behaviour of `XmlUtils::loadString()` and `tryLoadString()`: parse results, flag and class handling, failure reporting, XXE/NONET hardening, and restoration of the caller's libxml error-handling state.

Non-goals: any behaviour change to `XmlUtils` or `XmlParseException`; fixing defects found while testing (they go to the open questions); touching any other file; migrating call sites; commits, pushes or branch changes.

## Design

- `XmlUtils.php`: insert `declare(strict_types=1);` after the file docblock and before `namespace` (the repo convention seen in `tests/Tests/Isolated/Common/Utils/StringUtilsTest.php`). The file has no scalar-coercion call sites that could change behaviour (all parameters are already typed and the only inbound callers pass typed values); the engineer confirms this with a grep of `XmlUtils::` callers.
- New test `tests/Tests/Isolated/Common/Utils/XmlUtilsTest.php`, namespace `OpenEMR\Tests\Isolated\Common\Utils`, class extends `TestCase`, with a license-header docblock, `declare(strict_types=1)`, and `#[DataProvider]` providers each carrying the exact `@codeCoverageIgnore Data providers run before coverage instrumentation starts.` comment. Pure PHP with no DB; XML fixtures are inline strings. For the file-entity case the test writes a temp file with a unique marker string in `sys_get_temp_dir()` and removes it in `tearDown`.
- Assertions are by value (`assertSame` on strings, class names, booleans), not on implementation.
- Rejected: mocking libxml functions (not mockable, and tests would assert implementation); a separate test per flag file (one class is enough).

## Acceptance criteria

Run: `composer phpunit-isolated` (or `openemr-cmd pit`) filtered to `XmlUtilsTest`; the class passes with exit code 0. Each item below is a test.

1. `php -l src/Common/Utils/XmlUtils.php` exits 0, and the file's first statement after the docblock is `declare(strict_types=1);`, placed before `namespace`.
2. `loadString('<root><a>1</a><b id="x">two</b></root>')` returns a `SimpleXMLElement` whose root name is `root`, `(string) ->a` is `1`, `(string) ->b` is `two` and `->b['id']` is `x`.
3. With `LIBXML_NOCDATA`, `<r><![CDATA[hi <b>]]></r>` yields `(string) $r` equal to `hi <b>` and `asXML()` contains no `<![CDATA[`. Without the flag, `asXML()` still contains `<![CDATA[`.
4. With `LIBXML_NOEMPTYTAG`, `<r><e/></r>` yields `asXML()` containing `<e></e>`. Without it, `asXML()` contains `<e/>`.
5. Passing a subclass of `SimpleXMLElement` (defined in the test file) as `$class` returns an instance of exactly that subclass. The default call returns exactly `SimpleXMLElement`.
6. For several malformed inputs (unclosed tag, mismatched tags, empty string, plain text), `loadString` throws `XmlParseException` (a `RuntimeException`). The message starts with `Failed to parse XML: ` and the remainder is non-empty and contains the libxml message text for that error (for example the unclosed-tag case contains the libxml phrase for an unexpected end or mismatched tag, matched case-insensitively against what libxml reports on the test machine, obtained by the test itself via `libxml_get_errors()` from an independent parse).
7. `tryLoadString` returns `null` for each input in criterion 6 and returns an equal element (same `asXML()`) as `loadString` for valid input. It honours `$extraFlags` and `$class` like criterion 3 to 5.
8. NONET: given `<!DOCTYPE r [<!ENTITY x SYSTEM "http://127.0.0.1:<port>/secret">]><r>&x;</r>`, where the test binds a local listening socket on an ephemeral port, no connection is accepted and the parsed element's text does not contain any served content. Also run it with an external DTD URL `<!DOCTYPE r SYSTEM "http://127.0.0.1:<port>/d.dtd">`. If the socket cannot be bound the test is skipped, not passed. The call must not throw because of the DTD alone.
9. File entity: with the temp marker file, `<!DOCTYPE r [<!ENTITY x SYSTEM "file://<tmp path>">]><r>&x;</r>` parsed with default flags yields text that does not contain the marker.
10. Error-state restoration: for each of the initial states `libxml_use_internal_errors(false)` and `(true)`, `libxml_use_internal_errors()` called with no argument returns the same state after a successful `loadString`, after a failing `loadString` (exception caught), and after `tryLoadString` failure. The test resets the state in `tearDown`.
11. Side-effect check: after a failing parse, `libxml_get_errors()` is empty (the helper clears its own errors rather than leaking them to the caller).

## File ownership

- Engineer: `src/Common/Utils/XmlUtils.php` only, and only the `declare` line.
- Tester: `tests/Tests/Isolated/Common/Utils/XmlUtilsTest.php` (new). No other test, fixture or config edits.
- Off limits to both: `XmlParseException.php`, `phpstan` baselines, `composer.json`, CI config, other callers.

## Invariants at risk

The `CLAUDE.md`/`AGENTS.md` invariants that apply:

- Strict typing: guarded by criterion 1.
- Data providers must be annotated `@codeCoverageIgnore`: a review checklist item, grepped for.
- License header and PHPStan level 10 with no new baseline entries: the tester runs the `phpstan` composer script and `openemr:license-headers` on the new file.
- Tests must not need a DB: the class lives under `Isolated` and uses no globals.
- Behaviour unchanged: the diff of `XmlUtils.php` must be exactly one added line plus a blank line.

## Risks and open questions

Candidate defects observed while reading; none is planned for a fix, so the user decides:

1. `loadString` calls `libxml_clear_errors()` on entry. If the caller had internal errors enabled and had buffered errors, they are silently discarded. Criterion 11 only pins that nothing is left behind afterwards, not that earlier errors are preserved. Is the discard intended?
2. `LIBXML_NONET` blocks only network access. A caller passing `LIBXML_NOENT` through `$extraFlags` (with `file://` entities) would get local file contents expanded; the docblock says NONET is applied "regardless", but local XXE is not covered. Should `LIBXML_NOENT` be rejected or masked? Criterion 9 tests only default flags and deliberately does not pin the NOENT behaviour.
3. `$errors` is undefined if `simplexml_load_string` throws (for example an invalid `$class` raises `ValueError`/`TypeError`), though the exception propagates first, so there is no live bug. An invalid `$class` is not tested.
4. `DEFAULT_FLAGS` includes `LIBXML_NOERROR` while internal errors are enabled. This is harmless but redundant, and is noted only.
5. Criterion 6's exact libxml message wording varies by libxml2 version, so the test derives it from libxml at run time instead of hard-coding it.
