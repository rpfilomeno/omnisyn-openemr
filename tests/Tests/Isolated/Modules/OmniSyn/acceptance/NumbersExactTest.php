<?php

/**
 * Held-out acceptance test: amounts are shown as the API returned them (decision Q2: decoded JSON through
 * PHP's default string conversion, so 420.00 shows as 420), never rounded, grouped or computed.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance;

require_once dirname(__DIR__) . '/Support/autoload.php';

use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeHttpClient;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Fixtures;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\PresenterRig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class NumbersExactTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function amountsProvider(): iterable
    {
        yield 'integer' => ['2200', '2200'];
        yield 'small integer' => ['7', '7'];
        yield 'one decimal' => ['420.5', '420.5'];
        yield 'two decimals' => ['1234.56', '1234.56'];
        yield 'trailing zeros drop to integer' => ['420.00', '420'];
        yield 'fraction below one' => ['0.1', '0.1'];
        yield 'cap value' => ['100000000', '100000000'];
        yield 'odd cents' => ['2200.75', '2200.75'];
        yield 'large with cents' => ['4999999.99', '4999999.99'];
    }

    #[Test]
    #[DataProvider('amountsProvider')]
    public function theAmountIsPrintedAsReturned(string $jsonNumber, string $expectedText): void
    {
        $base = json_encode(Fixtures::claim('CLEARED', ['settlement' => [
            'corp' => 'CORP_SLOT', 'subsidy' => 0, 'ip' => 0, 'medisave' => 0, 'cash' => 0, 'total' => 0,
            'known_total_sgd' => 0, 'prevented_leakage_sgd' => 0,
        ]]), JSON_THROW_ON_ERROR);
        $raw = str_replace('"CORP_SLOT"', $jsonNumber, $base);
        $view = PresenterRig::present(PresenterRig::harness($this), FakeHttpClient::json(200, $raw));

        $this->assertMatchesRegularExpression('/(?<![\d.,])' . preg_quote($expectedText, '/') . '(?![\d])/', $view['html'], 'amount ' . $jsonNumber . ' not shown as ' . $expectedText);
        $this->assertStringNotContainsString('Not assessed', $view['html']);
    }

    #[Test]
    public function noThousandsSeparatorAndNoCurrencyReformatting(): void
    {
        $view = PresenterRig::claim($this, 'CLEARED', ['settlement' => [
            'corp' => 1234567.5, 'subsidy' => 0, 'ip' => 0, 'medisave' => 0, 'cash' => 0, 'total' => 1234567.5,
            'known_total_sgd' => 1234567.5, 'prevented_leakage_sgd' => 0,
        ]]);
        $this->assertStringContainsString('1234567.5', $view['html']);
        $this->assertStringNotContainsString('1,234,567', $view['html']);
        $this->assertStringNotContainsString('1 234 567', $view['html']);
        $this->assertStringNotContainsString('1234567.50', $view['html']);
    }

    #[Test]
    public function nullAndZeroNeverCollapseIntoEachOther(): void
    {
        $zero = PresenterRig::claim($this, 'CLEARED', ['settlement' => [
            'corp' => 5, 'subsidy' => 0, 'ip' => 0, 'medisave' => 0, 'cash' => 0, 'total' => 5,
            'known_total_sgd' => 5, 'prevented_leakage_sgd' => 0,
        ]]);
        $null = PresenterRig::claim($this, 'CLEARED', ['settlement' => [
            'corp' => 5, 'subsidy' => null, 'ip' => null, 'medisave' => null, 'cash' => null, 'total' => 5,
            'known_total_sgd' => 5, 'prevented_leakage_sgd' => 0,
        ]]);
        $this->assertSame(0, substr_count($zero['html'], 'Not assessed'));
        $this->assertSame(4, substr_count($null['html'], 'Not assessed'));
        $this->assertNotSame($zero['html'], $null['html']);
    }
}
