<?php

/**
 * The computed bill total: parser sum in whole cents and the mapper rules for gross_sgd.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Mapping\BillTotal;
use OpenEMR\Modules\OmniSyn\Mapping\BodyAllowList;
use OpenEMR\Modules\OmniSyn\Mapping\ClerkFields;
use OpenEMR\Modules\OmniSyn\Mapping\EncounterRefFactory;
use OpenEMR\Modules\OmniSyn\Mapping\FacilityTokenFactory;
use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetMapper;
use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetPostParser;
use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetSnapshot;
use OpenEMR\Modules\OmniSyn\Mapping\MappingResult;
use OpenEMR\Modules\OmniSyn\Mapping\PatientTokenFactory;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Wire;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class BillTotalMappingTest extends TestCase
{
    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private static function row(string $price, array $extra = []): array
    {
        return $extra + ['code_type' => 'CPT4', 'code' => '99213', 'price' => $price, 'units' => '1'];
    }

    /**
     * @param array<array-key, mixed> $bill
     */
    private function total(array $bill): BillTotal
    {
        return (new FeeSheetPostParser())->billTotal($bill);
    }

    /**
     * @param array<string, bool|int|float|string> $clerk
     */
    private function map(BillTotal $total, ?string $claimType = null, int|float|null $typed = null, array $clerk = [], bool $grossTyped = false): MappingResult
    {
        $snapshot = new FeeSheetSnapshot(1, 2, '2026-11-27', 5, [], $claimType, null, $typed, new ClerkFields($clerk), $total, $grossTyped);
        $mapper = new FeeSheetMapper(
            new PatientTokenFactory(Wire::FAKE_SALT, 'default', [1 => 'OEMR-0123456789abcdef01234567']),
            new EncounterRefFactory(Wire::FAKE_SALT, 'default'),
            new FacilityTokenFactory(Wire::FAKE_SALT, 'default'),
            new BodyAllowList(),
            ['TOSP'],
        );
        return $mapper->map($snapshot);
    }

    #[Test]
    public function sumsPriceTimesUnitsInWholeCents(): void
    {
        $total = $this->total([self::row('50.00'), self::row('10.50', ['units' => '2', 'code' => '99214'])]);

        $this->assertSame(7100, $total->cents);
    }

    #[Test]
    public function skipsDeletedAndDiagnosisRowsButCountsBilledOnes(): void
    {
        $total = $this->total([
            self::row('5', ['del' => '1']),
            self::row('7', ['code_type' => 'ICD10']),
            self::row('9', ['price' => 'X']),
            self::row('3', ['billed' => '1']),
            self::row('1', ['units' => 'abc']),
        ]);

        $this->assertSame(400, $total->cents);
    }

    #[Test]
    public function anUnreadablePriceMakesTheTotalUnknown(): void
    {
        $this->assertTrue($this->total([self::row('1.005')])->unreadable);
        $this->assertTrue($this->total([self::row('abc')])->unreadable);
        $this->assertFalse($this->total([])->hasLines());
        $this->assertSame(0, $this->total([self::row(''), self::row('0')])->cents);
        $this->assertSame(0, $this->total([self::row('0')])->cents);
    }

    #[Test]
    public function countedRowsWithEveryPriceEmptyGiveAnExplicitZeroTotal(): void
    {
        foreach ([
            [self::row('')],
            [self::row(''), self::row('', ['code' => '99214'])],
            [self::row(''), self::row('', ['code' => '99214']), self::row('', ['code' => 'G0001', 'units' => '4'])],
            [self::row(''), self::row('9', ['del' => '1'])],
            [self::row(''), self::row('7', ['code_type' => 'ICD10'])],
            [self::row(''), self::row('X')],
        ] as $bill) {
            $total = $this->total($bill);
            $this->assertTrue($total->hasLines());
            $this->assertFalse($total->unreadable);
            $this->assertSame(0, $total->cents);
            $this->assertSame(0, $this->map($total)->body['gross_sgd']);
        }
    }

    #[Test]
    public function noCountedRowGivesNoTotalEvenWithEmptyPricesOnSkippedRows(): void
    {
        foreach ([
            [],
            [self::row('', ['del' => '1'])],
            [self::row('', ['code_type' => 'ICD10'])],
            [self::row('X')],
        ] as $bill) {
            $this->assertFalse($this->total($bill)->hasLines());
            $this->assertArrayNotHasKey('gross_sgd', $this->map($this->total($bill))->body);
        }
    }

    #[Test]
    public function sendsTheExactSumAndPrefersATypedValue(): void
    {
        $this->assertSame(0.3, $this->map(BillTotal::ofCents(30))->body['gross_sgd']);
        $this->assertSame(71, $this->map(BillTotal::ofCents(7100))->body['gross_sgd']);
        $this->assertSame(0, $this->map(BillTotal::ofCents(0))->body['gross_sgd']);
        $this->assertSame(100, $this->map(BillTotal::ofCents(7100), 'COB', 100)->body['gross_sgd']);
        $this->assertSame(0, $this->map(BillTotal::ofCents(7100), 'COB', 0)->body['gross_sgd']);
    }

    #[Test]
    public function oncologyAndCdlAreExemptButATypedValueStillGoes(): void
    {
        $this->assertArrayNotHasKey('gross_sgd', $this->map(BillTotal::ofCents(100), 'ONCOLOGY')->body);
        $this->assertArrayNotHasKey('gross_sgd', $this->map(BillTotal::ofCents(100), null, null, ['scheme' => 'CDL'])->body);
        $this->assertSame(5, $this->map(BillTotal::ofCents(100), 'ONCOLOGY', 5)->body['gross_sgd']);
    }

    #[Test]
    public function sendsNothingForNoLinesAnUnreadablePriceOrAnOutOfRangeSum(): void
    {
        $none = $this->map(BillTotal::none());
        $this->assertArrayNotHasKey('gross_sgd', $none->body);
        $this->assertSame([], $none->notes);

        $bad = $this->map(BillTotal::unreadable());
        $this->assertArrayNotHasKey('gross_sgd', $bad->body);
        $this->assertContains(FeeSheetMapper::NOTE_FEE_UNREADABLE, $bad->notes);

        $big = $this->map(BillTotal::ofCents(100000000 * 100 + 1));
        $this->assertArrayNotHasKey('gross_sgd', $big->body);
        $this->assertContains(FeeSheetMapper::NOTE_PASSTHROUGH_DROPPED, $big->notes);
    }

    #[Test]
    public function aHugeUnitsValueIsOutOfRangeNotAnOverflow(): void
    {
        $total = $this->total([self::row('10', ['units' => (string) PHP_INT_MAX])]);

        $this->assertTrue($total->isTooLarge());
        $result = $this->map($total);
        $this->assertArrayNotHasKey('gross_sgd', $result->body);
        $this->assertContains(FeeSheetMapper::NOTE_PASSTHROUGH_DROPPED, $result->notes);
    }

    #[Test]
    public function aRejectedTypedGrossIsNeverReplacedByTheSum(): void
    {
        $result = $this->map(BillTotal::ofCents(7100), 'COB', null, [], true);

        $this->assertArrayNotHasKey('gross_sgd', $result->body);
    }
}
