<?php

/**
 * Held-out acceptance test for plan omnisyn-panel-design-match, criteria 6 and 8: no payer bar for an answer without
 * assessed amounts (UNPRICED, null Bill), the shield row carries the plan id and the data-born plan name, and the cash
 * description appears only at an exact zero.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance\PanelDesign;

require_once __DIR__ . '/PanelFixtures.php';

use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\PanelDom;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class PanelBarAndDescriptionTest extends TestCase
{
    private const NO_AMOUNTS = ['corp' => null, 'subsidy' => null, 'ip' => null, 'medisave' => null, 'cash' => null, 'total' => null];

    /**
     * @return array<string, mixed>
     */
    private static function unpriced(): array
    {
        return ['status' => 'UNPRICED', 'advisories' => [], 'unpriced' => ['scheme' => 'S', 'reason' => 'No tariff', 'missing_codes' => ['9Z'], 'fill_with' => 'gross_sgd']];
    }

    private function assertNoBar(string $html): void
    {
        $this->assertSame([], PanelFixtures::segments($html), 'no segment');
        $this->assertSame([], PanelDom::find(PanelDom::xpath($html), '//*[@data-omnisyn-segment]'));
        $this->assertSame([], PanelDom::find(PanelDom::xpath($html), '//*[@role="img"]'), 'no bar element');
        $this->assertStringNotContainsStringIgnoringCase('Payer sequence', $html, 'no bar caption');
    }

    #[Test]
    public function anUnpricedAnswerWithNoAssessedAmountsHasNoBarAndNoCaption(): void
    {
        $html = PanelFixtures::html(PanelFixtures::s31(self::unpriced() + ['settlement' => PanelFixtures::settlement(self::NO_AMOUNTS), 'detail' => null]));

        $this->assertNoBar($html);
        $this->assertSame('UNPRICED', PanelDom::byClass($html, 'omnisyn-panel')[0]->getAttribute('data-omnisyn-status'));
    }

    #[Test]
    public function anUnpricedAnswerHasNoBarEvenWhenAnAmountIsPositive(): void
    {
        $html = PanelFixtures::html(PanelFixtures::s31(self::unpriced()));

        $this->assertNoBar($html);
    }

    #[Test]
    public function aNullBillHasNoBarAndShowsNotAssessed(): void
    {
        $html = PanelFixtures::html(PanelFixtures::s01(['settlement' => PanelFixtures::settlement(self::NO_AMOUNTS)]));

        $this->assertNoBar($html);
        $this->assertStringContainsString('Not assessed', PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-total-row')[0]));
        $this->assertStringNotContainsString('S$', PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-bill')[0]));
    }

    #[Test]
    public function aBlockedAnswerStillRendersTheBarFromItsPositiveAmounts(): void
    {
        $blocking = [['code' => 'ERR-03', 'category' => 'Rule', 'reason' => 'R', 'recommendation' => 'C', 'resolution' => 'BLOCK', 'priority' => 1]];
        $presented = PanelFixtures::present(PanelFixtures::s31(['status' => 'BLOCKED', 'advisories' => [], 'blocking' => $blocking]));

        $this->assertTrue($presented->blocks);
        $this->assertSame(['maf', 'corp', 'ip', 'medisave'], array_column(PanelFixtures::segments($presented->html), 'key'));
        $this->assertStringContainsStringIgnoringCase('Payer sequence: bill in this order', $presented->html);
    }

    #[Test]
    public function theShieldRowShowsThePlanIdAndTheDataBornPlanName(): void
    {
        $body = PanelFixtures::s31(['detail' => ['ip_ceiling' => ['plan_id' => 'POL-XYZ-77', 'plan_name' => 'Gold Max <b>Test</b>']]]);
        $ip = PanelFixtures::rowCells(PanelFixtures::html($body), 'ip');

        $this->assertNotNull($ip);
        $text = PanelDom::nodeText($ip[1]);
        $this->assertStringStartsWith('Shield plan', $text);
        $this->assertStringContainsString('POL-XYZ-77', $text);
        $this->assertStringContainsString('Gold Max <b>Test</b>', $text, 'the name is shown as text, not as markup');
        $this->assertSame([], PanelDom::find(PanelDom::xpath(PanelFixtures::html($body)), '//b'));
    }

    #[Test]
    public function aPlanNameWithoutAnIdStillShowsTheNameAndAnIdWithoutAName(): void
    {
        $nameOnly = PanelFixtures::rowCells(PanelFixtures::html(PanelFixtures::s31(['detail' => ['ip_ceiling' => ['plan_name' => 'Only A Name']]])), 'ip');
        $idOnly = PanelFixtures::rowCells(PanelFixtures::html(PanelFixtures::s31(['detail' => ['ip_ceiling' => ['plan_id' => 'IP-ONLY-1']]])), 'ip');

        $this->assertNotNull($nameOnly);
        $this->assertNotNull($idOnly);
        $this->assertStringContainsString('Only A Name', PanelDom::nodeText($nameOnly[1]));
        $this->assertStringContainsString('IP-ONLY-1', PanelDom::nodeText($idOnly[1]));
        $this->assertStringNotContainsString('Only A Name', PanelDom::nodeText($idOnly[1]));
    }

    /**
     * @return iterable<string, array{int|float, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function cashProvider(): iterable
    {
        yield 'exact zero' => [0, true];
        yield 'one cent' => [0.01, false];
        yield 'five' => [5, false];
    }

    #[Test]
    #[DataProvider('cashProvider')]
    public function theNothingLeftToPayDescriptionAppearsOnlyAtAnExactZeroCashAmount(int|float $cash, bool $shown): void
    {
        $body = PanelFixtures::s31(['settlement' => PanelFixtures::settlement(['corp' => 2000, 'ip' => 361, 'medisave' => 19, 'cash' => $cash, 'total' => 2380 + $cash])]);
        $html = PanelFixtures::html($body);
        $cells = PanelFixtures::rowCells($html, 'cash');

        $this->assertNotNull($cells);
        $this->assertSame($shown, str_contains(PanelDom::nodeText($cells[1]), 'Nothing left to pay'));
        $this->assertSame($shown, str_contains(PanelDom::text($html), 'Nothing left to pay'));
    }

    #[Test]
    public function aNullCashShowsNoNothingLeftToPayDescription(): void
    {
        $body = PanelFixtures::s01(['settlement' => PanelFixtures::settlement(['corp' => 500, 'cash' => null, 'total' => 500])]);

        $this->assertStringNotContainsString('Nothing left to pay', PanelDom::text(PanelFixtures::html($body)));
    }
}
