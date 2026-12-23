<?php

/**
 * Held-out view-model test for plan omnisyn-panel-design-match, section 3 item 2: the bar segments (MAF first, weights
 * are the returned amounts, widths proportional and summing to 100.00), the money display, the static counter texts
 * and the chips with a count. The view model is built through its public `from()` with a decoded result; the display
 * of money, texts and chips is read from the rendered panel because the plan fixes the markup, not the property names.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance\PanelDesign;

require_once __DIR__ . '/PanelFixtures.php';

use OpenEMR\Modules\OmniSyn\Client\Dto\Advisory;
use OpenEMR\Modules\OmniSyn\Client\Dto\ClaimDetail;
use OpenEMR\Modules\OmniSyn\Client\Dto\ClaimResult;
use OpenEMR\Modules\OmniSyn\Client\Dto\Settlement;
use OpenEMR\Modules\OmniSyn\Web\PanelViewModel;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\PanelDom;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class PanelViewModelDesignTest extends TestCase
{
    /**
     * @param list<Advisory> $advisories
     */
    private static function claim(Settlement $settlement, ?ClaimDetail $detail = null, array $advisories = []): ClaimResult
    {
        return new ClaimResult('ADVISORY', [], 'SI-09', $settlement, '2026-12-15', 'p', 'CLM-1', 'validate', null, null, null, $advisories, [], [], $detail);
    }

    private static function detail(int|float|null $maf, int|float|null $gross = null): ClaimDetail
    {
        return new ClaimDetail($maf, $gross, null, null, null);
    }

    #[Test]
    public function mafIsTheFirstSegmentAndEveryWidthIsItsShareOfTheSumOfTheReturnedAmounts(): void
    {
        $view = PanelViewModel::from(self::claim(new Settlement(2000, 0, 361, 19, 0, 2380, 2380, 0), self::detail(1120, 3500)));
        $amounts = ['maf' => 1120, 'corp' => 2000, 'ip' => 361, 'medisave' => 19];

        $this->assertSame(array_keys($amounts), array_column($view->segments, 'key'));
        $hundredths = 0;
        foreach ($view->segments as $segment) {
            $this->assertMatchesRegularExpression('/^\d{1,3}\.\d{2}$/D', $segment['width']);
            $this->assertEqualsWithDelta($amounts[$segment['key']] / 3500 * 100, (float) $segment['width'], 0.0100001, $segment['key']);
            $hundredths += (int) round((float) $segment['width'] * 100);
        }
        $this->assertSame(10000, $hundredths);
    }

    #[Test]
    public function theBasisIsTheSumOfTheSegmentsNotTheGrossOrTheTotal(): void
    {
        // Gross 9999 and total 9999 are figures the API returned; the shares still come from the four amounts (sum 100).
        $view = PanelViewModel::from(self::claim(new Settlement(50, 0, 25, 0, 0, 9999, 9999, 0), self::detail(25, 9999)));

        $this->assertSame([['maf', '25.00'], ['corp', '50.00'], ['ip', '25.00']], array_map(static fn (array $s): array => [$s['key'], $s['width']], $view->segments));
    }

    /**
     * @return iterable<string, array{int|float|null, list<string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function mafProvider(): iterable
    {
        yield 'zero maf has no segment' => [0, ['corp']];
        yield 'null maf has no segment' => [null, ['corp']];
        yield 'maf above zero is first' => [0.5, ['maf', 'corp']];
    }

    /**
     * @param list<string> $keys
     */
    #[Test]
    #[DataProvider('mafProvider')]
    public function mafHasASegmentOnlyWhenAboveZero(int|float|null $maf, array $keys): void
    {
        $view = PanelViewModel::from(self::claim(new Settlement(100, 0, 0, 0, 0, 100, 100, 0), self::detail($maf, 100.5)));

        $this->assertSame($keys, array_column($view->segments, 'key'));
    }

    #[Test]
    public function aMafOnlyBillIsOneFullSegment(): void
    {
        $view = PanelViewModel::from(self::claim(new Settlement(0, 0, 0, 0, 0, 0, 0, 0), self::detail(500, 500)));

        $this->assertSame([['maf', '100.00']], array_map(static fn (array $s): array => [$s['key'], $s['width']], $view->segments));
    }

    #[Test]
    public function aRepeatingShareIsSharedByTheLargestRemainderAndSumsToExactly100(): void
    {
        $view = PanelViewModel::from(self::claim(new Settlement(1, 0, 1, 0, 0, 2, 2, 0), self::detail(1, 3)));
        $widths = array_column($view->segments, 'width');
        sort($widths);

        $this->assertSame(['33.33', '33.33', '33.34'], $widths);
    }

    #[Test]
    public function aTinyShareKeepsItsTrueWidthNoMinimumIsAddedByTheViewModel(): void
    {
        $view = PanelViewModel::from(self::claim(new Settlement(100000, 0, 0, 1, 0, 100001, 100001, 0)));

        $this->assertSame(['corp', 'medisave'], array_column($view->segments, 'key'));
        // Proportional: the engine's own bar widens small segments to 4%, the module does not.
        $this->assertEqualsWithDelta(1 / 100001 * 100, (float) $view->segments[1]['width'], 0.0100001);
    }

    #[Test]
    public function noAssessedAmountAboveZeroMeansNoSegments(): void
    {
        $view = PanelViewModel::from(self::claim(new Settlement(null, 0, 0, null, 0, null, 0, 0), self::detail(0, 0)));

        $this->assertSame([], $view->segments);
    }

    /**
     * @return iterable<string, array{int|float, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function groupingProvider(): iterable
    {
        yield '0' => [0, 'S$0'];
        yield '7' => [7, 'S$7'];
        yield '999' => [999, 'S$999'];
        yield '1000' => [1000, 'S$1,000'];
        yield '12345' => [12345, 'S$12,345'];
        yield '999999' => [999999, 'S$999,999'];
        yield '1000000' => [1000000, 'S$1,000,000'];
        yield '12.5' => [12.5, 'S$12.5'];
        yield '1234.56' => [1234.56, 'S$1,234.56'];
        yield '1234.5' => [1234.5, 'S$1,234.5'];
        yield '0.07' => [0.07, 'S$0.07'];
        yield '1000.125 is not rounded' => [1000.125, 'S$1,000.125'];
    }

    #[Test]
    #[DataProvider('groupingProvider')]
    public function theThousandsOfAnAmountAreGroupedAndItsDecimalsAreKeptExactly(int|float $value, string $expected): void
    {
        $body = PanelFixtures::s01(['settlement' => PanelFixtures::settlement(['medisave' => $value, 'total' => $value])]);
        $cells = PanelFixtures::rowCells(PanelFixtures::html($body), 'medisave');

        $this->assertNotNull($cells);
        $this->assertSame($expected, PanelDom::nodeText($cells[3]));
    }

    #[Test]
    public function theCounterTextsAndNamesAreTheStaticTableByPayerKind(): void
    {
        $html = PanelFixtures::html(PanelFixtures::s31());
        $expected = [
            'maf' => ['MAF assistance', 'Deduct before any payer'],
            'corp' => ['Employer plan', 'Submit with itemised bill'],
            'ip' => ['Shield plan', 'Submit balance + employer settlement letter'],
            'medisave' => ['MediSave', 'MediSave form (MCAF)'],
            'cash' => ['Patient cash', 'Collect at counter'],
        ];

        foreach ($expected as $key => [$name, $action]) {
            $cells = PanelFixtures::rowCells($html, $key);
            $this->assertNotNull($cells, $key);
            $this->assertStringStartsWith($name, PanelDom::nodeText($cells[1]), $key);
            $this->assertSame($action, PanelDom::nodeText($cells[2]), $key);
        }
        $subsidy = PanelFixtures::rowCells($html, 'subsidy');
        $this->assertNotNull($subsidy);
        $this->assertStringStartsWith('Government subsidy', PanelDom::nodeText($subsidy[1]));
    }

    #[Test]
    public function theCounterTextsDoNotDependOnTheAmounts(): void
    {
        $zero = PanelFixtures::rowCells(PanelFixtures::html(PanelFixtures::s01()), 'ip');
        $paid = PanelFixtures::rowCells(PanelFixtures::html(PanelFixtures::s01(['settlement' => PanelFixtures::settlement(['ip' => 900, 'total' => 900])])), 'ip');

        $this->assertNotNull($zero);
        $this->assertNotNull($paid);
        $this->assertSame('Submit balance + employer settlement letter', PanelDom::nodeText($zero[2]));
        $this->assertSame(PanelDom::nodeText($zero[2]), PanelDom::nodeText($paid[2]), 'workflow text is static, the engine does not confirm it');
    }

    #[Test]
    public function chipsAreDistinctCodesInFirstSeenOrderWithACountOnlyWhenRepeated(): void
    {
        $body = PanelFixtures::s01(['status' => 'ADVISORY', 'advisories' => [
            PanelFixtures::advisory('B', 'one'),
            PanelFixtures::advisory('', 'no code'),
            PanelFixtures::advisory('A', 'two'),
            PanelFixtures::advisory('B', 'three'),
        ]]);
        $html = PanelFixtures::html($body);
        $chips = PanelDom::byClass($html, 'omnisyn-chip');

        $this->assertCount(2, $chips, 'an advisory without a code makes no chip');
        $this->assertStringStartsWith('B', PanelDom::nodeText($chips[0]));
        $this->assertStringContainsString('x2', PanelDom::nodeText($chips[0]));
        $this->assertSame('A', PanelDom::nodeText($chips[1]));
        $this->assertCount(1, PanelDom::byClass($html, 'omnisyn-chip-count'), 'only the repeated code carries a count');
    }

    #[Test]
    public function theViewModelKeepsTheOneAdvisoryMessageRule(): void
    {
        $view = PanelViewModel::from(self::claim(new Settlement(1, 0, 0, 0, 0, 1, 1, 0), null, [
            new Advisory('A', 'First message', [], null),
            new Advisory('B', 'Second message', [], null),
        ]));

        $this->assertSame('First message', $view->message);
        $this->assertSame('ADVISORY', $view->status);
    }
}
