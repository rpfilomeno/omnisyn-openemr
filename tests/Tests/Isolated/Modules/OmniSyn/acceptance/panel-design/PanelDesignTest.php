<?php

/**
 * Held-out acceptance test for plan omnisyn-panel-design-match, criteria 1 to 6, 8 to 11, 13, 14 and 16: the result
 * panel is rendered with the real decoder, ResultPresenter and Twig from fixture bodies, then parsed and queried.
 * Every expected value is derived from the plan's markup contract and the fixture's own numbers.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance\PanelDesign;

require_once __DIR__ . '/PanelFixtures.php';

use DOMElement;
use OpenEMR\Modules\OmniSyn\Web\PanelContext;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\PanelDom;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class PanelDesignTest extends TestCase
{
    // ---- criterion 1

    #[Test]
    public function theTitleIsSettlementInstructionAndTheSiIdFromTheFixtureWithoutAnyName(): void
    {
        $body = PanelFixtures::s31();
        $text = PanelDom::text(PanelFixtures::html($body));

        $this->assertIsString($body['si_template']);
        $this->assertSame('SI-09', $body['si_template']);
        $this->assertStringContainsString('Settlement instruction ' . $body['si_template'], $text);
        $this->assertStringNotContainsString('Oncology multi-bucket', $text);
        $this->assertStringNotContainsString('multi-bucket', $text);
    }

    #[Test]
    public function theTitleFollowsTheTemplateOfEachResponse(): void
    {
        $text = PanelDom::text(PanelFixtures::html(PanelFixtures::s01()));

        $this->assertStringContainsString('Settlement instruction SI-01', $text);
        $this->assertStringNotContainsString('SI-09', $text);
    }

    // ---- criterion 2

    #[Test]
    public function theTableHeadersAreStepPayerWhatTheCounterDoesAmount(): void
    {
        $html = PanelFixtures::html(PanelFixtures::s31());
        $heads = array_map(
            static fn (DOMElement $e): string => strtolower(PanelDom::nodeText($e)),
            PanelDom::find(PanelDom::xpath($html), '//table[' . PanelDom::cls('omnisyn-settlement') . ']//thead//th'),
        );

        $this->assertSame(['step', 'payer', 'what the counter does', 'amount'], $heads);
    }

    // ---- criterion 3

    #[Test]
    public function theRowsAreMafThenThePayersInOrderWithStepsOneToSixAndTheClassOfTheirKey(): void
    {
        $html = PanelFixtures::html(PanelFixtures::s31());
        $steps = PanelFixtures::steps($html);

        $this->assertSame(['maf', 'corp', 'subsidy', 'ip', 'medisave', 'cash'], array_column($steps, 'key'));
        $this->assertSame(['1', '2', '3', '4', '5', '6'], array_column($steps, 'text'));
        $names = ['maf' => 'MAF assistance', 'corp' => 'Employer plan', 'subsidy' => 'Government subsidy', 'ip' => 'Shield plan', 'medisave' => 'MediSave', 'cash' => 'Patient cash'];
        $rows = PanelDom::find(PanelDom::xpath($html), '//table[' . PanelDom::cls('omnisyn-settlement') . ']//tr[' . PanelDom::cls('omnisyn-payer-row') . ']');
        $this->assertCount(6, $rows, 'one body row per displayed payer');
        foreach (array_keys($names) as $i => $key) {
            $cells = PanelFixtures::rowCells($html, $key);
            $this->assertNotNull($cells, $key);
            $this->assertCount(4, $cells, $key);
            $this->assertStringStartsWith($names[$key], PanelDom::nodeText($cells[1]), $key);
            $this->assertSame($steps[$i]['text'], PanelDom::nodeText($cells[0]), $key . ': the first cell holds the step circle');
        }
    }

    #[Test]
    public function withoutDetailThereIsNoMafRowAndTheNumberingStartsAtOneOnTheEmployerRow(): void
    {
        $html = PanelFixtures::html(PanelFixtures::s01());
        $steps = PanelFixtures::steps($html);

        $this->assertSame(['corp', 'subsidy', 'ip', 'medisave', 'cash'], array_column($steps, 'key'));
        $this->assertSame(['1', '2', '3', '4', '5'], array_column($steps, 'text'));
        $this->assertNull(PanelFixtures::rowCells($html, 'maf'));
        $this->assertStringNotContainsString('MAF assistance', PanelDom::text($html));
    }

    #[Test]
    public function aMafOfZeroOrNullAddsNoMafRowEvenWithAGross(): void
    {
        foreach ([0, null] as $maf) {
            $body = PanelFixtures::s31(['detail' => ['maf_applied_sgd' => $maf, 'gross_before_maf' => 2380]]);
            $html = PanelFixtures::html($body);

            $this->assertNull(PanelFixtures::rowCells($html, 'maf'), 'maf ' . var_export($maf, true));
            $this->assertSame(['1', '2', '3', '4', '5'], array_column(PanelFixtures::steps($html), 'text'));
            $this->assertMatchesRegularExpression('/Bill\s*S\$\s*2,380(?![.\d])/', PanelDom::text($html));
        }
    }

    // ---- criterion 4

    #[Test]
    public function theAmountCellsCarryTheCurrencyGroupedDigitsAndTheClassOfTheirKey(): void
    {
        $html = PanelFixtures::html(PanelFixtures::s31());
        $expected = ['maf' => 'S$1,120', 'corp' => 'S$2,000', 'subsidy' => 'S$0', 'ip' => 'S$361', 'medisave' => 'S$19', 'cash' => 'S$0'];

        foreach ($expected as $key => $amount) {
            $cells = PanelFixtures::rowCells($html, $key);
            $this->assertNotNull($cells, $key);
            $this->assertSame($amount, PanelDom::nodeText($cells[3]), $key);
            $classes = preg_split('/\s+/', $cells[3]->getAttribute('class')) ?: [];
            $this->assertContains('omnisyn-amount', $classes, $key);
            $this->assertContains('omnisyn-amount--' . $key, $classes, $key);
        }
    }

    #[Test]
    public function aNullBucketReadsNotAssessedOnceAndNeverZero(): void
    {
        $body = PanelFixtures::s01(['settlement' => PanelFixtures::settlement(['corp' => 500, 'subsidy' => null, 'total' => 500])]);
        $html = PanelFixtures::html($body);
        $cells = PanelFixtures::rowCells($html, 'subsidy');

        $this->assertNotNull($cells);
        $this->assertSame('Not assessed', PanelDom::nodeText($cells[3]));
        $this->assertSame(1, substr_count(PanelDom::text($html), 'Not assessed'));
        $this->assertCount(1, PanelDom::byClass($html, 'omnisyn-not-assessed'));
    }

    /**
     * @return iterable<string, array{int|float, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function moneyProvider(): iterable
    {
        yield 'decimal 12.5 stays 12.5' => [12.5, 'S$12.5'];
        yield '1234.56 groups only' => [1234.56, 'S$1,234.56'];
        yield 'three digits' => [999, 'S$999'];
        yield 'four digits' => [1000, 'S$1,000'];
        yield 'six digits' => [123456, 'S$123,456'];
        yield 'seven digits with decimals' => [1234567.891, 'S$1,234,567.891'];
        yield 'one tenth' => [0.1, 'S$0.1'];
        yield 'whole float' => [3500.0, 'S$3,500'];
    }

    #[Test]
    #[DataProvider('moneyProvider')]
    public function amountsGroupTheThousandsAndNeverRoundOrPad(int|float $value, string $expected): void
    {
        $body = PanelFixtures::s01(['settlement' => PanelFixtures::settlement(['corp' => $value, 'total' => $value])]);
        $html = PanelFixtures::html($body);
        $cells = PanelFixtures::rowCells($html, 'corp');

        $this->assertNotNull($cells);
        $this->assertSame($expected, PanelDom::nodeText($cells[3]));
        $this->assertSame($expected, PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-bill')[0]));
    }

    // ---- criterion 5

    #[Test]
    public function withMafTheBillAndTheFooterShowTheGrossAndTheClaimableTotalIsAnExtraLine(): void
    {
        $html = PanelFixtures::html(PanelFixtures::s31());
        $text = PanelDom::text($html);

        $this->assertSame('S$3,500', PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-bill')[0]));
        $this->assertSame('S$0', PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-patient-pays')[0]));
        $footer = PanelDom::byClass($html, 'omnisyn-total-row');
        $this->assertCount(1, $footer);
        $this->assertStringContainsString('Total accounted for', PanelDom::nodeText($footer[0]));
        $this->assertStringEndsWith('S$3,500', PanelDom::nodeText($footer[0]));
        $this->assertSame(1, preg_match_all('/Claimable total\s*S\$2,380(?![.\d])/', $text));
        $this->assertSame(1, substr_count($text, 'Claimable total'));
    }

    #[Test]
    public function withoutMafTheBillAndTheFooterAreTheSettlementTotalAndThereIsNoClaimableLine(): void
    {
        $html = PanelFixtures::html(PanelFixtures::s01());

        $this->assertSame('S$2,200', PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-bill')[0]));
        $this->assertStringEndsWith('S$2,200', PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-total-row')[0]));
        $this->assertStringNotContainsString('Claimable total', PanelDom::text($html));
    }

    #[Test]
    public function aMafWithoutAGrossFallsBackToTheSettlementTotal(): void
    {
        $html = PanelFixtures::html(PanelFixtures::s31(['detail' => ['maf_applied_sgd' => 1120]]));

        $this->assertSame('S$2,380', PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-bill')[0]));
        $this->assertStringEndsWith('S$2,380', PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-total-row')[0]));
        $this->assertStringNotContainsString('Claimable total', PanelDom::text($html));
    }

    #[Test]
    public function aMafAboveTheGrossFallsBackToTheSettlementTotalLikeNoMaf(): void
    {
        $html = PanelFixtures::html(PanelFixtures::s31(['detail' => ['maf_applied_sgd' => 3500.01, 'gross_before_maf' => 3500]]));

        $this->assertSame('S$2,380', PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-bill')[0]));
        $this->assertStringEndsWith('S$2,380', PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-total-row')[0]));
        $this->assertStringNotContainsString('Claimable total', PanelDom::text($html));
        $this->assertNull(PanelFixtures::rowCells($html, 'maf'));
    }

    #[Test]
    public function aMafEqualToTheGrossStillApplies(): void
    {
        $html = PanelFixtures::html(PanelFixtures::s31(['detail' => ['maf_applied_sgd' => 3500, 'gross_before_maf' => 3500]]));

        $this->assertSame('S$3,500', PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-bill')[0]));
        $this->assertNotNull(PanelFixtures::rowCells($html, 'maf'));
    }

    #[Test]
    public function aNullTotalIsADashInTheBillAndNotAssessedInTheFooter(): void
    {
        $html = PanelFixtures::html(PanelFixtures::s01(['settlement' => PanelFixtures::settlement(['corp' => 1, 'total' => null])]));

        $this->assertStringNotContainsString('S$0', PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-total-row')[0]));
        $this->assertStringEndsWith('Not assessed', PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-total-row')[0]));
        $this->assertStringNotContainsString('S$', PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-bill')[0]));
    }

    // ---- criterion 6

    #[Test]
    public function theBarHasOneSegmentPerPositiveAmountInOrderWithProportionalWidthsSummingTo100(): void
    {
        $html = PanelFixtures::html(PanelFixtures::s31());
        $segments = PanelFixtures::segments($html);
        $amounts = ['maf' => 1120, 'corp' => 2000, 'ip' => 361, 'medisave' => 19];
        $sum = array_sum($amounts);

        $this->assertSame(['maf', 'corp', 'ip', 'medisave'], array_column($segments, 'key'));
        $hundredths = 0;
        foreach ($segments as $segment) {
            $this->assertMatchesRegularExpression('/^\d{1,3}\.\d{2}$/D', $segment['width'], $segment['key']);
            $this->assertEqualsWithDelta($amounts[$segment['key']] / $sum * 100, (float) $segment['width'], 0.0100001, $segment['key']);
            $hundredths += (int) round((float) $segment['width'] * 100);
        }
        $this->assertSame(10000, $hundredths);
    }

    #[Test]
    public function theCaptionPrecedesTheBarAndTheBarIsAnImageNamingEverySegmentWithItsShare(): void
    {
        $html = PanelFixtures::html(PanelFixtures::s31());

        $caption = stripos($html, 'Payer sequence: bill in this order');
        $first = strpos($html, 'data-omnisyn-segment');
        $this->assertNotFalse($caption);
        $this->assertNotFalse($first);
        $this->assertLessThan($first, $caption, 'the caption comes before the bar');
        $bars = PanelDom::find(PanelDom::xpath($html), '//*[@role="img"][.//*[@data-omnisyn-segment]]');
        $this->assertCount(1, $bars);
        $label = $bars[0]->getAttribute('aria-label');
        $accepted = ['maf' => ['MAF'], 'corp' => ['Employer', 'Corporate'], 'ip' => ['Shield', 'Insurance'], 'medisave' => ['MediSave']];
        foreach (PanelFixtures::segments($html) as $segment) {
            $this->assertMatchesRegularExpression('/' . preg_quote($segment['width'], '/') . '\s*%/', $label, $segment['key'] . ' share in the label');
            $named = false;
            foreach ($accepted[$segment['key']] as $word) {
                $named = $named || str_contains($label, $word);
            }
            $this->assertTrue($named, $segment['key'] . ' is named in "' . $label . '"');
        }
    }

    #[Test]
    public function zeroAndNullBucketsHaveNoSegmentAndNoAssessedAmountMeansNoBar(): void
    {
        $one = PanelFixtures::html(PanelFixtures::s01(['settlement' => PanelFixtures::settlement(['corp' => null, 'subsidy' => 0, 'ip' => 50, 'medisave' => null, 'cash' => 0, 'total' => 50])]));
        $this->assertSame([['key' => 'ip', 'width' => '100.00']], PanelFixtures::segments($one));

        foreach ([PanelFixtures::settlement(['corp' => null, 'subsidy' => null, 'ip' => null, 'medisave' => null, 'cash' => null, 'total' => null]), PanelFixtures::settlement([])] as $settlement) {
            $html = PanelFixtures::html(PanelFixtures::s01(['settlement' => $settlement]));
            $this->assertSame([], PanelFixtures::segments($html));
            $this->assertSame([], PanelDom::find(PanelDom::xpath($html), '//*[@role="img"]'));
        }
    }

    #[Test]
    public function aRepeatingShareStillSumsTo100(): void
    {
        $body = PanelFixtures::s01(['settlement' => PanelFixtures::settlement(['corp' => 1, 'subsidy' => 1, 'ip' => 1, 'total' => 3])]);
        $segments = PanelFixtures::segments(PanelFixtures::html($body));

        $this->assertCount(3, $segments);
        $this->assertSame(10000, array_sum(array_map(static fn (array $s): int => (int) round((float) $s['width'] * 100), $segments)));
    }

    // ---- criterion 8

    /**
     * @return iterable<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function counterProvider(): iterable
    {
        yield 'maf' => ['maf', 'Deduct before any payer'];
        yield 'corp' => ['corp', 'Submit with itemised bill'];
        yield 'ip' => ['ip', 'Submit balance + employer settlement letter'];
        yield 'medisave' => ['medisave', 'MediSave form (MCAF)'];
        yield 'cash' => ['cash', 'Collect at counter'];
    }

    #[Test]
    #[DataProvider('counterProvider')]
    public function theCounterCellHoldsTheStaticInstructionOfItsPayerKind(string $key, string $text): void
    {
        $cells = PanelFixtures::rowCells(PanelFixtures::html(PanelFixtures::s31()), $key);

        $this->assertNotNull($cells);
        $this->assertSame($text, PanelDom::nodeText($cells[2]));
    }

    #[Test]
    public function theSubsidyCounterCellIsADash(): void
    {
        $cells = PanelFixtures::rowCells(PanelFixtures::html(PanelFixtures::s31()), 'subsidy');

        $this->assertNotNull($cells);
        $this->assertContains(PanelDom::nodeText($cells[2]), ['—', '–', '-'], 'a single dash');
    }

    #[Test]
    public function theMafRowHasItsDescriptionAndTheShieldRowCarriesThePlanIdAndName(): void
    {
        $html = PanelFixtures::html(PanelFixtures::s31());
        $maf = PanelFixtures::rowCells($html, 'maf');
        $ip = PanelFixtures::rowCells($html, 'ip');

        $this->assertNotNull($maf);
        $this->assertNotNull($ip);
        $this->assertStringContainsString('Taken off first, so it is never paid twice', PanelDom::nodeText($maf[1]));
        $this->assertStringStartsWith('Shield plan', PanelDom::nodeText($ip[1]));
        $this->assertStringContainsString('IP-AIA-BLITE', PanelDom::nodeText($ip[1]));
        $this->assertStringContainsString('HealthShield Gold Max B Lite', PanelDom::nodeText($ip[1]));
    }

    #[Test]
    public function theEmployerRowCarriesTheEmployerPlanWhenTheDetailHasOne(): void
    {
        $body = PanelFixtures::s31();
        $this->assertIsArray($body['detail']);
        $body['detail']['employer_plan'] = 'CORP-MNC-01';
        $cells = PanelFixtures::rowCells(PanelFixtures::html($body), 'corp');

        $this->assertNotNull($cells);
        $this->assertStringStartsWith('Employer plan', PanelDom::nodeText($cells[1]));
        $this->assertStringContainsString('CORP-MNC-01', PanelDom::nodeText($cells[1]));
    }

    #[Test]
    public function withoutPlanFieldsNeitherIdNorNameNorPlaceholderAppears(): void
    {
        $body = PanelFixtures::s31(['detail' => ['maf_applied_sgd' => 1120, 'gross_before_maf' => 3500]]);
        $html = PanelFixtures::html($body);
        $ip = PanelFixtures::rowCells($html, 'ip');
        $corp = PanelFixtures::rowCells($html, 'corp');

        $this->assertNotNull($ip);
        $this->assertNotNull($corp);
        $this->assertSame('Shield plan', PanelDom::nodeText($ip[1]));
        $this->assertSame('Employer plan', PanelDom::nodeText($corp[1]));
        $this->assertStringNotContainsString('IP-AIA-BLITE', PanelDom::text($html));
        $this->assertStringNotContainsString('null', PanelDom::text($html));
    }

    #[Test]
    public function theCashDescriptionIsShownOnlyWhenCashIsZero(): void
    {
        $zero = PanelFixtures::html(PanelFixtures::s31());
        $this->assertStringContainsString('Nothing left to pay', PanelDom::nodeText(PanelFixtures::rowCells($zero, 'cash')[1] ?? throw new \LogicException('cash row')));

        $body = PanelFixtures::s31(['settlement' => PanelFixtures::settlement(['corp' => 2000, 'ip' => 361, 'medisave' => 19, 'cash' => 12.5, 'total' => 2392.5])]);
        $paid = PanelFixtures::html($body);
        $cells = PanelFixtures::rowCells($paid, 'cash');
        $this->assertNotNull($cells);
        $this->assertSame('Patient cash', PanelDom::nodeText($cells[1]));
        $this->assertSame('S$12.5', PanelDom::nodeText($cells[3]));
        $this->assertStringNotContainsString('Nothing left to pay', PanelDom::text($paid));
    }

    // ---- criterion 9

    #[Test]
    public function repeatedAdvisoryCodesGiveOneChipEachInFirstSeenOrderWithACountOnTheRepeated(): void
    {
        $html = PanelFixtures::html(PanelFixtures::s31());
        $xp = PanelDom::xpath($html);
        $chips = PanelDom::find($xp, '//*[' . PanelDom::cls('omnisyn-chip') . ']');

        $this->assertCount(2, $chips);
        $this->assertStringContainsString('INDICATION-AMBIGUOUS', PanelDom::nodeText($chips[0]));
        $this->assertStringNotContainsString('MAF-APPLIED', PanelDom::nodeText($chips[0]));
        $counts = PanelDom::find($xp, './/*[' . PanelDom::cls('omnisyn-chip-count') . ']', $chips[0]);
        $this->assertCount(1, $counts);
        $this->assertSame('x2', PanelDom::nodeText($counts[0]));
        $this->assertSame('MAF-APPLIED', PanelDom::nodeText($chips[1]));
        $this->assertSame([], PanelDom::find($xp, './/*[' . PanelDom::cls('omnisyn-chip-count') . ']', $chips[1]));
        $this->assertCount(1, PanelDom::byClass($html, 'omnisyn-chips'));
    }

    #[Test]
    public function aCodeSeenThreeTimesAndAnInterleavedCodeKeepFirstSeenOrder(): void
    {
        $body = PanelFixtures::s31(['advisories' => [
            PanelFixtures::advisory('B-CODE', 'm1'),
            PanelFixtures::advisory('A-CODE', 'm2'),
            PanelFixtures::advisory('B-CODE', 'm3'),
            PanelFixtures::advisory('B-CODE', 'm4'),
        ]]);
        $chips = PanelDom::byClass(PanelFixtures::html($body), 'omnisyn-chip');

        $this->assertCount(2, $chips);
        $this->assertStringContainsString('B-CODE', PanelDom::nodeText($chips[0]));
        $this->assertStringContainsString('x3', PanelDom::nodeText($chips[0]));
        $this->assertSame('A-CODE', PanelDom::nodeText($chips[1]));
    }

    #[Test]
    public function noAdvisoriesGiveNoChipContainer(): void
    {
        $html = PanelFixtures::html(PanelFixtures::s01());

        $this->assertSame([], PanelDom::byClass($html, 'omnisyn-chips'));
        $this->assertSame([], PanelDom::byClass($html, 'omnisyn-chip'));
    }

    // ---- criterion 10

    #[Test]
    public function theSubtitleIsTheFirstAdvisoryMessage(): void
    {
        $body = PanelFixtures::s31();
        $this->assertIsArray($body['advisories']);
        $html = PanelFixtures::html($body);
        $messages = PanelDom::byClass($html, 'omnisyn-message');

        $this->assertCount(1, $messages);
        $this->assertSame('Indication is ambiguous, confirm it with the doctor', PanelDom::nodeText($messages[0]));
    }

    #[Test]
    public function withoutAdvisoriesTheSubtitleIsTheFirstBlockingReasonAndWithNeitherThereIsNone(): void
    {
        $blocked = PanelFixtures::s31([
            'status' => 'BLOCKED', 'advisories' => [],
            'blocking' => [
                ['code' => 'ERR-03', 'category' => 'Rule', 'reason' => 'First blocking reason', 'recommendation' => 'r1', 'resolution' => 'BLOCK', 'priority' => 1],
                ['code' => 'ERR-04', 'category' => 'Rule', 'reason' => 'Second blocking reason', 'recommendation' => 'r2', 'resolution' => 'BLOCK', 'priority' => 2],
            ],
        ]);
        $messages = PanelDom::byClass(PanelFixtures::html($blocked), 'omnisyn-message');

        $this->assertCount(1, $messages);
        $this->assertSame('First blocking reason', PanelDom::nodeText($messages[0]));
        $this->assertSame([], PanelDom::byClass(PanelFixtures::html(PanelFixtures::s01()), 'omnisyn-message'));
    }

    // ---- criterion 11

    /**
     * @return iterable<string, array{string, string, bool, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function statusProvider(): iterable
    {
        yield 'CLEARED' => ['CLEARED', 'CLEARED', false, false];
        yield 'ADVISORY' => ['ADVISORY', 'ADVISORY', false, true];
        yield 'BLOCKED' => ['BLOCKED', 'BLOCKED', true, false];
        yield 'REFERRED' => ['REFERRED', 'REFERRED', false, false];
        yield 'STATUTORY_OVERRIDE' => ['STATUTORY_OVERRIDE', 'STATUTORY OVERRIDE', false, false];
        yield 'UNPRICED' => ['UNPRICED', 'NOT PRICED', false, false];
    }

    #[Test]
    #[DataProvider('statusProvider')]
    public function theStatusDecidesTheFlagsThePillAndTheGatingElements(string $status, string $label, bool $blocks, bool $needsConfirm): void
    {
        $overrides = ['status' => $status, 'advisories' => $status === 'ADVISORY' ? [PanelFixtures::advisory('ERR-33', 'Ask')] : []];
        if ($status === 'BLOCKED' || $status === 'REFERRED') {
            $overrides['blocking'] = [['code' => 'ERR-03', 'category' => 'Rule', 'reason' => 'R', 'recommendation' => 'C', 'resolution' => 'BLOCK', 'priority' => 1]];
        }
        if ($status === 'UNPRICED') {
            $overrides['unpriced'] = ['scheme' => 'S', 'reason' => 'No tariff', 'missing_codes' => ['9Z'], 'fill_with' => 'gross_sgd'];
        }
        $presented = PanelFixtures::present(PanelFixtures::s31($overrides));
        $html = $presented->html;

        $this->assertSame($blocks, $presented->blocks);
        $this->assertSame($needsConfirm, $presented->needsConfirm);
        $this->assertSame($status, PanelDom::byClass($html, 'omnisyn-panel')[0]->getAttribute('data-omnisyn-status'));
        $pills = PanelDom::find(PanelDom::xpath($html), '//*[contains(@class, "omnisyn-pill--")]');
        $this->assertCount(1, $pills);
        $this->assertSame($label, PanelDom::nodeText($pills[0]));
        $dialogs = PanelDom::byClass($html, 'omnisyn-blocking-dialog');
        $this->assertCount($blocks ? 1 : 0, $dialogs);
        if ($blocks) {
            $this->assertSame('alertdialog', $dialogs[0]->getAttribute('role'));
            $this->assertCount(1, PanelDom::byClass($html, 'omnisyn-go-back'));
        }
        $confirm = PanelDom::byClass($html, 'omnisyn-confirm');
        $continue = PanelDom::byClass($html, 'omnisyn-continue');
        $this->assertCount($needsConfirm ? 1 : 0, $confirm);
        $this->assertCount($needsConfirm ? 1 : 0, $continue);
        if ($needsConfirm) {
            $this->assertFalse($confirm[0]->hasAttribute('checked'));
            $this->assertTrue($continue[0]->hasAttribute('disabled'));
        }
    }

    #[Test]
    public function aTwoArgumentPresentCallStillWorksAndEqualsAnEmptyContext(): void
    {
        $result = (new \OpenEMR\Modules\OmniSyn\Client\ResponseDecoder())->claim(PanelFixtures::s31());
        $presenter = new \OpenEMR\Modules\OmniSyn\Web\ResultPresenter(\OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\TwigFactory::create());
        $outcome = new \OpenEMR\Modules\OmniSyn\Client\Dto\Checked($result);

        $this->assertSame($presenter->present($outcome, ['A note'])->html, $presenter->present($outcome, ['A note'], new PanelContext())->html);
    }

    // ---- criterion 13

    #[Test]
    public function everyDataBornStringIsEscapedEverywhere(): void
    {
        $evil = PanelFixtures::MARKUP;
        $body = PanelFixtures::s31([
            'si_template' => $evil,
            'detail' => [
                'maf_applied_sgd' => 1120, 'gross_before_maf' => 3500, 'employer_plan' => $evil . 'emp',
                'ip_ceiling' => ['plan_id' => $evil . 'id', 'plan_name' => $evil . 'name'],
            ],
            'advisories' => [PanelFixtures::advisory($evil . 'code', $evil . 'message')],
        ]);
        $html = PanelFixtures::html($body, new PanelContext('2026-12-15', 'SYN-P77', $evil, 1900));
        $xp = PanelDom::xpath($html);
        $text = PanelDom::text($html);

        $this->assertSame([], PanelDom::find($xp, '//script'), 'no script element was born from data');
        $this->assertStringNotContainsString('<script>x</script>', $html);
        $this->assertDoesNotMatchRegularExpression('/="[^"]*<script/i', $html, 'no raw markup inside an attribute');
        foreach (['Settlement instruction ' . $evil, $evil . 'emp', $evil . 'id', $evil . 'name', $evil . 'message', $evil . 'code'] as $expected) {
            $this->assertStringContainsString($expected, $text);
        }
        $this->assertStringContainsString('&lt;script&gt;x&lt;/script&gt;', $html);
    }

    // ---- criterion 14

    #[Test]
    public function theDesignMockAnnotationsAndTheCdlRowAreNotRendered(): void
    {
        foreach ([PanelFixtures::s31(), PanelFixtures::s01()] as $body) {
            $text = strtolower(PanelDom::text(PanelFixtures::html($body)));

            foreach (['whose view', 'for the build team', 'counter 2', 'cancer drug list check', 'novena'] as $absent) {
                $this->assertStringNotContainsString($absent, $text);
            }
        }
    }

    #[Test]
    public function noCheckboxAndNoChecklistCardAreAddedWithoutAdvisoryChecklistEntries(): void
    {
        $cleared = PanelFixtures::html(PanelFixtures::s01());
        $this->assertSame([], PanelDom::byClass($cleared, 'omnisyn-checklist-card'));
        $this->assertSame([], PanelDom::find(PanelDom::xpath($cleared), '//input[@type="checkbox"]'));

        $advisory = PanelFixtures::html(PanelFixtures::s31());
        $this->assertSame([], PanelDom::byClass($advisory, 'omnisyn-checklist-card'));
        $boxes = PanelDom::find(PanelDom::xpath($advisory), '//input[@type="checkbox"]');
        $this->assertCount(1, $boxes, 'only the existing advisory confirm box');
        $this->assertContains('omnisyn-confirm', preg_split('/\s+/', $boxes[0]->getAttribute('class')) ?: []);
    }

    #[Test]
    public function theRenderedPanelCarriesNoRemoteUrlAndKeepsThePrintButton(): void
    {
        $html = PanelFixtures::html(PanelFixtures::s31());

        foreach (PanelDom::find(PanelDom::xpath($html), '//*[@src or @href or @style or @srcset or @action]') as $node) {
            foreach (['src', 'href', 'style', 'srcset', 'action'] as $attribute) {
                $this->assertDoesNotMatchRegularExpression('#https?://#i', $node->getAttribute($attribute), $attribute);
            }
        }
        $print = PanelDom::byClass($html, 'omnisyn-print-estimate');
        $this->assertCount(1, $print);
        $this->assertSame('CLM-DEMO-0031', $print[0]->getAttribute('data-claim-ref'));
    }

    // ---- criterion 16

    /**
     * @return iterable<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function printoutFileProvider(): iterable
    {
        // Re-pinned: the covered sentence was reworded for MAF, and the patient token now always prints (plan omnisyn-print-token: token box in the template, its styles, the no-token refusal in the controller).
        yield 'template' => ['/templates/omnisyn/patient_estimate.html.twig', 'b0f05648534708035a78f9e15819b83f9990e6457480cbf0ab8d1eafc4aa09ad'];
        yield 'stylesheet' => ['/public/css/omnisyn-print.css', '8a673fa2f05a0999edb04eb7bdf90c0f4a4a754c82556abc86c686d57dce6651'];
        yield 'controller' => ['/src/Web/PrintController.php', 'c111741b48edf4fd68ac385fdadfe531b8a27c215a70d4694d2555c924fb909c'];
    }

    /**
     * The sha-256 values are those of the files at the commit this task started from (an empty diff, criterion 16).
     */
    #[Test]
    #[DataProvider('printoutFileProvider')]
    public function thePatientPrintoutFilesAreByteIdenticalToTheStartOfTheTask(string $file, string $sha256): void
    {
        $path = PanelDom::moduleDir() . $file;

        $this->assertFileExists($path);
        $this->assertSame($sha256, hash_file('sha256', $path));
    }
}
