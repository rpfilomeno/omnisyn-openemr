<?php

/**
 * Plan omnisyn-send-gross-sgd, criteria 1 to 9 and 14: the validate body carries gross_sgd on every claim that is not
 * oncology or CDL, taken from the clerk when typed and otherwise from the posted fee sheet lines, in exact cents.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance\GrossSgd;

require_once dirname(__DIR__, 2) . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Mapping\BillTotal;
use OpenEMR\Modules\OmniSyn\Mapping\BodyAllowList;
use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetMapper;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ControllerRig;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeHttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class GrossSgdSentTest extends TestCase
{
    private const MAX = 100000000;
    private const UNREADABLE = 'could not be read';

    /**
     * @param array<string, string> $extra
     * @return array<string, mixed>
     */
    private static function row(string $type, string $code, ?string $price, ?string $units = '1', array $extra = []): array
    {
        $row = ['code_type' => $type, 'code' => $code] + $extra;
        if ($price !== null) {
            $row['price'] = $price;
        }
        if ($units !== null) {
            $row['units'] = $units;
        }
        return $row;
    }

    /**
     * Runs one check with the given posted fields and returns what was sent to OmniSyn.
     *
     * @param list<array<string, mixed>> $bill
     * @param array<string, mixed> $fields
     * @return array{json: array<string, mixed>, body: string, html: string, state: mixed, sent: list<string>, key: ?string}
     */
    private function check(array $bill, array $fields = []): array
    {
        $rig = new ControllerRig($this);
        $rig->h->http->enqueue($rig->putOk(), FakeHttpClient::json(200, $rig->claim('CLEARED')));

        $response = ControllerRig::decode($rig->check()->handle($rig->post(['source' => 'post', 'bill' => $bill] + $fields)));

        $sent = $rig->sent();
        $this->assertSame(
            ['PUT /integration/v1/patients/' . $rig->tokens->forPid(ControllerRig::PID), 'POST /integration/v1/claims/validate'],
            $sent,
            'the OmniSyn call is made whatever the amount',
        );
        $request = $rig->h->http->requests()[1];
        $json = $request->json();
        $this->assertIsArray($json);
        (new BodyAllowList())->assertValidate($json);
        $html = $response['html'] ?? null;
        $this->assertIsString($html);
        return ['json' => $json, 'body' => $request->body, 'html' => $html, 'state' => $response['state'] ?? null, 'sent' => $sent, 'key' => $request->header('idempotency-key')];
    }

    /**
     * @param array<array-key, mixed> $node
     */
    private static function hasKeyAnywhere(array $node, string $key): bool
    {
        foreach ($node as $k => $value) {
            if ($k === $key || (is_array($value) && self::hasKeyAnywhere($value, $key))) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function twoLines(): array
    {
        return [
            self::row('CPT4', '99213', '50.00', '1'),
            self::row('CPT4', '99214', '10.50', '2'),
        ];
    }

    #[Test]
    public function theSumOfPriceTimesUnitsIsSentAsAWholeJsonNumberAndNoPriceLeaves(): void
    {
        $result = $this->check(self::twoLines(), ['omnisyn_claim_type' => 'COB', 'omnisyn_gross_sgd' => '']);

        $this->assertSame('checked', $result['state']);
        $this->assertSame(71, $result['json']['gross_sgd'] ?? null);
        $this->assertSame(1, preg_match('/"gross_sgd":71[,}]/', $result['body']));
        $this->assertSame('COB', $result['json']['claim_type'] ?? null);
        foreach (['price', 'fee', 'units', 'prices', 'fees'] as $key) {
            $this->assertFalse(self::hasKeyAnywhere($result['json'], $key), 'no ' . $key . ' key in the body');
        }
        $this->assertStringNotContainsString('50.00', $result['body']);
        $this->assertStringNotContainsString('10.50', $result['body']);
    }

    #[Test]
    public function aTypedGrossWinsOverTheComputedSum(): void
    {
        $result = $this->check(self::twoLines(), ['omnisyn_claim_type' => 'COB', 'omnisyn_gross_sgd' => '100']);

        $this->assertSame(100, $result['json']['gross_sgd'] ?? null);
    }

    #[Test]
    public function aTypedZeroWinsOverPricedLines(): void
    {
        $result = $this->check(self::twoLines(), ['omnisyn_claim_type' => 'COB', 'omnisyn_gross_sgd' => '0']);

        $this->assertSame(0, $result['json']['gross_sgd'] ?? null);
        $this->assertSame(1, preg_match('/"gross_sgd":0[,}]/', $result['body']));
    }

    #[Test]
    public function aBlankClaimTypeIsNotExemptAndSendsTheComputedAmount(): void
    {
        $result = $this->check([self::row('CPT4', '99213', '12.50')], ['omnisyn_claim_type' => '', 'omnisyn_gross_sgd' => '']);

        $this->assertArrayNotHasKey('claim_type', $result['json']);
        $this->assertSame(12.5, $result['json']['gross_sgd'] ?? null);
        $this->assertSame(1, preg_match('/"gross_sgd":12\.5[,}]/', $result['body']));
    }

    #[Test]
    public function aClaimTypeThatIsNotPostedAtAllIsNotExemptEither(): void
    {
        $result = $this->check([self::row('CPT4', '99213', '12.50')]);

        $this->assertSame(12.5, $result['json']['gross_sgd'] ?? null);
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function nonExemptClaimTypeProvider(): iterable
    {
        foreach (['DAY_SURGERY', 'CDMP', 'COB', 'PRE_POST', 'WORK_INJURY', 'SOC_OUTPATIENT', 'ACUTE_GP', 'PERSONAL_ACCIDENT', 'SOC'] as $type) {
            yield $type => [$type];
        }
    }

    #[Test]
    #[DataProvider('nonExemptClaimTypeProvider')]
    public function everyClaimTypeExceptOncologyGetsTheComputedAmount(string $type): void
    {
        $result = $this->check([self::row('CPT4', '99213', '42.00')], ['omnisyn_claim_type' => $type]);

        $this->assertSame($type, $result['json']['claim_type'] ?? null);
        $this->assertSame(42, $result['json']['gross_sgd'] ?? null);
    }

    #[Test]
    public function aClaimTypeDroppedAsInvalidIsNotExempt(): void
    {
        $result = $this->check([self::row('CPT4', '99213', '42.00')], ['omnisyn_claim_type' => 'BOGUS']);

        $this->assertArrayNotHasKey('claim_type', $result['json']);
        $this->assertSame(42, $result['json']['gross_sgd'] ?? null);
    }

    #[Test]
    public function oncologyWithABlankGrossSendsNoGross(): void
    {
        $result = $this->check([self::row('CPT4', '99213', '42.00')], ['omnisyn_claim_type' => 'ONCOLOGY', 'omnisyn_gross_sgd' => '']);

        $this->assertSame('ONCOLOGY', $result['json']['claim_type'] ?? null);
        $this->assertArrayNotHasKey('gross_sgd', $result['json']);
        $this->assertStringNotContainsString('gross_sgd', $result['body']);
    }

    #[Test]
    public function theCdlSchemeWithABlankGrossAndNoClaimTypeSendsNoGross(): void
    {
        $result = $this->check(
            [self::row('CPT4', '99213', '42.00')],
            ['omnisyn_claim_type' => '', 'omnisyn_gross_sgd' => '', 'omnisyn_extra' => ['scheme' => 'CDL']],
        );

        $this->assertSame('CDL', $result['json']['scheme'] ?? null, 'the clerk scheme is still sent');
        $this->assertArrayNotHasKey('gross_sgd', $result['json']);
    }

    #[Test]
    public function aTypedGrossIsStillSentForOncology(): void
    {
        $result = $this->check([self::row('CPT4', '99213', '42.00')], ['omnisyn_claim_type' => 'ONCOLOGY', 'omnisyn_gross_sgd' => '300']);

        $this->assertSame(300, $result['json']['gross_sgd'] ?? null);
    }

    #[Test]
    public function aTypedGrossIsStillSentForCdl(): void
    {
        $result = $this->check([self::row('CPT4', '99213', '42.00')], ['omnisyn_gross_sgd' => '300', 'omnisyn_extra' => ['scheme' => 'CDL']]);

        $this->assertSame(300, $result['json']['gross_sgd'] ?? null);
    }

    #[Test]
    public function aNonCdlSchemeDoesNotExemptTheClaim(): void
    {
        $result = $this->check([self::row('CPT4', '99213', '42.00')], ['omnisyn_extra' => ['scheme' => 'CDMP']]);

        $this->assertSame(42, $result['json']['gross_sgd'] ?? null);
    }

    /**
     * @return iterable<string, array{list<array<string, mixed>>, int|float}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function whichRowsCountProvider(): iterable
    {
        yield 'a deleted row does not count' => [[
            self::row('CPT4', '99213', '10.00'),
            self::row('CPT4', '99214', '99.00', '1', ['del' => '1']),
        ], 10];
        yield 'a deleted row with an unreadable price is ignored' => [[
            self::row('CPT4', '99213', '10.00'),
            self::row('CPT4', '99214', 'abc', '1', ['del' => 'on']),
        ], 10];
        yield 'an ICD10 row does not count' => [[
            self::row('CPT4', '99213', '10.00'),
            self::row('ICD10', 'J00', '500.00'),
        ], 10];
        yield 'a lower case icd9 row does not count' => [[
            self::row('CPT4', '99213', '10.00'),
            self::row('icd9', '250.00', '500.00'),
        ], 10];
        yield 'a row priced X does not count and is not unreadable' => [[
            self::row('CPT4', '99213', '10.00'),
            self::row('CPT4', '99214', 'X'),
        ], 10];
        yield 'a billed row counts' => [[
            self::row('CPT4', '99213', '10.00'),
            self::row('CPT4', '99214', '5.00', '1', ['billed' => '1']),
        ], 15];
        yield 'missing units count as one' => [[self::row('CPT4', '99213', '2.50', null)], 2.5];
        yield 'non numeric units count as one' => [[self::row('CPT4', '99213', '2.50', 'abc')], 2.5];
        yield 'zero units count as one' => [[self::row('CPT4', '99213', '2.50', '0')], 2.5];
        yield 'negative units count as one' => [[self::row('CPT4', '99213', '2.50', '-3')], 2.5];
        yield 'units multiply' => [[self::row('CPT4', '99213', '2.50', '4')], 10];
        yield 'an empty price counts as zero' => [[
            self::row('CPT4', '99213', ''),
            self::row('CPT4', '99214', '5.00'),
        ], 5];
        yield 'a missing price counts as zero' => [[
            self::row('CPT4', '99213', null),
            self::row('CPT4', '99214', '5.00'),
        ], 5];
        yield 'a row without a code is not a row' => [[
            self::row('CPT4', '99213', '10.00'),
            self::row('CPT4', '', '70.00'),
        ], 10];
        yield 'a row without a code type is not a row' => [[
            self::row('CPT4', '99213', '10.00'),
            self::row('', '99214', '70.00'),
        ], 10];
    }

    /**
     * @param list<array<string, mixed>> $bill
     */
    #[Test]
    #[DataProvider('whichRowsCountProvider')]
    public function onlyActiveNonDiagnosisRowsAddToTheTotal(array $bill, int|float $expected): void
    {
        $result = $this->check($bill, ['omnisyn_claim_type' => 'COB']);

        $this->assertSame($expected, $result['json']['gross_sgd'] ?? null);
        $this->assertStringNotContainsString(self::UNREADABLE, $result['html']);
        $this->assertStringNotContainsString(FeeSheetMapper::NOTE_PASSTHROUGH_DROPPED, $result['html']);
    }

    /**
     * @return iterable<string, array{list<array<string, mixed>>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function allZeroProvider(): iterable
    {
        yield 'prices 0 and 0.00' => [[self::row('CPT4', '99213', '0'), self::row('CPT4', '99214', '0.00')]];
        yield 'one empty and one zero' => [[self::row('CPT4', '99213', ''), self::row('CPT4', '99214', '0.00', '3')]];
        yield 'one empty price only' => [[self::row('CPT4', '99213', '')]];
        yield 'several empty prices' => [[self::row('CPT4', '99213', ''), self::row('CPT4', '99214', ''), self::row('HCPCS', 'G0001', '', '4')]];
        yield 'every counted price is missing' => [[self::row('CPT4', '99213', null), self::row('CPT4', '99214', null)]];
        yield 'empty prices next to a deleted priced row' => [[self::row('CPT4', '99213', ''), self::row('CPT4', '99214', '9.00', '1', ['del' => '1'])]];
        yield 'empty prices next to a priced diagnosis' => [[self::row('CPT4', '99213', ''), self::row('ICD10', 'J00', '10.00')]];
        yield 'empty prices next to a row priced X' => [[self::row('CPT4', '99213', ''), self::row('CPT4', '99214', 'X')]];
    }

    /**
     * @param list<array<string, mixed>> $bill
     */
    #[Test]
    #[DataProvider('allZeroProvider')]
    public function linesThatAllPriceAtZeroOrEmptySendAnExplicitZero(array $bill): void
    {
        $result = $this->check($bill, ['omnisyn_claim_type' => 'COB']);

        $this->assertSame(0, $result['json']['gross_sgd'] ?? null);
        $this->assertSame(1, preg_match('/"gross_sgd":0[,}]/', $result['body']));
    }

    /**
     * @return iterable<string, array{list<array<string, mixed>>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function noUsableLinesProvider(): iterable
    {
        yield 'no rows at all' => [[]];
        yield 'only a diagnosis' => [[self::row('ICD10', 'J00', '10.00')]];
        yield 'only a deleted row' => [[self::row('CPT4', '99213', '10.00', '1', ['del' => '1'])]];
        yield 'only a row priced X' => [[self::row('CPT4', '99213', 'X')]];
        yield 'only rows without a code' => [[self::row('CPT4', '', '10.00')]];
        yield 'only a deleted row with an empty price' => [[self::row('CPT4', '99213', '', '1', ['del' => '1'])]];
        yield 'only a diagnosis with an empty price' => [[self::row('ICD10', 'J00', '')]];
    }

    /**
     * @param list<array<string, mixed>> $bill
     */
    #[Test]
    #[DataProvider('noUsableLinesProvider')]
    public function withNoUsableLineNothingIsSentButTheCallIsStillMade(array $bill): void
    {
        $result = $this->check($bill, ['omnisyn_claim_type' => 'COB', 'omnisyn_gross_sgd' => '']);

        $this->assertArrayNotHasKey('gross_sgd', $result['json']);
        $this->assertStringNotContainsString('gross_sgd', $result['body']);
        $this->assertSame('POST /integration/v1/claims/validate', $result['sent'][1]);
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function unreadablePriceProvider(): iterable
    {
        yield 'three decimals' => ['1.005'];
        yield 'text' => ['abc'];
        yield 'negative' => ['-1.00'];
        yield 'exponent' => ['1e2'];
        yield 'decimal comma' => ['1,50'];
    }

    #[Test]
    #[DataProvider('unreadablePriceProvider')]
    public function anUnreadablePriceOnACountedRowSendsNoGrossAndSaysSo(string $price): void
    {
        $result = $this->check(
            [self::row('CPT4', '99213', '10.00'), self::row('CPT4', '99214', $price)],
            ['omnisyn_claim_type' => 'COB', 'omnisyn_gross_sgd' => ''],
        );

        $this->assertArrayNotHasKey('gross_sgd', $result['json']);
        $this->assertStringNotContainsString('gross_sgd', $result['body']);
        $this->assertStringContainsString(self::UNREADABLE, $result['html']);
        $this->assertSame(1, substr_count($result['html'], self::UNREADABLE));
        $this->assertStringNotContainsString($price, $result['body']);
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function rejectedTypedGrossProvider(): iterable
    {
        yield 'text' => ['abc'];
        yield 'negative' => ['-5'];
        yield 'exponent' => ['1e3'];
        yield 'above the maximum' => ['100000001'];
        yield 'above the maximum with a fraction' => ['100000000.01'];
        yield 'integer overflow' => ['999999999999999999999'];
    }

    #[Test]
    #[DataProvider('rejectedTypedGrossProvider')]
    public function aRejectedTypedGrossIsNotReplacedByTheComputedTotal(string $typed): void
    {
        $result = $this->check(self::twoLines(), ['omnisyn_claim_type' => 'COB', 'omnisyn_gross_sgd' => $typed]);

        $this->assertArrayNotHasKey('gross_sgd', $result['json']);
        $this->assertStringNotContainsString('gross_sgd', $result['body']);
        $this->assertSame(1, substr_count($result['html'], FeeSheetMapper::NOTE_PASSTHROUGH_DROPPED));
    }

    /**
     * @return iterable<string, array{list<array<string, mixed>>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function hugeUnitsProvider(): iterable
    {
        yield 'price 10 times the largest integer' => [[self::row('CPT4', '99213', '10.00', '9223372036854775807')]];
        yield 'maximum price times a huge count' => [[self::row('CPT4', '99213', '100000000.00', '999999999999')]];
        yield 'two huge rows' => [[self::row('CPT4', '99213', '10.00', '9223372036854775807'), self::row('CPT4', '99214', '10.00', '9223372036854775807')]];
    }

    /**
     * @param list<array<string, mixed>> $bill
     */
    #[Test]
    #[DataProvider('hugeUnitsProvider')]
    public function aHugeUnitsValueDoesNotThrowAndSendsNoGrossWithTheFixedNote(array $bill): void
    {
        $result = $this->check($bill, ['omnisyn_claim_type' => 'COB']);

        $this->assertSame('checked', $result['state']);
        $this->assertArrayNotHasKey('gross_sgd', $result['json']);
        $this->assertStringNotContainsString('gross_sgd', $result['body']);
        $this->assertSame(1, substr_count($result['html'], FeeSheetMapper::NOTE_PASSTHROUGH_DROPPED));
    }

    #[Test]
    public function aTypedGrossStillWinsWhenAPriceIsUnreadable(): void
    {
        $result = $this->check([self::row('CPT4', '99213', 'abc')], ['omnisyn_claim_type' => 'COB', 'omnisyn_gross_sgd' => '75']);

        $this->assertSame(75, $result['json']['gross_sgd'] ?? null);
    }

    /**
     * @return iterable<string, array{list<array<string, mixed>>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function overTheMaximumProvider(): iterable
    {
        yield 'one price above the maximum' => [[self::row('CPT4', '99213', '100000000.01')]];
        yield 'units push it above the maximum' => [[self::row('CPT4', '99213', '60000000.00', '2')]];
        yield 'two rows push it above the maximum' => [[self::row('CPT4', '99213', '60000000'), self::row('CPT4', '99214', '40000000.01')]];
    }

    /**
     * @param list<array<string, mixed>> $bill
     */
    #[Test]
    #[DataProvider('overTheMaximumProvider')]
    public function aSumAboveTheMaximumIsDroppedWithTheFixedNote(array $bill): void
    {
        $result = $this->check($bill, ['omnisyn_claim_type' => 'COB']);

        $this->assertArrayNotHasKey('gross_sgd', $result['json']);
        $this->assertSame(1, substr_count($result['html'], FeeSheetMapper::NOTE_PASSTHROUGH_DROPPED));
    }

    #[Test]
    public function theTypedAndTheComputedBoundAreTheSameAmount(): void
    {
        $atBound = intdiv(BillTotal::MAX_CENTS, 100) . '.00';
        $aboveBound = intdiv(BillTotal::MAX_CENTS + 1, 100) . '.' . str_pad((string) ((BillTotal::MAX_CENTS + 1) % 100), 2, '0', STR_PAD_LEFT);

        $at = $this->check([self::row('CPT4', '99213', $atBound)], ['omnisyn_claim_type' => 'COB']);
        $above = $this->check([self::row('CPT4', '99213', $aboveBound)], ['omnisyn_claim_type' => 'COB']);

        $this->assertSame(FeeSheetMapper::MAX_GROSS, $at['json']['gross_sgd'] ?? null, 'the computed bound is the typed bound');
        $this->assertArrayNotHasKey('gross_sgd', $above['json']);
    }

    #[Test]
    public function aTypedAndAComputedGrossAtTheMaximumAreSentAndOneCentAboveIsDroppedForBoth(): void
    {
        $line = static fn (string $price): array => [self::row('CPT4', '99213', $price)];

        $typedAt = $this->check($line('1.00'), ['omnisyn_claim_type' => 'COB', 'omnisyn_gross_sgd' => '100000000']);
        $computedAt = $this->check($line('100000000.00'), ['omnisyn_claim_type' => 'COB']);
        $typedAbove = $this->check($line('1.00'), ['omnisyn_claim_type' => 'COB', 'omnisyn_gross_sgd' => '100000000.01']);
        $computedAbove = $this->check($line('100000000.01'), ['omnisyn_claim_type' => 'COB']);

        $this->assertSame(self::MAX, $typedAt['json']['gross_sgd'] ?? null);
        $this->assertSame(self::MAX, $computedAt['json']['gross_sgd'] ?? null);
        $this->assertArrayNotHasKey('gross_sgd', $typedAbove['json']);
        $this->assertArrayNotHasKey('gross_sgd', $computedAbove['json']);
    }

    #[Test]
    public function aSumExactlyAtTheMaximumIsSent(): void
    {
        $result = $this->check([self::row('CPT4', '99213', '50000000.00', '2')], ['omnisyn_claim_type' => 'COB']);

        $this->assertSame(self::MAX, $result['json']['gross_sgd'] ?? null);
        $this->assertStringNotContainsString(FeeSheetMapper::NOTE_PASSTHROUGH_DROPPED, $result['html']);
    }

    /**
     * @return iterable<string, array{list<array<string, mixed>>, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function exactCentsProvider(): iterable
    {
        yield '0.10 plus 0.20' => [[self::row('CPT4', 'A1', '0.10'), self::row('CPT4', 'A2', '0.20')], '0.3'];
        yield '0.10 three times' => [[self::row('CPT4', 'A1', '0.10', '3')], '0.3'];
        yield '19.99 three times' => [[self::row('CPT4', 'A1', '19.99', '3')], '59.97'];
        yield '1.10 three times' => [[self::row('CPT4', 'A1', '1.10', '3')], '3.3'];
        yield 'whole amounts stay integers' => [[self::row('CPT4', 'A1', '0.50'), self::row('CPT4', 'A2', '0.50')], '1'];
        yield 'a trailing zero is not kept' => [[self::row('CPT4', 'A1', '12.50')], '12.5'];
        yield 'a large amount with cents' => [[self::row('CPT4', 'A1', '1234567.89')], '1234567.89'];
    }

    /**
     * @param list<array<string, mixed>> $bill
     */
    #[Test]
    #[DataProvider('exactCentsProvider')]
    public function theTotalIsAddedInWholeCentsAndEncodedWithoutFloatNoise(array $bill, string $text): void
    {
        $result = $this->check($bill, ['omnisyn_claim_type' => 'COB']);

        $this->assertSame(1, preg_match('/"gross_sgd":([0-9.]+)[,}]/', $result['body'], $m), $result['body']);
        $this->assertSame($text, $m[1]);
        $this->assertStringNotContainsString('0000000', $result['body']);
        $this->assertStringNotContainsString('9999999', $result['body']);
    }

    #[Test]
    public function theSameFormGivesTheSameIdempotencyKeyAndADifferentTotalGivesAnotherOne(): void
    {
        $first = $this->check([self::row('CPT4', '99213', '10.00')], ['omnisyn_claim_type' => 'COB']);
        $same = $this->check([self::row('CPT4', '99213', '10.00')], ['omnisyn_claim_type' => 'COB']);
        $other = $this->check([self::row('CPT4', '99213', '10.01')], ['omnisyn_claim_type' => 'COB']);

        $this->assertNotNull($first['key']);
        $this->assertSame($first['key'], $same['key']);
        $this->assertNotSame($first['key'], $other['key']);
    }

    #[Test]
    public function aCheckStillRetriesOnceOnAnUnknownPatientWithTheSameBody(): void
    {
        $rig = new ControllerRig($this);
        $rig->h->http->enqueue(
            $rig->putOk(),
            FakeHttpClient::json(404, ['error' => 'unknown patient', 'code' => 'NOT_FOUND']),
            $rig->putOk(),
            FakeHttpClient::json(200, $rig->claim('CLEARED')),
        );

        $rig->check()->handle($rig->post(['source' => 'post', 'omnisyn_claim_type' => 'COB', 'bill' => [self::row('CPT4', '99213', '10.00')]]));

        $validates = array_values(array_filter($rig->h->http->requests(), static fn ($r): bool => $r->path === '/integration/v1/claims/validate'));
        $this->assertCount(2, $validates);
        $this->assertSame($validates[0]->body, $validates[1]->body);
        $this->assertSame(10, $validates[1]->json()['gross_sgd'] ?? null);
        $this->assertSame($validates[0]->header('idempotency-key'), $validates[1]->header('idempotency-key'));
    }
}
