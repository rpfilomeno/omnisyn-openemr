<?php

/**
 * Plan scenario-fill-still-empty, criterion A5: the mapped body of a fee sheet does not depend on the line prices, so a
 * fee given to a code cannot change what is sent to OmniSyn.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Mapping\BodyAllowList;
use OpenEMR\Modules\OmniSyn\Mapping\EncounterRefFactory;
use OpenEMR\Modules\OmniSyn\Mapping\FacilityTokenFactory;
use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetMapper;
use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetPostParser;
use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetSnapshot;
use OpenEMR\Modules\OmniSyn\Mapping\PatientTokenFactory;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Wire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class FeeSheetPriceBlindTest extends TestCase
{
    private const PID = 987654;
    private const ENCOUNTER = 555000111;

    /**
     * @param array<array-key, mixed> $bill
     * @return array<string, mixed>
     */
    private function body(array $bill, int|float|null $gross = null): array
    {
        $snapshot = new FeeSheetSnapshot(
            self::PID,
            self::ENCOUNTER,
            '2026-11-27',
            5,
            (new FeeSheetPostParser())->parse($bill),
            'DAY_SURGERY',
            'DAY_SURGERY',
            $gross,
        );
        $mapper = new FeeSheetMapper(
            new PatientTokenFactory(Wire::FAKE_SALT, 'default', [self::PID => 'OEMR-0123456789abcdef01234567']),
            new EncounterRefFactory(Wire::FAKE_SALT, 'default'),
            new FacilityTokenFactory(Wire::FAKE_SALT, 'default'),
            new BodyAllowList(),
            ['CPT4'],
        );
        return $mapper->map($snapshot)->body;
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function priceProvider(): array
    {
        return [
            'no price' => [''],
            'zero' => ['0.00'],
            'plan fee' => ['2200.00'],
            'huge' => ['99999999.99'],
            'text' => ['not a number'],
        ];
    }

    #[Test]
    #[DataProvider('priceProvider')]
    public function theBodyIsTheSameWhateverTheLinePrices(string $price): void
    {
        $reference = $this->body([
            0 => ['code_type' => 'CPT4', 'code' => 'SA706B', 'units' => '1', 'price' => '1.00'],
            1 => ['code_type' => 'CPT4', 'code' => 'SA701B', 'units' => '2', 'price' => '1.00'],
        ], 4800);
        $body = $this->body([
            0 => ['code_type' => 'CPT4', 'code' => 'SA706B', 'units' => '1', 'price' => $price, 'fee' => $price],
            1 => ['code_type' => 'CPT4', 'code' => 'SA701B', 'units' => '2', 'price' => $price, 'fee' => $price],
        ], 4800);

        $this->assertSame($reference, $body);
        $this->assertSame(['SA706B', 'SA701B'], $body['tosp_codes']);
        $this->assertSame(4800, $body['gross_sgd']);
    }

    #[Test]
    public function withNoToolbarGrossTheLinePricesDoNotSupplyOne(): void
    {
        $body = $this->body([0 => ['code_type' => 'CPT4', 'code' => 'SA706B', 'price' => '1200.00']]);

        $this->assertArrayNotHasKey('gross_sgd', $body);
        $this->assertStringNotContainsString('1200', json_encode($body, JSON_THROW_ON_ERROR));
    }
}
