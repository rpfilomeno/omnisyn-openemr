<?php

/**
 * Held-out acceptance tests for the addendum "the patient printout must show MAF so its numbers match the panel".
 * Rule under test for the saved-fee-sheet match: the printed items are listed only when the saved fees add up, in
 * cents, to the Bill figure the printout shows. With MAF that Bill is gross_before_maf, so lines that sum to the
 * gross list, and lines that sum to settlement.total alone (the claimable part) are withheld. Synthetic data only.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance\PrintMaf;

require_once dirname(__DIR__, 2) . '/Support/autoload.php';
require_once dirname(__DIR__) . '/panel-design/PanelFixtures.php';

use OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance\PanelDesign\PanelFixtures;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\PanelDom;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\PrintRig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class PrintMafTest extends TestCase
{
    private const MAF_LABEL = 'Medication Assistance Fund (MAF)';

    /**
     * @param array<string, mixed>|null $detail
     * @param list<array{string, string, ?string}> $lines
     */
    private function render(?array $detail, array $lines = [], ?PrintRig $print = null): string
    {
        $print ??= new PrintRig($this);
        foreach ($lines as [$code, $text, $fee]) {
            $print->saved($code, $text, $fee);
        }
        $claim = ['settlement' => PrintRig::settlement(2380, 0, corp: 2000, ip: 361, medisave: 19)];
        if ($detail !== null) {
            $claim['detail'] = $detail;
        }
        $print->response = $print->print('ADVISORY', $claim);
        return $print->html($print->response());
    }

    /**
     * @param array<string, mixed> $settlement
     * @param array<string, mixed>|null $detail
     * @param list<array{string, string, ?string}> $lines
     * @return array{html: string, body: array<string, mixed>}
     */
    private function renderClaim(array $settlement, ?array $detail, array $lines = []): array
    {
        $print = new PrintRig($this);
        foreach ($lines as [$code, $text, $fee]) {
            $print->saved($code, $text, $fee);
        }
        $claim = ['settlement' => $settlement];
        if ($detail !== null) {
            $claim['detail'] = $detail;
        }
        $print->response = $print->print('ADVISORY', $claim);
        return ['html' => $print->html($print->response()), 'body' => $print->body($print->response())];
    }

    /**
     * @return array<string, mixed>
     */
    private static function s31Detail(): array
    {
        $detail = PanelFixtures::s31()['detail'];
        self::assertIsArray($detail);
        /** @var array<string, mixed> $detail */
        return $detail;
    }

    /**
     * @return list<string>
     */
    private static function payerRows(string $html): array
    {
        return array_map(PanelDom::nodeText(...), PanelDom::byClass($html, 'omnisyn-est-payer'));
    }

    /**
     * The amount of a row, in cents, read from its last S$ figure.
     */
    private static function cents(string $row): int
    {
        self::assertSame(1, preg_match('/S\$(\d+)(?:\.(\d+))?\s*$/', $row, $m), 'row ends with an amount: ' . $row);
        return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');
    }

    private static function totalRow(string $html): string
    {
        return PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-est-total')[0]);
    }

    // ---- S31

    #[Test]
    public function s31PrintsTheGrossAsTheTotalBill(): void
    {
        $html = $this->render(self::s31Detail());

        $this->assertSame('Total bill S$3500', self::totalRow($html));
        $text = PanelDom::plainText($html);
        $this->assertStringContainsString('Your plans, government assistance and the Medication Assistance Fund cover the full bill of S$3500', $text);
        $this->assertStringNotContainsString('S$2380', $text, 'the claimable part is not printed as the bill');
    }

    #[Test]
    public function s31PrintsTheMafRowFirstThenTheOtherPayers(): void
    {
        $rows = self::payerRows($this->render(self::s31Detail()));

        $this->assertCount(4, $rows);
        $this->assertStringStartsWith(self::MAF_LABEL, $rows[0]);
        $this->assertStringContainsString('Taken off the bill first', $rows[0]);
        $this->assertStringEndsWith('S$1120', $rows[0]);
        $this->assertStringStartsWith('Your employer’s plan', $rows[1]);
        $this->assertStringEndsWith('S$2000', $rows[1]);
        $this->assertStringEndsWith('S$361', $rows[2]);
        $this->assertStringEndsWith('S$19', $rows[3]);
    }

    #[Test]
    public function s31PayerRowsPlusYouAddUpToTheTotalBillAndYouPayNothing(): void
    {
        $html = $this->render(self::s31Detail());
        $sum = 0;
        foreach (self::payerRows($html) as $row) {
            $sum += self::cents($row);
        }
        $you = PanelDom::byClass($html, 'omnisyn-est-you');
        $this->assertCount(1, $you);
        $sum += self::cents(PanelDom::nodeText($you[0]));

        $this->assertSame(350000, $sum);
        $this->assertSame(350000, self::cents(self::totalRow($html)));
        $this->assertSame('You S$0', PanelDom::nodeText($you[0]));
        $this->assertSame('You pay today S$0', PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-est-pay-main')[0]));
    }

    #[Test]
    public function aPatientOwingMoneySeesTheGrossInTheOwingSentenceAndTheRowsStillAddUp(): void
    {
        $out = $this->renderClaim(PrintRig::settlement(2380, 100, corp: 2000, ip: 261, medisave: 19), self::s31Detail());
        $html = $out['html'];

        $this->assertStringContainsString('Your bill is S$3500', PanelDom::plainText($html));
        $this->assertSame('Total bill S$3500', self::totalRow($html));
        $sum = self::cents(PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-est-you')[0]));
        foreach (self::payerRows($html) as $row) {
            $sum += self::cents($row);
        }
        $this->assertSame(350000, $sum);
    }

    #[Test]
    public function theMafLabelIsPrintedOnInItsRowAndInTheCoveredSentenceOnly(): void
    {
        $html = $this->render(self::s31Detail());

        $this->assertSame(2, substr_count(PanelDom::plainText($html), 'Medication Assistance Fund'), 'the row label and the covered sentence');
        $this->assertSame(1, substr_count(PanelDom::plainText($html), 'Taken off the bill first'));
    }

    // ---- unchanged output without MAF

    #[Test]
    public function noDetailPrintsTheOldDocumentWithTheClaimableTotal(): void
    {
        $html = $this->render(null);

        $this->assertSame('Total bill S$2380', self::totalRow($html));
        $this->assertCount(3, self::payerRows($html));
        $this->assertStringNotContainsString('Medication Assistance Fund', $html);
        $this->assertStringNotContainsString('Taken off the bill first', $html);
        $this->assertStringContainsString('Your plans and government assistance cover the full bill of S$2380', PanelDom::plainText($html));
        $this->assertStringNotContainsString('Medication Assistance Fund', PanelDom::plainText($html));
    }

    /**
     * @return array<string, array{array<string, mixed>|null}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function noMafProvider(): array
    {
        return [
            'maf 0 with gross' => [['maf_applied_sgd' => 0, 'gross_before_maf' => 3500]],
            'maf 0.0 float with gross' => [['maf_applied_sgd' => 0.0, 'gross_before_maf' => 3500]],
            'maf null with gross' => [['maf_applied_sgd' => null, 'gross_before_maf' => 3500]],
            'maf present, gross missing' => [['maf_applied_sgd' => 1120]],
            'maf present, gross null' => [['maf_applied_sgd' => 1120, 'gross_before_maf' => null]],
            'maf wrongly typed' => [['maf_applied_sgd' => 'lots', 'gross_before_maf' => 3500]],
            'detail without maf keys' => [['employer_plan' => null]],
            'detail empty' => [[]],
        ];
    }

    /**
     * @param array<string, mixed>|null $detail
     */
    #[Test]
    #[DataProvider('noMafProvider')]
    public function whenMafDoesNotApplyThePrintoutIsByteForByteTheOneWithoutDetail(?array $detail): void
    {
        $baseline = $this->render(null);

        $this->assertSame($baseline, $this->render($detail));
        $this->assertSame('Total bill S$2380', self::totalRow($baseline));
    }

    #[Test]
    public function nullDetailKeyInTheResponseIsTheSameAsNoDetail(): void
    {
        $print = new PrintRig($this);
        $print->response = $print->print('ADVISORY', ['settlement' => PrintRig::settlement(2380, 0, corp: 2000, ip: 361, medisave: 19), 'detail' => null]);

        $this->assertSame($this->render(null), $print->html($print->response()));
    }

    // ---- edge cases with MAF

    #[Test]
    public function floatAmountsAreWrittenInThePrintFormat(): void
    {
        $out = $this->renderClaim(PrintRig::settlement(2380.5, 0, corp: 2380.5), ['maf_applied_sgd' => 1120.5, 'gross_before_maf' => 3501]);
        $html = $out['html'];

        $this->assertSame('Total bill S$3501', self::totalRow($html));
        $rows = self::payerRows($html);
        $this->assertStringStartsWith(self::MAF_LABEL, $rows[0]);
        $this->assertStringEndsWith('S$1120.50', $rows[0]);
        $this->assertStringEndsWith('S$2380.50', $rows[1]);
    }

    #[Test]
    public function aFloatGrossKeepsItsTwoDecimals(): void
    {
        $out = $this->renderClaim(PrintRig::settlement(2380, 0, corp: 2380), ['maf_applied_sgd' => 1120.25, 'gross_before_maf' => 3500.25]);

        $this->assertSame('Total bill S$3500.25', self::totalRow($out['html']));
        $this->assertStringEndsWith('S$1120.25', self::payerRows($out['html'])[0]);
    }

    #[Test]
    public function aGrossLowerThanTheMafFallsBackToTheNoMafPrintout(): void
    {
        // MAF applies only when 0 < maf <= gross: here it does not, so Total/Bill is settlement.total and no MAF row shows.
        $detail = ['maf_applied_sgd' => 1120, 'gross_before_maf' => 1000];
        $baseline = $this->renderClaim(PrintRig::settlement(2380, 0, corp: 2000, ip: 361, medisave: 19), null);
        $out = $this->renderClaim(PrintRig::settlement(2380, 0, corp: 2000, ip: 361, medisave: 19), $detail);

        $this->assertSame($baseline['html'], $out['html']);
        $this->assertSame('Total bill S$2380', self::totalRow($out['html']));
        $this->assertCount(3, self::payerRows($out['html']));
        $this->assertStringNotContainsString('Medication Assistance Fund', $out['html']);
        $this->assertStringNotContainsString('Taken off the bill first', $out['html']);
    }

    #[Test]
    public function aMafOneCentOverTheGrossFallsBack(): void
    {
        $out = $this->renderClaim(PrintRig::settlement(2380, 0, corp: 2380), ['maf_applied_sgd' => 3500.01, 'gross_before_maf' => 3500]);

        $this->assertSame('Total bill S$2380', self::totalRow($out['html']));
        $this->assertStringNotContainsString('Medication Assistance Fund', $out['html']);
    }

    #[Test]
    public function aMafEqualToTheGrossApplies(): void
    {
        $out = $this->renderClaim(PrintRig::settlement(0, 0, corp: 0), ['maf_applied_sgd' => 3500, 'gross_before_maf' => 3500]);
        $html = $out['html'];

        $this->assertSame('Total bill S$3500', self::totalRow($html));
        $rows = self::payerRows($html);
        $this->assertStringStartsWith(self::MAF_LABEL, $rows[0]);
        $this->assertStringEndsWith('S$3500', $rows[0]);
        $this->assertStringContainsString('Your plans, government assistance and the Medication Assistance Fund cover the full bill of S$3500', PanelDom::plainText($html));
    }

    #[Test]
    public function mafWithAnUnknownTotalStillPrintsGrossAndMafRow(): void
    {
        $out = $this->renderClaim(PrintRig::settlement(null, null), self::s31Detail());

        $this->assertSame('Total bill S$3500', self::totalRow($out['html']));
        $this->assertStringStartsWith(self::MAF_LABEL, self::payerRows($out['html'])[0]);
    }

    // ---- saved fee sheet matching

    #[Test]
    public function itemsAreListedWhenTheSavedLinesSumToTheGrossWithMaf(): void
    {
        $out = $this->renderClaim(
            PrintRig::settlement(2380, 0, corp: 2000, ip: 361, medisave: 19),
            self::s31Detail(),
            [['1A', 'Pembrolizumab', '2000.00'], ['2B', 'Chemotherapy day', '800.00'], ['3C', 'Scan', '700.00']],
        );
        $items = array_map(PanelDom::nodeText(...), PanelDom::byClass($out['html'], 'omnisyn-est-item'));

        $this->assertSame(['Pembrolizumab S$2000', 'Chemotherapy day S$800', 'Scan S$700'], $items);
        $this->assertTrue($out['body']['items_listed']);
        $this->assertSame('', $out['body']['note']);
        $this->assertSame('Total bill S$3500', self::totalRow($out['html']));
    }

    #[Test]
    public function itemsSummingOnlyToTheClaimableTotalAreWithheldWhenMafApplies(): void
    {
        // Rule: the comparison is against the Bill the printout shows (the gross), so 2380 does not match 3500.
        $out = $this->renderClaim(
            PrintRig::settlement(2380, 0, corp: 2000, ip: 361, medisave: 19),
            self::s31Detail(),
            [['1A', 'Pembrolizumab', '2000.00'], ['2B', 'Chemotherapy day', '380.00']],
        );

        $this->assertSame([], PanelDom::byClass($out['html'], 'omnisyn-est-item'));
        $this->assertFalse($out['body']['items_listed']);
        $note = $out['body']['note'];
        $this->assertIsString($note);
        $this->assertNotSame('', trim($note));
        $this->assertSame('Total bill S$3500', self::totalRow($out['html']));
    }

    #[Test]
    public function aCentOffTheGrossWithMafWithholdsTheItems(): void
    {
        $out = $this->renderClaim(PrintRig::settlement(2380, 0, corp: 2000, ip: 361, medisave: 19), self::s31Detail(), [['1A', 'One', '3499.99']]);

        $this->assertFalse($out['body']['items_listed']);
        $this->assertSame([], PanelDom::byClass($out['html'], 'omnisyn-est-item'));
    }

    #[Test]
    public function withoutMafItemsStillMatchTheSettlementTotalOnly(): void
    {
        $match = $this->renderClaim(PrintRig::settlement(2380, 0, corp: 2000, ip: 361, medisave: 19), null, [['1A', 'One', '2380.00']]);
        $gross = $this->renderClaim(PrintRig::settlement(2380, 0, corp: 2000, ip: 361, medisave: 19), null, [['1A', 'One', '3500.00']]);

        $this->assertTrue($match['body']['items_listed']);
        $this->assertFalse($gross['body']['items_listed']);
    }

    #[Test]
    public function withMafAbsentBecauseGrossIsMissingItemsMatchTheSettlementTotal(): void
    {
        $match = $this->renderClaim(PrintRig::settlement(2380, 0, corp: 2000, ip: 361, medisave: 19), ['maf_applied_sgd' => 1120], [['1A', 'One', '2380.00']]);

        $this->assertTrue($match['body']['items_listed']);
    }

    // ---- labels and docs

    #[Test]
    public function theMafLabelsGoThroughXlt(): void
    {
        $template = (string) file_get_contents(PanelDom::moduleDir() . '/templates/omnisyn/patient_estimate.html.twig');
        $php = (string) file_get_contents(PanelDom::moduleDir() . '/src/Web/PrintViewModel.php');

        $this->assertStringContainsString('payer.label|xlt', $template);
        $this->assertStringContainsString('payer.subline|xlt', $template);
        $this->assertStringContainsString('Medication Assistance Fund (MAF)', $php . $template);
        $this->assertStringContainsString('Taken off the bill first', $php . $template);
    }
}
