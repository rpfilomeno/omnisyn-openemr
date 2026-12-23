<?php

/**
 * Presenter and Twig templates: one test per outcome, asserting the rendered HTML.
 *
 * Covers plan acceptance criteria 29 to 37. The presenter must show what OmniSyn said without
 * reinterpreting it: status decides blocking, API order is preserved, null is "Not assessed", numbers
 * are printed as returned, and API text is escaped.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeHttpClient;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Fixtures;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\PresenterRig;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\TwigFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class ResultPresenterTest extends TestCase
{
    #[Test]
    public function clearedWithNothingToSayShowsOk(): void
    {
        $view = PresenterRig::claim($this, 'CLEARED');
        $this->assertStringContainsString('<span class="omnisyn-pill omnisyn-pill--CLEARED">CLEARED</span>', $view['html'], 'the pill says the status; the old OK badge is gone');
        $this->assertFalse($view['blocks']);
        $this->assertNotTrue($view['needs_confirm']);
        $this->assertStringNotContainsStringIgnoringCase('dialog', $view['html']);
        $this->assertStringNotContainsString('type="checkbox"', $view['html']);
        $this->assertStringNotContainsString('not checked', $view['html']);
    }

    #[Test]
    public function correctionsShowAsAQuietStripWithEachReasonAndRecommendation(): void
    {
        $view = PresenterRig::claim($this, 'CLEARED', [
            'corrections' => [
                Fixtures::clerkItem('ERR-01', 'Correction reason one', 'Correction recommendation one', 'AUTOFIX', 2),
                Fixtures::clerkItem('ERR-17', 'Correction reason two', 'Correction recommendation two', 'AUTOFIX', 1),
            ],
        ]);
        foreach (['Correction reason one', 'Correction recommendation one', 'Correction reason two', 'Correction recommendation two'] as $text) {
            $this->assertStringContainsString($text, $view['html']);
        }
        $this->assertFalse($view['blocks']);
        $this->assertStringNotContainsStringIgnoringCase('dialog', $view['html']);
        $this->assertStringNotContainsString('type="checkbox"', $view['html'], 'corrections need no confirmation');
        $this->assertStringNotContainsString('OmniSyn: OK', $view['html'], 'OK is only for nothing-to-report');
    }

    #[Test]
    public function correctionsAreShownForAnyStatusThatCarriesThem(): void
    {
        $view = PresenterRig::claim($this, 'BLOCKED', [
            'blocking' => [Fixtures::clerkItem('ERR-03', 'Block reason', 'Block recommendation', 'BLOCK', 1)],
            'corrections' => [Fixtures::clerkItem('ERR-01', 'Also corrected reason', 'Also corrected recommendation', 'AUTOFIX', 1)],
        ]);
        $this->assertStringContainsString('Also corrected reason', $view['html']);
        $this->assertStringContainsString('Also corrected recommendation', $view['html']);
        $this->assertTrue($view['blocks']);
    }

    #[Test]
    public function advisoryShowsABannerWithMessageChecklistAndAConfirmControl(): void
    {
        $view = PresenterRig::claim($this, 'ADVISORY', [
            'advisories' => [[
                'code' => 'ERR-33',
                'message' => 'Advisory message one',
                'checklist' => ['Checklist item alpha', 'Checklist item beta'],
                'recommendation' => 'Advisory recommendation one',
                'resolution' => 'ADVISORY',
            ]],
        ]);
        foreach (['Advisory message one', 'Checklist item alpha', 'Checklist item beta', 'Advisory recommendation one'] as $text) {
            $this->assertStringContainsString($text, $view['html']);
        }
        $this->assertStringContainsString('type="checkbox"', $view['html'], 'explicit tick-to-confirm control');
        $this->assertTrue($view['needs_confirm']);
        $this->assertFalse($view['blocks']);
    }

    #[Test]
    public function blockedListsItemsInExactlyTheResponseOrderNotPriorityOrder(): void
    {
        $view = PresenterRig::claim($this, 'BLOCKED', [
            'blocking' => [
                Fixtures::clerkItem('ERR-14', 'Reason CCC third by priority', 'Recommendation CCC', 'BLOCK', 3),
                Fixtures::clerkItem('ERR-03', 'Reason AAA first by priority', 'Recommendation AAA', 'BLOCK', 1),
                Fixtures::clerkItem('ERR-15', 'Reason BBB second by priority', 'Recommendation BBB', 'BLOCK', 2),
            ],
        ]);
        $html = $view['html'];
        $this->assertTrue($view['blocks']);
        $this->assertStringContainsStringIgnoringCase('dialog', $html, 'blocking dialog markup');

        $positions = [];
        foreach (['CCC', 'AAA', 'BBB'] as $tag) {
            $reason = strpos($html, 'Reason ' . $tag);
            $recommendation = strpos($html, 'Recommendation ' . $tag);
            $this->assertNotFalse($reason, 'reason ' . $tag . ' missing');
            $this->assertNotFalse($recommendation, 'recommendation ' . $tag . ' missing');
            $positions[$tag] = $reason;
        }
        $this->assertLessThan($positions['AAA'], $positions['CCC'], 'response order is C, A, B');
        $this->assertLessThan($positions['BBB'], $positions['AAA'], 'response order is C, A, B');
    }

    #[Test]
    public function referredShowsBlockingItemsButDoesNotBlockAndHasNoDialog(): void
    {
        $view = PresenterRig::claim($this, 'REFERRED', [
            'blocking' => [Fixtures::clerkItem('ERR-27', 'Referred blocking reason', 'Referred blocking recommendation', 'BLOCK', 1)],
            'hitl_task' => [
                'task_id' => '9',
                'task_ref' => 'TASK-DEMO-0009',
                'task_type' => 'MEDICAL_OFFICER',
                'state' => 'PENDING',
                'reason' => 'Task needs a medical officer',
                'recommendation' => 'Wait for the officer',
            ],
        ]);
        $this->assertFalse($view['blocks']);
        $this->assertStringContainsString('Referred blocking reason', $view['html']);
        $this->assertStringContainsString('Referred blocking recommendation', $view['html']);
        $this->assertStringContainsString('Task needs a medical officer', $view['html']);
        $this->assertStringNotContainsStringIgnoringCase('dialog', $view['html']);
    }

    #[Test]
    public function unpricedShowsNotPricedWithTheReturnedFields(): void
    {
        $view = PresenterRig::claim($this, 'UNPRICED', [
            'unpriced' => [
                'scheme' => 'SCHEME-X',
                'reason' => 'No tariff for this scheme',
                'missing_codes' => ['9Z', '8Y'],
                'fill_with' => 'Supply gross_sgd',
            ],
        ]);
        $this->assertStringContainsString('NOT PRICED', $view['html']);
        foreach (['No tariff for this scheme', '9Z', '8Y', 'Supply gross_sgd'] as $text) {
            $this->assertStringContainsString($text, $view['html']);
        }
        $this->assertFalse($view['blocks']);
    }

    #[Test]
    public function statutoryOverrideShowsRawStatusAndNeverBlocks(): void
    {
        $view = PresenterRig::claim($this, 'STATUTORY_OVERRIDE');
        $this->assertStringContainsString('STATUTORY_OVERRIDE', $view['html']);
        $this->assertFalse($view['blocks']);
        $this->assertStringNotContainsStringIgnoringCase('dialog', $view['html']);
    }

    #[Test]
    public function anAdvisoryWithNoItemsStillRendersTheConfirmCheckboxAndAContinueButton(): void
    {
        $view = PresenterRig::claim($this, 'ADVISORY', ['advisories' => []]);
        $html = $view['html'];

        $this->assertTrue($view['needs_confirm']);
        $this->assertFalse($view['blocks']);
        $this->assertStringContainsString('type="checkbox"', $html);
        $this->assertStringContainsString('omnisyn-confirm', $html);
        $this->assertStringContainsString('omnisyn-continue', $html);
        $this->assertStringContainsString('Continue', $html);
        $this->assertStringContainsString('OmniSyn reported an advisory for this claim.', $html);
        $this->assertStringNotContainsString('omnisyn-advisory-banner', $html, 'no items, so no banner');
        $this->assertStringNotContainsStringIgnoringCase('dialog', $html);
    }

    #[Test]
    public function anAdvisoryWithItemsRendersTheItemsTheControlAndNoNeutralMessage(): void
    {
        $view = PresenterRig::claim($this, 'ADVISORY', [
            'advisories' => [[
                'code' => 'ERR-33',
                'message' => 'Item advisory message',
                'checklist' => [],
                'recommendation' => null,
                'resolution' => 'ADVISORY',
            ]],
        ]);
        $html = $view['html'];

        $this->assertTrue($view['needs_confirm']);
        $this->assertFalse($view['blocks']);
        $this->assertStringContainsString('Item advisory message', $html);
        $this->assertStringContainsString('type="checkbox"', $html);
        $this->assertStringContainsString('omnisyn-continue', $html);
        $this->assertStringNotContainsString('OmniSyn reported an advisory for this claim.', $html);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function noConfirmStatusProvider(): iterable
    {
        yield 'CLEARED' => ['CLEARED', []];
        yield 'REFERRED' => ['REFERRED', []];
        yield 'REFERRED with advisories' => ['REFERRED', ['advisories' => []]];
        yield 'UNPRICED' => ['UNPRICED', ['unpriced' => ['scheme' => 'S', 'reason' => 'r', 'missing_codes' => ['9Z'], 'fill_with' => 'gross_sgd']]];
        yield 'STATUTORY_OVERRIDE' => ['STATUTORY_OVERRIDE', []];
    }

    /**
     * @param array<string, mixed> $extra
     */
    #[Test]
    #[DataProvider('noConfirmStatusProvider')]
    public function onlyAnAdvisoryStatusRendersAConfirmControlAndSetsNeedsConfirm(string $status, array $extra): void
    {
        $view = PresenterRig::claim($this, $status, $extra);

        $this->assertFalse($view['needs_confirm'], $status);
        $this->assertFalse($view['blocks'], $status);
        $this->assertStringNotContainsString('type="checkbox"', $view['html'], $status);
        $this->assertStringNotContainsString('omnisyn-continue', $view['html'], $status);
        $this->assertStringNotContainsString('omnisyn-confirm', $view['html'], $status);
        $this->assertStringNotContainsString('OmniSyn reported an advisory for this claim.', $view['html'], $status);
    }

    #[Test]
    public function blockedWithNoBlockingItemsStillRendersTheDialogWithGoBackAndNoConfirmControl(): void
    {
        $view = PresenterRig::claim($this, 'BLOCKED', ['blocking' => []]);
        $html = $view['html'];

        $this->assertTrue($view['blocks']);
        $this->assertFalse($view['needs_confirm']);
        $this->assertStringContainsStringIgnoringCase('dialog', $html);
        $this->assertStringContainsString('omnisyn-go-back', $html);
        $this->assertStringContainsString('Go back', $html);
        $this->assertStringNotContainsString('omnisyn-continue', $html);
        $this->assertStringNotContainsString('type="checkbox"', $html);
    }

    /**
     * @return iterable<string, array{string, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function blocksOnlyForBlockedProvider(): iterable
    {
        foreach (['CLEARED', 'ADVISORY', 'BLOCKED', 'REFERRED', 'STATUTORY_OVERRIDE', 'UNPRICED'] as $status) {
            yield $status . ' with blocking items' => [$status, true];
            yield $status . ' without blocking items' => [$status, false];
        }
    }

    #[Test]
    #[DataProvider('blocksOnlyForBlockedProvider')]
    public function blocksIsTrueExactlyWhenTheStatusIsBlocked(string $status, bool $withBlockingItems): void
    {
        $extra = $withBlockingItems
            ? ['blocking' => [Fixtures::clerkItem('ERR-03', 'Some blocking reason', 'Some recommendation', 'BLOCK', 1)]]
            : [];
        $view = PresenterRig::claim($this, $status, $extra);
        $this->assertSame($status === 'BLOCKED', $view['blocks'], 'blocks must follow status only, never blocking[] length');
    }

    /**
     * @return iterable<string, array{string, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function skippedProvider(): iterable
    {
        yield 'timeout' => ['TIMEOUT', false];
        yield 'http 5xx' => ['HTTP_5XX', false];
        yield 'network error' => ['NETWORK_ERROR', false];
        yield 'http 401' => ['HTTP_401', true];
        yield 'http 403' => ['HTTP_403', true];
    }

    #[Test]
    #[DataProvider('skippedProvider')]
    public function aSkippedCheckShowsTheNotCheckedBadgeAndNeverBlocks(string $reason, bool $configFault): void
    {
        $req = new Request('POST', 'https://omnisyn.invalid.example/integration/v1/claims/validate');
        $response = match ($reason) {
            'TIMEOUT' => new ConnectException('cURL error 28: Operation timed out', $req, null, ['errno' => 28]),
            'NETWORK_ERROR' => new ConnectException('cURL error 6: Could not resolve host', $req, null, ['errno' => 6]),
            'HTTP_5XX' => FakeHttpClient::json(503, ['error' => 'down']),
            'HTTP_401' => FakeHttpClient::json(401, ['error' => 'no']),
            'HTTP_403' => FakeHttpClient::json(403, ['error' => 'no']),
            default => throw new \UnexpectedValueException('unknown reason ' . $reason),
        };
        $view = PresenterRig::present(PresenterRig::harness($this), $response);

        $this->assertStringContainsString('OmniSyn: not checked', $view['html']);
        $this->assertStringContainsString($reason, $view['html'], 'the reason is shown as its enum text');
        $this->assertFalse($view['blocks']);
        if ($configFault) {
            $this->assertStringContainsStringIgnoringCase('configuration fault', $view['html']);
        } else {
            $this->assertStringNotContainsStringIgnoringCase('configuration fault', $view['html']);
        }
        $this->assertStringNotContainsString('OmniSyn: OK', $view['html']);
    }

    #[Test]
    public function anOpenCircuitShowsTheNotCheckedBadge(): void
    {
        $h = PresenterRig::harness($this, ['circuitFailureThreshold' => 1, 'failureThreshold' => 1, 'threshold' => 1]);
        $h->http->setDefault(FakeHttpClient::json(503, ['error' => 'down']));
        $h->validate(Fixtures::validateBody());
        $view = PresenterRig::presentNext($h);

        $this->assertSame(1, $h->http->count());
        $this->assertStringContainsString('OmniSyn: not checked', $view['html']);
        $this->assertStringContainsString('CIRCUIT_OPEN', $view['html']);
        $this->assertFalse($view['blocks']);
    }

    #[Test]
    public function nullIsNotAssessedAndZeroIsZeroInTheSamePanel(): void
    {
        $view = PresenterRig::claim($this, 'CLEARED', ['settlement' => [
            'corp' => 1234.56,
            'subsidy' => 17.25,
            'ip' => 301,
            'medisave' => null,
            'cash' => 0,
            'total' => 1552.81,
            'known_total_sgd' => 1552.81,
            'prevented_leakage_sgd' => 0,
        ]]);
        $html = $view['html'];
        $this->assertSame(1, substr_count($html, 'Not assessed'), 'only medisave is null; the 0 values must not read "Not assessed"');
        // Thousands are grouped in the integer part (plan omnisyn-panel-design-match, Q7); the digits are exactly as returned.
        foreach (['S$1,234.56', 'S$17.25', 'S$301', 'S$1,552.81'] as $number) {
            $this->assertStringContainsString($number, $html, 'number must be shown exactly as returned');
        }
        $this->assertStringNotContainsString('1234.56', $html, 'grouped, not bare digits');
        $this->assertStringNotContainsString('1,234.6<', $html, 'no rounding');
        $this->assertStringNotContainsString('1,235', $html, 'no rounding');
    }

    #[Test]
    public function aSettlementOfAllZerosNeverSaysNotAssessed(): void
    {
        $view = PresenterRig::claim($this, 'CLEARED', ['settlement' => [
            'corp' => 0, 'subsidy' => 0, 'ip' => 0, 'medisave' => 0, 'cash' => 0, 'total' => 0,
            'known_total_sgd' => 0, 'prevented_leakage_sgd' => 0,
        ]]);
        $this->assertStringNotContainsString('Not assessed', $view['html']);
    }

    #[Test]
    public function aSettlementOfAllNullsSaysNotAssessedForEachMoneyField(): void
    {
        $view = PresenterRig::claim($this, 'CLEARED', ['settlement' => [
            'corp' => null, 'subsidy' => null, 'ip' => null, 'medisave' => null, 'cash' => null, 'total' => null,
            'known_total_sgd' => 0, 'prevented_leakage_sgd' => 0,
        ]]);
        $this->assertGreaterThanOrEqual(6, substr_count($view['html'], 'Not assessed'));
    }

    #[Test]
    public function apiTextIsEscapedEverywhere(): void
    {
        $script = '<script>alert("x1")</script>';
        $img = '"><img src=x onerror=alert(2)>';
        $view = PresenterRig::claim($this, 'BLOCKED', [
            'blocking' => [Fixtures::clerkItem('ERR-03', $script, $img, 'BLOCK', 1)],
            'corrections' => [Fixtures::clerkItem('ERR-01', $script . 'c', $img . 'c', 'AUTOFIX', 1)],
            'advisories' => [[
                'code' => 'ERR-33',
                'message' => $script . 'a',
                'checklist' => [$img . 'l'],
                'recommendation' => $script . 'r',
                'resolution' => 'ADVISORY',
            ]],
            'unpriced' => ['scheme' => $script . 's', 'reason' => $script . 'u', 'missing_codes' => [$img . 'm'], 'fill_with' => $img . 'f'],
            'hitl_task' => [
                'task_id' => '1', 'task_ref' => 'TASK-1', 'task_type' => 'MOM_RULING', 'state' => 'PENDING',
                'reason' => $script . 't', 'recommendation' => $img . 't',
            ],
            'provenance' => $script . 'p',
        ]);
        $html = $view['html'];
        $this->assertStringNotContainsString('<script>alert', $html);
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringContainsString('&lt;img', $html);
    }

    #[Test]
    public function templatesDoNoArithmeticOrReformattingOverAmounts(): void
    {
        $dir = TwigFactory::templatesDir();
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $entry) {
            if ($entry instanceof \SplFileInfo && $entry->isFile() && str_ends_with($entry->getFilename(), '.twig')) {
                $files[] = $entry->getPathname();
            }
        }
        sort($files);
        $this->assertNotSame([], $files, 'no templates found in ' . $dir);

        foreach ($files as $file) {
            $source = (string) file_get_contents($file);
            $source = (string) preg_replace('/\{#.*?#\}/s', '', $source);
            preg_match_all('/\{\{(.*?)\}\}|\{%(.*?)%\}/s', $source, $matches);
            foreach (array_merge($matches[1], $matches[2]) as $expression) {
                $expression = trim($expression, "- \t\r\n");
                $bare = (string) preg_replace('/\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"/s', '""', $expression);
                $name = basename($file);
                $this->assertDoesNotMatchRegularExpression('/\bround\b|\bnumber_format\b|\bformat_number\b|\bformat_currency\b|\|\s*format\b|\bsum\b|\bmin\b|\bmax\b|\babs\b|\bfloor\b|\bceil\b/', $bare, $name . ': ' . trim($expression));
                $this->assertDoesNotMatchRegularExpression('/\s[+*\/%]\s|\s\-\s|\*\*|\/\//', $bare, $name . ' does arithmetic: ' . trim($expression));
            }
        }
    }
}
