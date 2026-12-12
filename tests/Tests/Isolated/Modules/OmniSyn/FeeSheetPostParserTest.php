<?php

/**
 * FeeSheetPostParser: deleted and billed rows are dropped, units fall back to 1, prices are never read.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetLine;
use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetPostParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class FeeSheetPostParserTest extends TestCase
{
    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private static function row(string $code, array $extra = []): array
    {
        return $extra + ['code_type' => 'TOSP', 'code' => $code, 'price' => '123.45'];
    }

    /**
     * @param array<array-key, mixed> $bill
     * @return list<string>
     */
    private static function codes(FeeSheetPostParser $parser, array $bill): array
    {
        return array_map(static fn (FeeSheetLine $l): string => $l->code, $parser->parse($bill));
    }

    #[Test]
    public function aBilledLineIsSkippedAndAnUnbilledOneKept(): void
    {
        $bill = [
            0 => self::row('1A', ['billed' => '1']),
            1 => self::row('1B', ['billed' => '0']),
            2 => self::row('1C'),
            3 => self::row('1D', ['billed' => '']),
            4 => self::row('1E', ['billed' => 1]),
            5 => self::row('1F', ['billed' => true]),
        ];

        $this->assertSame(['1B', '1C', '1D'], self::codes(new FeeSheetPostParser(), $bill));
    }

    #[Test]
    public function aDeletedRowIsDropped(): void
    {
        $bill = [
            0 => self::row('2A', ['del' => '1']),
            1 => self::row('2B', ['del' => '0']),
            2 => self::row('2C', ['del' => 'on']),
            3 => self::row('2D'),
        ];

        $this->assertSame(['2B', '2D'], self::codes(new FeeSheetPostParser(), $bill));
    }

    #[Test]
    public function aLineIsParsedIntoTypedFieldsWithoutThePrice(): void
    {
        $lines = (new FeeSheetPostParser())->parse([
            0 => ['code_type' => ' TOSP ', 'code' => ' 1B ', 'mod' => 'LT', 'units' => '3', 'justify' => '1:', 'price' => '99.99'],
        ]);

        $this->assertEquals([new FeeSheetLine('TOSP', '1B', 'LT', 3, '1:')], $lines);
    }

    /**
     * @return array<string, array{mixed}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function badUnitsProvider(): array
    {
        return [
            'missing' => [null],
            'zero' => ['0'],
            'negative' => ['-2'],
            'text' => ['abc'],
            'decimal' => ['1.5'],
        ];
    }

    #[Test]
    #[DataProvider('badUnitsProvider')]
    public function invalidUnitsFallBackToOne(mixed $units): void
    {
        $lines = (new FeeSheetPostParser())->parse([0 => self::row('3A', ['units' => $units])]);

        $this->assertCount(1, $lines);
        $this->assertSame(1, $lines[0]->units);
    }

    #[Test]
    public function rowsWithoutACodeTypeOrCodeOrThatAreNotArraysAreIgnored(): void
    {
        $bill = [
            0 => ['code_type' => '', 'code' => '4A'],
            1 => ['code_type' => 'TOSP', 'code' => '  '],
            2 => 'not-a-row',
            3 => ['code_type' => 'TOSP'],
            4 => self::row('4E'),
        ];

        $this->assertSame(['4E'], self::codes(new FeeSheetPostParser(), $bill));
    }
}
