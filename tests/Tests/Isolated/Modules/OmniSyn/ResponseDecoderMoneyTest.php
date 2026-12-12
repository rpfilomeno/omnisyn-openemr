<?php

/**
 * ResponseDecoder money fields: numbers stay numbers, null stays null, anything else is rejected, never coerced.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Client\ResponseDecodeException;
use OpenEMR\Modules\OmniSyn\Client\ResponseDecoder;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Fixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class ResponseDecoderMoneyTest extends TestCase
{
    private const MONEY_FIELDS = ['corp', 'subsidy', 'ip', 'medisave', 'cash', 'total'];
    private const NUMBER_FIELDS = ['known_total_sgd', 'prevented_leakage_sgd'];

    /**
     * @return array<string, array{string, mixed}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function nonNumericMoneyProvider(): array
    {
        $cases = [];
        foreach (self::MONEY_FIELDS as $field) {
            $cases[$field . ' numeric string'] = [$field, '2200'];
            $cases[$field . ' decimal string'] = [$field, '22.50'];
            $cases[$field . ' text'] = [$field, 'abc'];
            $cases[$field . ' empty string'] = [$field, ''];
            $cases[$field . ' true'] = [$field, true];
            $cases[$field . ' false'] = [$field, false];
            $cases[$field . ' array'] = [$field, [2200]];
            $cases[$field . ' object'] = [$field, ['amount' => 2200]];
        }
        return $cases;
    }

    /**
     * @return array<string, mixed>
     */
    private static function claimWith(string $field, mixed $value): array
    {
        $settlement = Fixtures::settlement();
        $settlement[$field] = $value;
        return Fixtures::claim('CLEARED', ['settlement' => $settlement]);
    }

    #[Test]
    #[DataProvider('nonNumericMoneyProvider')]
    public function aNonNumericMoneyValueIsRejectedNeverCoerced(string $field, mixed $value): void
    {
        try {
            (new ResponseDecoder())->claim(self::claimWith($field, $value));
            $this->fail('settlement.' . $field . ' accepted ' . var_export($value, true));
        } catch (ResponseDecodeException $e) {
            $this->assertSame('Response field did not match the contract: ' . $field, $e->getMessage());
        }
    }

    #[Test]
    public function aMissingMoneyKeyIsRejected(): void
    {
        $data = Fixtures::claim();
        $settlement = Fixtures::settlement();
        unset($settlement['cash']);
        $data['settlement'] = $settlement;

        $this->expectException(ResponseDecodeException::class);
        $this->expectExceptionMessage('cash');
        (new ResponseDecoder())->claim($data);
    }

    #[Test]
    public function nullStaysNullAndNumbersKeepTheirExactTypeAndValue(): void
    {
        $settlement = [
            'corp' => 2200,
            'subsidy' => null,
            'ip' => 0,
            'medisave' => 12.5,
            'cash' => null,
            'total' => 0.0,
            'known_total_sgd' => 2200,
            'prevented_leakage_sgd' => 0.1,
        ];

        $decoded = (new ResponseDecoder())->claim(Fixtures::claim('CLEARED', ['settlement' => $settlement]))->settlement;

        $this->assertSame(2200, $decoded->corp);
        $this->assertNull($decoded->subsidy);
        $this->assertSame(0, $decoded->ip);
        $this->assertSame(12.5, $decoded->medisave);
        $this->assertNull($decoded->cash);
        $this->assertSame(0.0, $decoded->total);
        $this->assertSame(2200, $decoded->knownTotalSgd);
        $this->assertSame(0.1, $decoded->preventedLeakageSgd);
    }

    /**
     * @return array<string, array{string, mixed}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function badNumberProvider(): array
    {
        $cases = [];
        foreach (self::NUMBER_FIELDS as $field) {
            $cases[$field . ' string'] = [$field, '10'];
            $cases[$field . ' null'] = [$field, null];
            $cases[$field . ' bool'] = [$field, true];
        }
        return $cases;
    }

    #[Test]
    #[DataProvider('badNumberProvider')]
    public function theRequiredTotalsRejectStringsNullAndBooleans(string $field, mixed $value): void
    {
        $this->expectException(ResponseDecodeException::class);
        $this->expectExceptionMessage($field);
        (new ResponseDecoder())->claim(self::claimWith($field, $value));
    }
}
