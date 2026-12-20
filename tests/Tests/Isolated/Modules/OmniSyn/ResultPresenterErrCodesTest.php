<?php

/**
 * Every OmniSyn error code in an answer is printed verbatim in the result panel, in every status.
 *
 * Covers plan docs/work/omnisyn-visible-err-codes/plan.md acceptance criteria 1 to 14. The panel HTML is
 * parsed and queried, not grepped, so a chip is an element with class omnisyn-err-code and an item code is an
 * element with class omnisyn-item-code.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use OpenEMR\Modules\OmniSyn\Web\ResultPresenter;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeHttpClient;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Fixtures;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\PresenterRig;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\TwigFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

#[Group('isolated')]
#[Group('omnisyn')]
final class ResultPresenterErrCodesTest extends TestCase
{
    private const STATUSES = ['CLEARED', 'ADVISORY', 'BLOCKED', 'REFERRED', 'STATUTORY_OVERRIDE', 'UNPRICED'];

    /**
     * @return list<DOMElement>
     */
    private static function find(DOMXPath $xp, string $query, ?DOMNode $context = null): array
    {
        $list = $xp->query($query, $context);
        if ($list === false) {
            throw new \InvalidArgumentException('bad xpath: ' . $query);
        }
        $out = [];
        foreach ($list as $node) {
            if ($node instanceof DOMElement) {
                $out[] = $node;
            }
        }
        return $out;
    }

    private static function xpath(string $html): DOMXPath
    {
        $doc = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        return new DOMXPath($doc);
    }

    private static function cls(string $name): string
    {
        return 'contains(concat(" ", normalize-space(@class), " "), " ' . $name . ' ")';
    }

    /**
     * @return list<string>
     */
    private static function chips(string $html): array
    {
        $out = [];
        foreach (self::find(self::xpath($html), '//*[' . self::cls('omnisyn-err-code') . ']') as $node) {
            $out[] = $node->textContent;
        }
        return $out;
    }

    /**
     * @return list<string>
     */
    private static function itemCodes(DOMXPath $xp, ?DOMNode $context = null): array
    {
        $out = [];
        $query = './/*[' . self::cls('omnisyn-item-code') . ']';
        foreach (self::find($xp, $context === null ? '//*[' . self::cls('omnisyn-item-code') . ']' : $query, $context) as $node) {
            $out[] = $node->textContent;
        }
        return $out;
    }

    /**
     * @param list<string> $codes
     * @param array<string, mixed> $extra
     * @return array{html: string, blocks: bool, needs_confirm: bool|null, outcome: object}
     */
    private function view(string $status, array $codes, array $extra = []): array
    {
        return PresenterRig::claim($this, $status, ['err_codes' => $codes] + $extra);
    }

    /**
     * @return array<string, mixed>
     */
    private static function advisory(string $code): array
    {
        return ['code' => $code, 'message' => 'Advisory message ' . $code, 'checklist' => [], 'recommendation' => 'Advisory rec', 'resolution' => 'ADVISORY'];
    }

    // ---- criterion 1

    #[Test]
    public function blockedShowsBothChipsInOrderInsideOneSummaryBeforeTheDialog(): void
    {
        $view = $this->view('BLOCKED', ['ERR-03', 'ERR-18'], [
            'blocking' => [Fixtures::clerkItem('ERR-03', 'R1', 'C1', 'BLOCK', 1)],
        ]);
        $xp = self::xpath($view['html']);

        $this->assertSame(['ERR-03', 'ERR-18'], self::chips($view['html']));
        $wrappers = self::find($xp, '//*[' . self::cls('omnisyn-err-codes') . ']');
        $this->assertCount(1, $wrappers);
        $wrapper = $wrappers[0];
        $this->assertSame('2', $wrapper->getAttribute('data-omnisyn-err-codes'));
        $this->assertCount(2, self::find($xp, './/*[' . self::cls('omnisyn-err-code') . ']', $wrapper));
        $this->assertStringContainsString('OmniSyn codes', $wrapper->textContent);

        $this->assertTrue($view['blocks']);
        $summary = strpos($view['html'], 'omnisyn-err-codes');
        $dialog = strpos($view['html'], 'omnisyn-blocking-dialog');
        $this->assertNotFalse($summary);
        $this->assertNotFalse($dialog);
        $this->assertLessThan($dialog, $summary, 'chips come before the dialog');
        $this->assertCount(1, self::find($xp, '//*[' . self::cls('omnisyn-blocking-dialog') . ']/preceding::*[' . self::cls('omnisyn-err-codes') . ']'));
    }

    // ---- criterion 2

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function everyStatusProvider(): iterable
    {
        yield 'REFERRED' => ['REFERRED', ['blocking' => [Fixtures::clerkItem('ERR-27', 'Ref reason', 'Ref rec', 'BLOCK', 1)]]];
        yield 'ADVISORY' => ['ADVISORY', ['advisories' => [self::advisory('ERR-33')]]];
        yield 'UNPRICED' => ['UNPRICED', ['unpriced' => ['scheme' => 'S', 'reason' => 'No tariff', 'missing_codes' => ['9Z'], 'fill_with' => 'gross_sgd']]];
        yield 'CLEARED' => ['CLEARED', []];
        yield 'STATUTORY_OVERRIDE' => ['STATUTORY_OVERRIDE', []];
        yield 'BLOCKED' => ['BLOCKED', []];
    }

    /**
     * @param array<string, mixed> $extra
     */
    #[Test]
    #[DataProvider('everyStatusProvider')]
    public function chipsAreShownForEveryStatus(string $status, array $extra): void
    {
        $view = $this->view($status, ['ERR-03', 'ERR-18'], $extra);

        $this->assertSame(['ERR-03', 'ERR-18'], self::chips($view['html']), $status);
        $this->assertSame($status === 'BLOCKED', $view['blocks']);
        $this->assertSame($status === 'ADVISORY', $view['needs_confirm']);
    }

    #[Test]
    public function clearedWithCodesKeepsTheOkBadgeAndShowsVisibleChips(): void
    {
        $view = $this->view('CLEARED', ['ERR-14']);
        $xp = self::xpath($view['html']);

        $this->assertStringContainsString('OmniSyn: OK', $view['html']);
        $this->assertSame(['ERR-14'], self::chips($view['html']));
        $this->assertFalse($view['blocks']);
        $this->assertFalse($view['needs_confirm']);
        $this->assertSame([], self::find($xp, '//*[@hidden or contains(@style, "display") or contains(@style, "visibility")]'), 'nothing is hidden');
        $this->assertSame([], self::find($xp, '//*[' . self::cls('omnisyn-err-code') . ']/ancestor-or-self::*[' . self::cls('collapse') . ' or ' . self::cls('d-none') . ' or ' . self::cls('collapsed') . ']'));
        $this->assertSame([], self::find($xp, '//details'));
    }

    // ---- criterion 3

    #[Test]
    public function noCodesMeansNoSummaryAndNoChip(): void
    {
        foreach (self::STATUSES as $status) {
            $view = $this->view($status, []);
            $this->assertStringNotContainsString('omnisyn-err-code', $view['html'], $status);
            $this->assertStringNotContainsString('data-omnisyn-err-codes', $view['html'], $status);
            $this->assertSame([], self::chips($view['html']));
        }
    }

    #[Test]
    public function aListOfOnlyEmptyStringsAlsoShowsNoSummary(): void
    {
        $view = $this->view('CLEARED', ['', '']);
        $this->assertStringNotContainsString('omnisyn-err-code', $view['html']);
    }

    // ---- criterion 4

    #[Test]
    public function exactDuplicatesAreShownOnceKeepingFirstOccurrenceOrder(): void
    {
        $view = $this->view('BLOCKED', ['ERR-14', 'ERR-14', 'ERR-03']);
        $this->assertSame(['ERR-14', 'ERR-03'], self::chips($view['html']));
        $wrapper = self::find(self::xpath($view['html']), '//*[' . self::cls('omnisyn-err-codes') . ']')[0] ?? null;
        $this->assertNotNull($wrapper);
        $this->assertSame('2', $wrapper->getAttribute('data-omnisyn-err-codes'), 'the count is the number of chips rendered');
    }

    #[Test]
    public function codesThatOnlyLookAlikeAreNotMerged(): void
    {
        $view = $this->view('CLEARED', ['10', '1e1', 'err-03', 'ERR-03', 'ERR-03 ', '0']);
        $this->assertSame(['10', '1e1', 'err-03', 'ERR-03', 'ERR-03 ', '0'], self::chips($view['html']));
    }

    // ---- criterion 5

    #[Test]
    public function codesAreVerbatimAndEmptyStringsYieldNoChip(): void
    {
        $in = ['ERR-01', '', 'IDEMPOTENCY_KEY_REUSED', 'x-9', 'ERR-001'];
        $view = $this->view('CLEARED', $in);

        $this->assertSame(['ERR-01', 'IDEMPOTENCY_KEY_REUSED', 'x-9', 'ERR-001'], self::chips($view['html']));
        $nodes = self::find(self::xpath($view['html']), '//*[' . self::cls('omnisyn-err-code') . ']');
        $this->assertCount(4, $nodes);
        foreach ($nodes as $node) {
            $this->assertSame($node->textContent, $node->getAttribute('data-omnisyn-err-code'), 'attribute holds the same code');
        }
        $this->assertSame('4', self::find(self::xpath($view['html']), '//*[' . self::cls('omnisyn-err-codes') . ']')[0]->getAttribute('data-omnisyn-err-codes'));
    }

    // ---- criterion 6

    #[Test]
    public function aCodeWithMarkupIsEscapedInTextAndAttribute(): void
    {
        $code = 'ERR-<b>"&';
        $view = $this->view('CLEARED', [$code]);
        $html = $view['html'];

        $this->assertStringContainsString('&lt;b&gt;', $html);
        $this->assertStringNotContainsString('<b>', $html);
        $this->assertStringNotContainsString('ERR-<b>', $html);
        $xp = self::xpath($html);
        $this->assertSame([], self::find($xp, '//b'), 'no element created by the code');
        $this->assertSame([$code], self::chips($html), 'parsed text equals the raw code');
        $chip = self::find($xp, '//*[' . self::cls('omnisyn-err-code') . ']')[0] ?? null;
        $this->assertNotNull($chip);
        $this->assertSame($code, $chip->getAttribute('data-omnisyn-err-code'), 'attribute decodes to the raw code');
        $this->assertStringNotContainsString('data-omnisyn-err-code="ERR-<b>', $html);
        $this->assertStringNotContainsString('"&"', $html);
    }

    #[Test]
    public function itemCodesWithMarkupAreEscapedInEveryPlace(): void
    {
        $code = 'err_x<b>"&';
        $blocking = [Fixtures::clerkItem($code, 'Reason', 'Rec', 'BLOCK', 1)];
        $cases = [
            'blocked dialog' => $this->view('BLOCKED', [], ['blocking' => $blocking]),
            'referred' => $this->view('REFERRED', [], ['blocking' => $blocking]),
            'correction' => $this->view('CLEARED', [], ['corrections' => $blocking]),
            'advisory' => $this->view('ADVISORY', [], ['advisories' => [self::advisory($code)]]),
        ];
        foreach ($cases as $where => $view) {
            $html = $view['html'];
            $this->assertStringNotContainsString('<b>', $html, $where);
            $this->assertStringContainsString('&lt;b&gt;', $html, $where);
            $xp = self::xpath($html);
            $this->assertSame([], self::find($xp, '//b'), $where);
            $this->assertSame([$code], self::itemCodes($xp), $where);
            $span = self::find($xp, '//*[' . self::cls('omnisyn-item-code') . ']')[0] ?? null;
            $this->assertNotNull($span);
            $this->assertSame($code, $span->getAttribute('data-omnisyn-item-code'), $where);
        }
    }

    // ---- criterion 7

    #[Test]
    public function eachBlockedItemShowsItsCodeInsideItsOwnRowInReturnedOrder(): void
    {
        $items = [
            Fixtures::clerkItem('ERR-14', 'Reason CCC', 'Recommendation CCC', 'BLOCK', 3),
            Fixtures::clerkItem('ERR-03', 'Reason AAA', 'Recommendation AAA', 'BLOCK', 1),
            Fixtures::clerkItem('E42', 'Reason BBB', 'Recommendation BBB', 'BLOCK', 2),
        ];
        $view = $this->view('BLOCKED', ['ERR-14', 'ERR-03', 'E42'], ['blocking' => $items]);
        $xp = self::xpath($view['html']);

        $rows = self::find($xp, '//li[' . self::cls('omnisyn-blocking-item') . ']');
        $this->assertCount(3, $rows);
        $expected = [['ERR-14', 'CCC', '3'], ['ERR-03', 'AAA', '1'], ['E42', 'BBB', '2']];
        foreach ($rows as $i => $row) {
            [$code, $tag, $priority] = $expected[$i];
            $this->assertSame([$code], self::itemCodes($xp, $row), 'row ' . $i);
            $text = (string) preg_replace('/\s+/', ' ', $row->textContent);
            $this->assertStringContainsString('Reason ' . $tag, $text);
            $this->assertStringContainsString('Recommendation ' . $tag, $text);
            $this->assertStringContainsString('Rule', $text, 'category');
            $this->assertStringContainsString('Priority ' . $priority, $text);
        }
        $this->assertTrue($view['blocks']);
    }

    // ---- criterion 8

    #[Test]
    public function referredItemsCorrectionsAndAdvisoriesEachCarryTheirOwnCode(): void
    {
        $view = $this->view('REFERRED', ['ERR-27'], [
            'blocking' => [
                Fixtures::clerkItem('ERR-27', 'Ref A', 'Rec A', 'BLOCK', 1),
                Fixtures::clerkItem('ERR-28', 'Ref B', 'Rec B', 'BLOCK', 2),
            ],
            'corrections' => [
                Fixtures::clerkItem('ERR-01', 'Corr A', 'Corr rec A', 'AUTOFIX', 1),
                Fixtures::clerkItem('ERR-17', 'Corr B', 'Corr rec B', 'AUTOFIX', 1),
            ],
            'advisories' => [self::advisory('ERR-33'), self::advisory('ERR-34')],
        ]);
        $xp = self::xpath($view['html']);

        $blocking = self::find($xp, '//li[' . self::cls('omnisyn-blocking-item') . ']');
        $this->assertCount(2, $blocking);
        $this->assertSame(['ERR-27'], self::itemCodes($xp, $blocking[0]));
        $this->assertSame(['ERR-28'], self::itemCodes($xp, $blocking[1]));

        $corrections = self::find($xp, '//li[' . self::cls('omnisyn-correction') . ']');
        $this->assertCount(2, $corrections);
        $this->assertSame(['ERR-01'], self::itemCodes($xp, $corrections[0]));
        $this->assertSame(['ERR-17'], self::itemCodes($xp, $corrections[1]));

        $advisories = self::find($xp, '//*[' . self::cls('omnisyn-advisory') . ']');
        $withCode = [];
        foreach ($advisories as $advisory) {
            $codes = self::itemCodes($xp, $advisory);
            if ($codes !== []) {
                $withCode[] = $codes;
            }
        }
        $this->assertSame([['ERR-33'], ['ERR-34']], $withCode);

        $this->assertSame(['ERR-27'], self::chips($view['html']), 'chips are separate from item codes');
        $this->assertFalse($view['blocks']);
    }

    #[Test]
    public function anItemWithAnEmptyCodeHasNoItemCodeElement(): void
    {
        $empty = [Fixtures::clerkItem('', 'Empty code reason', 'Empty code rec', 'BLOCK', 1)];
        $views = [
            'blocked' => $this->view('BLOCKED', [], ['blocking' => $empty]),
            'referred' => $this->view('REFERRED', [], ['blocking' => $empty]),
            'correction' => $this->view('CLEARED', [], ['corrections' => $empty]),
            'advisory' => $this->view('ADVISORY', [], ['advisories' => [self::advisory('')]]),
        ];
        foreach ($views as $where => $view) {
            $this->assertSame([], self::itemCodes(self::xpath($view['html'])), $where);
            $this->assertStringNotContainsString('omnisyn-item-code', $view['html'], $where);
        }
        $this->assertStringContainsString('Empty code reason', $views['blocked']['html']);
    }

    #[Test]
    public function aReferredItemWithAnEmptyCodeRendersNoMetaDiv(): void
    {
        $view = $this->view('REFERRED', [], ['blocking' => [Fixtures::clerkItem('', 'Empty ref reason', 'Empty ref rec', 'BLOCK', 1)]]);
        $xp = self::xpath($view['html']);

        $this->assertCount(1, self::find($xp, '//*[' . self::cls('omnisyn-referred-items') . ']'));
        $this->assertCount(1, self::find($xp, '//*[' . self::cls('omnisyn-referred-items') . ']//li[' . self::cls('omnisyn-blocking-item') . ']'));
        $this->assertSame([], self::find($xp, '//*[' . self::cls('omnisyn-item-meta') . ']'));
        $this->assertStringNotContainsString('omnisyn-item-meta', $view['html']);
        $this->assertStringContainsString('Empty ref reason', $view['html']);
    }

    #[Test]
    public function aReferredItemWithACodeRendersOneMetaDivHoldingOnlyTheCode(): void
    {
        $view = $this->view('REFERRED', [], ['blocking' => [Fixtures::clerkItem('ERR-27', 'R', 'C', 'BLOCK', 1)]]);
        $xp = self::xpath($view['html']);

        $metas = self::find($xp, '//*[' . self::cls('omnisyn-referred-items') . ']//*[' . self::cls('omnisyn-item-meta') . ']');
        $this->assertCount(1, $metas);
        $this->assertSame('ERR-27', trim($metas[0]->textContent));
        $this->assertSame(['ERR-27'], self::itemCodes($xp, $metas[0]));
    }

    #[Test]
    public function aCodeOfStringZeroIsShownInEveryPlaceAndInTheChips(): void
    {
        $item = [Fixtures::clerkItem('0', 'Zero reason', 'Zero rec', 'BLOCK', 1)];
        $cases = [
            'blocked dialog' => $this->view('BLOCKED', ['0'], ['blocking' => $item]),
            'referred' => $this->view('REFERRED', ['0'], ['blocking' => $item]),
            'correction' => $this->view('CLEARED', ['0'], ['corrections' => $item]),
            'advisory' => $this->view('ADVISORY', ['0'], ['advisories' => [self::advisory('0')]]),
        ];
        foreach ($cases as $where => $view) {
            $xp = self::xpath($view['html']);
            $this->assertSame(['0'], self::itemCodes($xp), $where);
            $span = self::find($xp, '//*[' . self::cls('omnisyn-item-code') . ']')[0] ?? null;
            $this->assertNotNull($span, $where);
            $this->assertSame('0', $span->getAttribute('data-omnisyn-item-code'), $where);
            $this->assertSame(['0'], self::chips($view['html']), $where . ' chips');
        }
        $this->assertSame([], self::find(self::xpath($cases['referred']['html']), '//*[' . self::cls('omnisyn-item-meta') . '][not(.//*[' . self::cls('omnisyn-item-code') . '])]'));
    }

    #[Test]
    public function aWhitespaceOnlyCodeIsTreatedAsNonEmptyAndShownVerbatim(): void
    {
        // Current product behaviour, asserted as-is: the presenter filters only the empty string and the
        // templates test "is not empty" (true only for ''), so a whitespace-only code is not trimmed or dropped.
        $code = '   ';
        $item = [Fixtures::clerkItem($code, 'Blank reason', 'Blank rec', 'BLOCK', 1)];
        $cases = [
            'blocked dialog' => $this->view('BLOCKED', [$code], ['blocking' => $item]),
            'referred' => $this->view('REFERRED', [$code], ['blocking' => $item]),
            'correction' => $this->view('CLEARED', [$code], ['corrections' => $item]),
            'advisory' => $this->view('ADVISORY', [$code], ['advisories' => [self::advisory($code)]]),
        ];
        foreach ($cases as $where => $view) {
            $xp = self::xpath($view['html']);
            $this->assertSame([$code], self::itemCodes($xp), $where);
            $this->assertSame([$code], self::chips($view['html']), $where . ' chips');
            $span = self::find($xp, '//*[' . self::cls('omnisyn-item-code') . ']')[0] ?? null;
            $this->assertNotNull($span, $where);
            $this->assertSame($code, $span->getAttribute('data-omnisyn-item-code'), $where);
        }
    }

    #[Test]
    public function theSameCodeInTheSummaryAndOnItsRowIsShownInBoth(): void
    {
        $view = $this->view('BLOCKED', ['ERR-03'], ['blocking' => [Fixtures::clerkItem('ERR-03', 'R', 'C', 'BLOCK', 1)]]);
        $this->assertSame(['ERR-03'], self::chips($view['html']));
        $this->assertSame(['ERR-03'], self::itemCodes(self::xpath($view['html'])));
    }

    #[Test]
    public function itemCodesAreNotDeduplicated(): void
    {
        $view = $this->view('BLOCKED', ['ERR-03'], ['blocking' => [
            Fixtures::clerkItem('ERR-03', 'R1', 'C1', 'BLOCK', 1),
            Fixtures::clerkItem('ERR-03', 'R2', 'C2', 'BLOCK', 2),
        ]]);
        $this->assertSame(['ERR-03', 'ERR-03'], self::itemCodes(self::xpath($view['html'])));
    }

    // ---- criterion 9

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function equivalenceProvider(): iterable
    {
        $item = static fn (string $c, string $n): array => Fixtures::clerkItem($c, 'Reason ' . $n, 'Rec ' . $n, 'BLOCK', 2);
        $task = ['task_id' => '9', 'task_ref' => 'T-9', 'task_type' => 'MEDICAL_OFFICER', 'state' => 'PENDING', 'reason' => 'Task reason', 'recommendation' => 'Task rec'];
        yield 'blocked' => ['BLOCKED', ['err_codes' => ['ERR-03', 'ERR-18'], 'blocking' => [$item('ERR-03', 'A'), $item('ERR-18', 'B')], 'corrections' => [$item('ERR-01', 'C')]]];
        yield 'referred' => ['REFERRED', ['err_codes' => ['ERR-27'], 'blocking' => [$item('ERR-27', 'A')], 'hitl_task' => $task]];
        yield 'advisory' => ['ADVISORY', ['err_codes' => ['ERR-33'], 'advisories' => [['code' => 'ERR-33', 'message' => 'Adv msg', 'checklist' => ['one', 'two'], 'recommendation' => 'Adv rec', 'resolution' => 'ADVISORY']]]];
        yield 'unpriced' => ['UNPRICED', ['err_codes' => ['X1'], 'unpriced' => ['scheme' => 'S', 'reason' => 'No tariff', 'missing_codes' => ['9Z', '8Y'], 'fill_with' => 'gross_sgd']]];
        yield 'cleared with null settlement field' => ['CLEARED', ['err_codes' => ['ERR-14'], 'settlement' => ['corp' => null, 'subsidy' => 0, 'ip' => null, 'medisave' => 0, 'cash' => 1.5, 'total' => 1.5, 'known_total_sgd' => null, 'prevented_leakage_sgd' => 0]]];
        yield 'cleared plain' => ['CLEARED', []];
        yield 'empty code item' => ['BLOCKED', ['blocking' => [$item('', 'E')]]];
    }

    /**
     * Renders the same outcome with the templates as they were before the change (kept in fixtures/baseline) and
     * with the current ones, removes the new elements from the current output, and compares the rest.
     *
     * @param array<string, mixed> $extra
     */
    #[Test]
    #[DataProvider('equivalenceProvider')]
    public function everythingExceptTheNewElementsIsUnchanged(string $status, array $extra): void
    {
        $h = PresenterRig::harness($this);
        $view = PresenterRig::present($h, FakeHttpClient::json(200, Fixtures::claim($status, $extra)));
        $outcome = $view['outcome'];
        $this->assertInstanceOf(\OpenEMR\Modules\OmniSyn\Client\Dto\CheckOutcome::class, $outcome);

        $baseline = (new ResultPresenter(self::baselineTwig()))->present($outcome, ['A note']);
        $current = (new ResultPresenter(TwigFactory::create()))->present($outcome, ['A note']);

        $this->assertSame($baseline->blocks, $current->blocks);
        $this->assertSame($baseline->needsConfirm, $current->needsConfirm);
        $this->assertSame(
            self::normalise($baseline->html, false),
            self::normalise($current->html, true),
            'only the code elements may differ',
        );
    }

    private static function baselineTwig(): Environment
    {
        $shared = TwigFactory::create();
        $dir = __DIR__ . '/fixtures/baseline';
        $env = new Environment(new FilesystemLoader([$dir, TwigFactory::templatesDir()]), ['autoescape' => false]);
        foreach ($shared->getExtensions() as $extension) {
            if (!$env->hasExtension($extension::class)) {
                $env->addExtension($extension);
            }
        }
        return $env;
    }

    /**
     * A tampered copy of the current panel must NOT normalise to the baseline, so the normaliser cannot be hiding
     * differences: extra text in a referred item-meta, a stray item-code in the summary area, and an extra
     * element in the dialog meta line are each still visible after stripping.
     */
    #[Test]
    public function theNormaliserDoesNotHideOtherDifferences(): void
    {
        $item = Fixtures::clerkItem('ERR-27', 'Reason', 'Rec', 'BLOCK', 1);
        $h = PresenterRig::harness($this);
        $view = PresenterRig::present($h, FakeHttpClient::json(200, Fixtures::claim('REFERRED', ['err_codes' => ['ERR-27'], 'blocking' => [$item]])));
        $outcome = $view['outcome'];
        $this->assertInstanceOf(\OpenEMR\Modules\OmniSyn\Client\Dto\CheckOutcome::class, $outcome);
        $baseline = self::normalise((new ResultPresenter(self::baselineTwig()))->present($outcome, ['A note'])->html, false);
        $current = (new ResultPresenter(TwigFactory::create()))->present($outcome, ['A note'])->html;

        $this->assertSame($baseline, self::normalise($current, true), 'untampered output matches');
        $this->assertNotSame(self::normalise($current, false), $baseline, 'the new elements are real differences before stripping');

        $tampered = [
            'text in item-meta' => str_replace('</span></div>', '</span> extra</div>', $current),
            'extra element in item-meta' => str_replace('</span></div>', '</span><em>x</em></div>', $current),
            'changed reason text' => str_replace('Reason', 'Reasonx', $current),
            'extra item-code elsewhere' => str_replace('<ul>', '<span class="omnisyn-item-code">STRAY</span><ul>', $current),
            'unlisted class added to the panel' => str_replace('p-2 omnisyn-result', 'p-2 shadow omnisyn-result', $current),
            'second item-meta with text' => str_replace('</li>', '<div class="omnisyn-item-meta small">junk</div></li>', $current),
        ];
        foreach ($tampered as $what => $html) {
            $this->assertNotSame($current, $html, $what . ' tamper applied');
            $this->assertNotSame($baseline, self::normalise($html, true), $what);
        }
    }

    /**
     * Structure-and-text view of the panel with whitespace collapsed. With $stripNew, only the known additions are
     * removed: the top-level err-code summary block, the item-code spans in corrections and advisories, the
     * item-meta div under referred rows when it holds nothing but one item-code span, and the item-code span
     * wrapper in the blocking dialog meta line (the code text stays, as it was a bare text node before). Anything
     * else that differs is left in place so the comparison fails on it.
     */
    private static function normalise(string $html, bool $stripNew): string
    {
        $xp = self::xpath($html);
        if ($stripNew) {
            foreach (self::find($xp, '//*[' . self::cls('omnisyn-panel') . ']/*[' . self::cls('omnisyn-err-codes') . ']') as $node) {
                $node->parentNode?->removeChild($node);
            }
            foreach (self::find($xp, '//*[' . self::cls('omnisyn-referred-items') . ']//li/*[' . self::cls('omnisyn-item-meta') . ']') as $node) {
                if (self::holdsOnlyOneItemCode($node)) {
                    $node->parentNode?->removeChild($node);
                }
            }
            foreach (self::find($xp, '//*[' . self::cls('omnisyn-correction') . ']/*[' . self::cls('omnisyn-item-code') . '] | //*[' . self::cls('omnisyn-advisory') . ']/*[' . self::cls('omnisyn-item-code') . ']') as $node) {
                $node->parentNode?->removeChild($node);
            }
            // The dialog meta line used to print the bare code as text; unwrap it so the text matches.
            foreach (self::find($xp, '//*[' . self::cls('omnisyn-blocking-dialog') . ']//*[' . self::cls('omnisyn-item-meta') . ']/*[' . self::cls('omnisyn-item-code') . ']') as $node) {
                $node->parentNode?->replaceChild($xp->document->createTextNode($node->textContent), $node);
            }
        }
        self::undoStylingClasses($xp);
        $body = $xp->document->getElementsByTagName('body')->item(0);
        $out = $xp->document->saveHTML($body) ?: '';
        $out = (string) preg_replace('/>\s+</', '><', $out);
        $out = (string) preg_replace('/\s+/', ' ', $out);
        $out = (string) preg_replace('/\s*(<\/?[a-z0-9]+[^>]*>)\s*/i', '$1', $out);
        return trim($out);
    }

    /**
     * Applied to both sides (the badge template is not part of the recorded baseline, so it carries the new classes there too). Removes exactly the Bootstrap styling additions of plan omnisyn-form-styling so the comparison with the
     * recorded pre-change templates still proves that nothing else moved. Listed, and nothing else: the panel
     * utility classes, btn-sm on the Go back and Continue buttons, the alert classes on the corrections block, and the
     * confirm checkbox moving from a wrapping label to a form-check wrapper with a separate for/id label.
     */
    private static function undoStylingClasses(DOMXPath $xp): void
    {
        $drop = static function (DOMElement $node, array $tokens): void {
            $kept = array_filter(
                preg_split('/\s+/', trim($node->getAttribute('class')), -1, PREG_SPLIT_NO_EMPTY) ?: [],
                static fn (string $t): bool => !in_array($t, $tokens, true),
            );
            $node->setAttribute('class', implode(' ', $kept));
        };
        foreach (self::find($xp, '//*[' . self::cls('omnisyn-panel') . ']') as $node) {
            $drop($node, ['border', 'rounded', 'p-2']);
        }
        foreach (self::find($xp, '//button[' . self::cls('omnisyn-go-back') . ' or ' . self::cls('omnisyn-continue') . ']') as $node) {
            $drop($node, ['btn-sm']);
        }
        foreach (self::find($xp, '//*[' . self::cls('omnisyn-corrections') . ']') as $node) {
            $drop($node, ['alert', 'alert-secondary', 'p-2']);
        }
        foreach (self::find($xp, '//div[' . self::cls('omnisyn-confirm-label') . ' and ' . self::cls('form-check') . ']') as $wrapper) {
            $boxes = self::find($xp, './input[' . self::cls('form-check-input') . ']', $wrapper);
            $labels = self::find($xp, './label[' . self::cls('form-check-label') . ']', $wrapper);
            \PHPUnit\Framework\Assert::assertCount(1, $boxes, 'the confirm wrapper holds exactly one form-check-input checkbox');
            \PHPUnit\Framework\Assert::assertCount(1, $labels, 'the confirm wrapper holds exactly one form-check-label');
            \PHPUnit\Framework\Assert::assertSame('omnisyn-confirm-box', $boxes[0]->getAttribute('id'), 'the checkbox id');
            \PHPUnit\Framework\Assert::assertSame('omnisyn-confirm-box', $labels[0]->getAttribute('for'), 'the label points at the checkbox');
            $box = $boxes[0];
            $box->removeAttribute('id');
            $drop($box, ['form-check-input']);
            $label = $xp->document->createElement('label');
            $label->setAttribute('class', 'omnisyn-confirm-label');
            $label->appendChild($box);
            $label->appendChild($xp->document->createTextNode(' ' . $labels[0]->textContent));
            $wrapper->parentNode?->replaceChild($label, $wrapper);
        }
    }

    /**
     * True when the element's only content is a single item-code span (whitespace around it allowed).
     */
    private static function holdsOnlyOneItemCode(DOMElement $meta): bool
    {
        $spans = 0;
        foreach ($meta->childNodes as $child) {
            if ($child instanceof DOMElement) {
                if ($child->tagName !== 'span' || !preg_match('/(^|\s)omnisyn-item-code(\s|$)/', $child->getAttribute('class'))) {
                    return false;
                }
                $spans++;
            } elseif (trim($child->textContent) !== '') {
                return false;
            }
        }
        return $spans === 1;
    }

    // ---- criterion 10

    /**
     * @return iterable<string, array{string, list<string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function blockingInvariantProvider(): iterable
    {
        $lists = ['none' => [], 'plain' => ['ERR-03'], 'says BLOCKED' => ['BLOCKED'], 'ERR- prefix' => ['ERR-', 'ERR-99'], 'many' => ['ERR-01', 'BLOCKED', 'ERR-01']];
        foreach (self::STATUSES as $status) {
            foreach ($lists as $name => $codes) {
                yield $status . ' / ' . $name => [$status, $codes];
            }
        }
    }

    /**
     * @param list<string> $codes
     */
    #[Test]
    #[DataProvider('blockingInvariantProvider')]
    public function blockingFollowsStatusAloneNeverTheCodes(string $status, array $codes): void
    {
        $view = $this->view($status, $codes);
        $this->assertSame($status === 'BLOCKED', $view['blocks']);
        $this->assertSame($status === 'ADVISORY', $view['needs_confirm']);
        $this->assertSame(array_values(array_unique(array_filter($codes, static fn (string $c): bool => $c !== ''))), self::chips($view['html']));
    }

    // ---- criterion 11, 12

    #[Test]
    public function skippedAndLocalBadgesShowNoCodeElements(): void
    {
        $h = PresenterRig::harness($this);
        $view = PresenterRig::present($h, FakeHttpClient::json(500, ['err_codes' => ['ERR-03']]));
        $this->assertStringNotContainsString('omnisyn-err-code', $view['html']);
        $this->assertStringNotContainsString('omnisyn-item-code', $view['html']);
        $this->assertFalse($view['blocks']);

        $presenter = new ResultPresenter(TwigFactory::create());
        foreach ([ResultPresenter::STATE_UNAVAILABLE, ResultPresenter::STATE_RESIDENCY, ResultPresenter::STATE_SETUP, ResultPresenter::STATE_DISABLED] as $state) {
            $html = $presenter->local($state)->html;
            $this->assertStringNotContainsString('omnisyn-err-code', $html, $state);
            $this->assertStringNotContainsString('omnisyn-item-code', $html, $state);
        }
    }

    #[Test]
    public function badgeAndTasksTemplatesAreUnchangedFromTheirRecordedSource(): void
    {
        $dir = TwigFactory::templatesDir() . '/omnisyn';
        foreach (['badge.html.twig', 'tasks.html.twig'] as $file) {
            $source = (string) file_get_contents($dir . '/' . $file);
            $this->assertStringNotContainsString('err-code', $source, $file);
            $this->assertStringNotContainsString('item-code', $source, $file);
        }
    }

    // ---- criterion 13

    #[Test]
    public function newLabelsAreTranslatedAndEveryDynamicValueIsEscaped(): void
    {
        $dir = TwigFactory::templatesDir() . '/omnisyn';
        $panel = (string) file_get_contents($dir . '/result_panel.html.twig');
        $this->assertMatchesRegularExpression("/\\{\\{\\s*'OmniSyn codes'\\|xlt\\s*\\}\\}/", $panel);

        foreach (['result_panel.html.twig', 'blocking_dialog.html.twig'] as $file) {
            $source = (string) preg_replace('/\{#.*?#\}/s', '', (string) file_get_contents($dir . '/' . $file));
            preg_match_all('/\{\{(.*?)\}\}/s', $source, $m);
            foreach ($m[1] as $expr) {
                if (!preg_match('/\b(code|errCodes)\b/', $expr)) {
                    continue;
                }
                $this->assertMatchesRegularExpression('/\|\s*(text|attr)\b/', $expr, $file . ': ' . trim($expr));
            }
        }
    }

    // ---- criterion 14

    #[Test]
    public function theStylesheetStylesTheCodeElementsAndNeverHidesThem(): void
    {
        $css = (string) file_get_contents(dirname(TwigFactory::templatesDir()) . '/public/css/omnisyn.css');
        $css = (string) preg_replace('~/\*.*?\*/~s', '', $css);
        $this->assertStringContainsString('.omnisyn-err-code', $css);
        $this->assertStringContainsString('.omnisyn-item-code', $css);

        preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER);
        $styled = [];
        foreach ($rules as $rule) {
            foreach (['omnisyn-err-codes', 'omnisyn-err-code', 'omnisyn-item-code'] as $name) {
                if (preg_match('/\.' . $name . '(?![\w-])/', $rule[1])) {
                    $styled[$name] = true;
                    $this->assertDoesNotMatchRegularExpression('/display\s*:\s*none|visibility\s*:\s*hidden/i', $rule[2], $name);
                }
            }
        }
        $this->assertSame(['omnisyn-err-codes', 'omnisyn-err-code', 'omnisyn-item-code'], array_keys($styled));
    }

    #[Test]
    public function noScriptDependsOnTheMetaLineTextNode(): void
    {
        $js = dirname(TwigFactory::templatesDir()) . '/public/js';
        $hits = [];
        if (is_dir($js)) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($js, \FilesystemIterator::SKIP_DOTS)) as $f) {
                if ($f instanceof \SplFileInfo && $f->isFile() && str_contains((string) file_get_contents($f->getPathname()), 'omnisyn-item-meta')) {
                    $hits[] = $f->getPathname();
                }
            }
        }
        $this->assertSame([], $hits);
    }
}
