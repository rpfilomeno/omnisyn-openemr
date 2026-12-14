<?php

/**
 * Plan omnisyn-clerk-passthrough, criteria 3, 4 and 5: nothing is defaulted or computed, every invalid typed value is
 * dropped with exactly one fixed note and never echoed, identity cannot ride along.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance;

require_once dirname(__DIR__) . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Mapping\BodyAllowList;
use OpenEMR\Modules\OmniSyn\Mapping\DisallowedFieldException;
use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetMapper;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ClerkChain;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ClerkPost;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class ClerkPassThroughNegativeTest extends TestCase
{
    private const NOTE = FeeSheetMapper::NOTE_PASSTHROUGH_DROPPED;

    private const TRI = ['screening', 'exclusion', 'panel_specialist', 'named_doctor', 'at_enrolled_clinic'];
    private const WHOLE = ['mc_days' => 366, 'light_duty_days' => 366];
    private const AMOUNTS = ['other_payer_paid_sgd', 'approved_log_sgd'];
    private const TOKENS = ['accident_ref', 'admission_token'];

    /** Enum keys with their contract values (codes.ts CDMP_CHRONICITIES, SERVICE_CLASSES, ACCIDENT_FLAGS, ACCIDENT_STATUSES, MODELLED_SCHEMES). */
    private const ENUMS = [
        'scheme' => ['CDMP', 'CDL'],
        'cdmp_chronicity' => ['SINGLE', 'COMPLEX'],
        'service_class' => ['SURGICAL', 'SPECIALIST'],
        'accident_flag' => ['NO', 'WORKPLACE', 'NON_WORKPLACE'],
        'accident_status' => ['UNCONFIRMED', 'CONFIRMED', 'DISPUTED', 'DISMISSED'],
    ];

    /** Pick-list keys with one value the fixtures use. */
    private const PICKS = ['referral' => 'POLYCLINIC', 'service' => 'SCAN', 'scan_type' => 'PLAIN_XRAY', 'service_type' => 'CONSULT'];

    /**
     * @param array<string, string> $extra
     * @param list<array<string, string>> $lines
     * @return array{body: array<string, mixed>, notes: list<string>}
     */
    private function typed(array $extra, array $lines = []): array
    {
        return ClerkChain::run(['omnisyn_extra' => $extra, 'omnisyn_lines' => $lines]);
    }

    /**
     * @param array{body: array<string, mixed>, notes: list<string>} $result
     */
    private function assertDroppedOnce(array $result, string $key, string $typed): void
    {
        $this->assertArrayNotHasKey($key, $result['body'], $key . ' = ' . var_export($typed, true) . ' must not be sent');
        $this->assertSame([self::NOTE], $result['notes'], $key . ' = ' . var_export($typed, true) . ' gives exactly one fixed note (the note is a constant, so it cannot echo the value)');
        $this->assertNotContains($typed, self::leaves($result['body']), $key . ' value is nowhere in the body');
    }

    /**
     * @return list<mixed> every scalar leaf of a nested array
     */
    private static function leaves(mixed $value): array
    {
        if (!is_array($value)) {
            return [$value];
        }
        $out = [];
        foreach ($value as $item) {
            $out = [...$out, ...self::leaves($item)];
        }
        return $out;
    }

    /**
     * @return iterable<string, array{string, string}> key, invalid typed value
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function invalidProvider(): iterable
    {
        foreach (self::TRI as $key) {
            foreach (['yes', '1', 'on', 'null'] as $typed) {
                yield $key . ' ' . $typed => [$key, $typed];
            }
        }
        foreach (self::ENUMS as $key => $values) {
            foreach (['NOT_A_VALUE', 'x y', '1e3', '-1'] as $typed) {
                yield $key . ' ' . $typed => [$key, $typed];
            }
            yield $key . ' lower case' => [$key, strtolower($values[0])];
        }
        foreach (self::PICKS as $key => $listed) {
            foreach (['NOT_IN_THE_LIST', 'has space', 'a/b', '12abc'] as $typed) {
                yield $key . ' ' . $typed => [$key, $typed];
            }
            yield $key . ' lower case' => [$key, strtolower($listed)];
        }
        foreach (self::TOKENS as $key) {
            foreach (['has space', 'a/b', '_lead', '<b>x</b>', str_repeat('A', 65)] as $typed) {
                yield $key . ' ' . $typed => [$key, $typed];
            }
        }
        foreach (self::WHOLE as $key => $max) {
            foreach (['-1', '1e3', '12abc', (string) ($max + 1), '2.5', '+5', '5 5'] as $typed) {
                yield $key . ' ' . $typed => [$key, $typed];
            }
        }
        foreach (['-1', '1e3', '12abc', '36501', '+5', '5 5', '0x1A'] as $typed) {
            yield 'days_since_accident ' . $typed => ['days_since_accident', $typed];
        }
        foreach (self::AMOUNTS as $key) {
            foreach (['-1', '1e3', '12abc', '100000001', '100000000.01', '+5', '1 000', '12,50'] as $typed) {
                yield $key . ' ' . $typed => [$key, $typed];
            }
        }
    }

    #[Test]
    #[DataProvider('invalidProvider')]
    public function anInvalidValueIsDroppedWithExactlyOneFixedNoteAndNoException(string $key, string $typed): void
    {
        $this->assertDroppedOnce($this->typed([$key => $typed]), $key, $typed);
    }

    /**
     * @return iterable<string, array{string, string, int|float}> key, accepted typed value, accepted value
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function boundaryProvider(): iterable
    {
        yield 'mc_days zero' => ['mc_days', '0', 0];
        yield 'mc_days max' => ['mc_days', '366', 366];
        yield 'light_duty_days max' => ['light_duty_days', '366', 366];
        yield 'days_since_accident zero' => ['days_since_accident', '0', 0];
        yield 'days_since_accident max' => ['days_since_accident', '36500', 36500];
        yield 'days_since_accident decimal' => ['days_since_accident', '0.5', 0.5];
        yield 'other_payer_paid_sgd zero' => ['other_payer_paid_sgd', '0', 0];
        yield 'other_payer_paid_sgd max' => ['other_payer_paid_sgd', '100000000', 100000000];
        yield 'approved_log_sgd decimal' => ['approved_log_sgd', '4800.50', 4800.5];
    }

    #[Test]
    #[DataProvider('boundaryProvider')]
    public function theContractBoundsThemselvesAreAccepted(string $key, string $typed, int|float $expected): void
    {
        $result = $this->typed([$key => $typed]);

        $this->assertSame($expected, $result['body'][$key] ?? null);
        $this->assertSame([], $result['notes']);
    }

    #[Test]
    public function aZeroAmountIsSentAsZeroAndANoIsSentAsFalse(): void
    {
        $result = $this->typed(['other_payer_paid_sgd' => '0', 'approved_log_sgd' => '0.0', 'exclusion' => 'false', 'named_doctor' => 'false']);

        $this->assertSame(0, $result['body']['other_payer_paid_sgd'] ?? null);
        $this->assertSame(0.0, $result['body']['approved_log_sgd'] ?? null);
        $this->assertFalse($result['body']['exclusion'] ?? null);
        $this->assertFalse($result['body']['named_doctor'] ?? null);
        $this->assertSame([], $result['notes']);
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function everyEnterableKeyProvider(): iterable
    {
        $keys = [...self::TRI, ...array_keys(self::ENUMS), ...array_keys(self::PICKS), ...self::TOKENS, ...array_keys(self::WHOLE), 'days_since_accident', ...self::AMOUNTS];
        foreach ($keys as $key) {
            yield $key => [$key];
        }
    }

    #[Test]
    #[DataProvider('everyEnterableKeyProvider')]
    public function anEmptyOrBlankEntryIsSimplyOmittedWithoutANote(string $key): void
    {
        foreach (['', '   ', "\t"] as $typed) {
            $result = $this->typed([$key => $typed]);
            $this->assertArrayNotHasKey($key, $result['body'], $key);
            $this->assertSame([], $result['notes'], $key);
        }
    }

    #[Test]
    public function withEveryNewFieldEmptyTheBodyIsByteIdenticalToTheBodyBuiltWithoutTheClerkFields(): void
    {
        $base = ClerkPost::fromPayload(['patient_token' => 'SYN-P01', 'tosp_codes' => ['1B', '2C'], 'primary_diagnosis' => 'K80.2 gallstones', 'claim_type' => 'ACUTE_GP', 'care_setting' => 'DAY_SURGERY', 'gross_sgd' => 2200]);
        $withoutClerk = ClerkChain::run($base, 'SYN-P01', ClerkChain::SERVICE_DATE, false);

        $empty = $base;
        foreach ([...self::TRI, ...array_keys(self::ENUMS), ...array_keys(self::PICKS), ...self::TOKENS, ...array_keys(self::WHOLE), 'days_since_accident', ...self::AMOUNTS] as $key) {
            $empty['omnisyn_extra'][$key] = '';
        }
        $empty['omnisyn_lines'] = [];
        $withEmpty = ClerkChain::run($empty);
        $blankRow = $base;
        $blankRow['omnisyn_lines'] = [['type' => '', 'amount' => '', 'code' => '', 'drug_code' => '']];
        $withBlankRow = ClerkChain::run($blankRow);

        $this->assertSame($withoutClerk['body'], $withEmpty['body']);
        $this->assertSame(json_encode(ClerkPost::canonical($withoutClerk['body'])), json_encode(ClerkPost::canonical($withEmpty['body'])), 'canonical JSON is byte identical');
        $this->assertSame($withoutClerk['notes'], $withEmpty['notes']);
        $this->assertSame([], $withEmpty['notes']);
        $this->assertSame($withoutClerk['body'], $withBlankRow['body'], 'an untouched oncology row adds nothing');
        $this->assertArrayNotHasKey('line_items', $withBlankRow['body']);
        $this->assertSame([], $withBlankRow['notes']);
        foreach (['screening', 'exclusion', 'accident_flag', 'other_payer_paid_sgd', 'mc_days', 'line_items'] as $key) {
            $this->assertArrayNotHasKey($key, $withEmpty['body'], 'no default for ' . $key);
        }
    }

    #[Test]
    public function aNotGivenTriStateNeverAppearsWhileYesAndNoAreBothSentAsTypedBooleans(): void
    {
        $result = $this->typed(['screening' => 'true', 'exclusion' => 'false', 'named_doctor' => '', 'panel_specialist' => '']);

        $this->assertTrue($result['body']['screening'] ?? null);
        $this->assertFalse($result['body']['exclusion'] ?? null);
        $this->assertArrayNotHasKey('named_doctor', $result['body']);
        $this->assertArrayNotHasKey('panel_specialist', $result['body']);
    }

    #[Test]
    public function oneBadEntryDoesNotStopTheGoodOnesAndIdenticalNotesAreListedOnce(): void
    {
        $result = $this->typed(['screening' => 'true', 'mc_days' => '-3', 'scheme' => 'NOPE', 'light_duty_days' => '7']);

        $this->assertTrue($result['body']['screening'] ?? null);
        $this->assertSame(7, $result['body']['light_duty_days'] ?? null);
        $this->assertArrayNotHasKey('mc_days', $result['body']);
        $this->assertArrayNotHasKey('scheme', $result['body']);
        $this->assertSame([self::NOTE], $result['notes'], 'two identical drops are listed once (notes are de-duplicated)');
    }

    // ---- line rows ------------------------------------------------------------------------------------------

    /**
     * @return iterable<string, array{array<string, string>, string}> row, the typed text that must not leak
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function badRowProvider(): iterable
    {
        yield 'type outside the enum' => [['type' => 'DRUG', 'amount' => '10'], 'DRUG'];
        yield 'lower case type' => [['type' => 'service', 'amount' => '10'], 'service'];
        yield 'negative amount' => [['type' => 'SERVICE', 'amount' => '-10'], '-10'];
        yield 'exponent amount' => [['type' => 'SERVICE', 'amount' => '1e3'], '1e3'];
        yield 'text amount' => [['type' => 'SERVICE', 'amount' => '12abc'], '12abc'];
        yield 'amount over the maximum' => [['type' => 'SERVICE', 'amount' => '100000001'], '100000001'];
        yield 'code with a space' => [['type' => 'SERVICE', 'amount' => '10', 'code' => 'has space'], 'has space'];
        yield 'drug code with a slash' => [['type' => 'SERVICE', 'amount' => '10', 'drug_code' => 'a/b'], 'a/b'];
        yield 'code shaped like an NRIC' => [['type' => 'SERVICE', 'amount' => '10', 'code' => 'S1234567A'], 'S1234567A'];
    }

    /**
     * @param array<string, string> $row
     */
    #[Test]
    #[DataProvider('badRowProvider')]
    public function aBadOncologyRowIsNeverSentAndSaysSo(array $row, string $leak): void
    {
        $result = $this->typed([], [$row]);

        $this->assertNotContains($leak, self::leaves($result['body']), 'the bad value is not in the body');
        $this->assertNotSame([], $result['notes'], 'the clerk is told');
        $this->assertSame(array_fill(0, count($result['notes']), self::NOTE), $result['notes']);
        $this->assertSame([], array_filter((array) ($result['body']['line_items'] ?? []), static fn (mixed $item): bool => is_array($item) && ($item['amount'] ?? null) === null), 'no half-built row');
    }

    #[Test]
    public function aSingleBadRowValueGivesExactlyOneNote(): void
    {
        $result = $this->typed([], [['type' => 'NOPE', 'amount' => '10']]);

        $this->assertSame([self::NOTE], $result['notes']);
    }

    #[Test]
    public function moreRowsThanTheContractAllowsAreNeverAllSent(): void
    {
        $rows = array_fill(0, 51, ['type' => 'SERVICE', 'amount' => '1']);
        $result = $this->typed([], $rows);

        $this->assertLessThanOrEqual(50, count((array) ($result['body']['line_items'] ?? [])));
        $this->assertNotSame([], $result['notes']);
    }

    #[Test]
    public function fiftyRowsAreAccepted(): void
    {
        $rows = array_fill(0, 50, ['type' => 'SERVICE', 'amount' => '1']);
        $result = $this->typed([], $rows);

        $this->assertCount(50, (array) ($result['body']['line_items'] ?? []));
        $this->assertSame([], $result['notes']);
    }

    // ---- criterion 5: identity ---------------------------------------------------------------------------------

    /**
     * @return iterable<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function identityValueProvider(): iterable
    {
        foreach (self::TOKENS as $key) {
            foreach (['S1234567A', 's1234567a', 'S1234567a', 'F7654321N', 'G0000001X', '91234567', 'A12345678', 'ACC1234567-1'] as $typed) {
                yield $key . ' ' . $typed => [$key, $typed];
            }
        }
    }

    #[Test]
    #[DataProvider('identityValueProvider')]
    public function anNricShapedOrPhoneShapedReferenceIsDropped(string $key, string $typed): void
    {
        $this->assertDroppedOnce($this->typed([$key => $typed]), $key, $typed);
    }

    /**
     * @return iterable<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function legitimateReferenceProvider(): iterable
    {
        foreach (self::TOKENS as $key) {
            foreach (['PA-ACC-P01-S44', 'WICA-P06-WRIST', 'OMN-EP-ADM-2026-001', 'WICA-P06-CHRONIC', 'PA-ACC-1234'] as $typed) {
                yield $key . ' ' . $typed => [$key, $typed];
            }
        }
    }

    /**
     * A reference token with an allowed prefix and short digit runs (at most six digits in a row) is not identity and is sent as typed. A run of
     * seven or more digits is refused, see identityValueProvider.
     */
    #[Test]
    #[DataProvider('legitimateReferenceProvider')]
    public function aReferenceTokenWithOnlyShortDigitRunsIsSentAsTyped(string $key, string $typed): void
    {
        $result = $this->typed([$key => $typed]);

        $this->assertSame($typed, $result['body'][$key] ?? null);
        $this->assertSame([], $result['notes']);
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function identityKeyProvider(): iterable
    {
        foreach (['patient_name', 'nric', 'screening_label', 'injury_description', 'patient_token', 'encounter_ref', 'tosp_codes'] as $key) {
            yield $key => [$key];
        }
    }

    #[Test]
    #[DataProvider('identityKeyProvider')]
    public function anIdentityOrModuleOwnedKeyPostedInTheClerkArrayIsDroppedWithTheNote(string $key): void
    {
        $post = ClerkPost::fromPayload(['patient_token' => 'SYN-P01', 'tosp_codes' => ['1B']]);
        $baseline = ClerkChain::run($post);
        $post['omnisyn_extra'][$key] = 'Tan Wei Ming';
        $result = ClerkChain::run($post);

        $this->assertSame($baseline['body'], $result['body'], $key . ' never reaches the body');
        $this->assertSame([self::NOTE], $result['notes']);
        $this->assertStringNotContainsString('Tan Wei Ming', (string) json_encode($result['body']));
        $this->assertStringNotContainsString('Tan Wei Ming', implode('|', $result['notes']));
    }

    #[Test]
    public function anUnknownKeyInTheClerkArrayIsDroppedWithTheNote(): void
    {
        $result = $this->typed(['definitely_not_a_key' => 'x']);

        $this->assertArrayNotHasKey('definitely_not_a_key', $result['body']);
        $this->assertSame([self::NOTE], $result['notes']);
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function refusedLineKeyProvider(): iterable
    {
        foreach (ClerkPost::REFUSED_LINE_KEYS as $key) {
            yield $key => [$key];
        }
    }

    #[Test]
    #[DataProvider('refusedLineKeyProvider')]
    public function aLineItemCarryingAFreeTextKeyFailsTheAllowListWhenPutInABody(string $key): void
    {
        $this->expectException(DisallowedFieldException::class);

        (new BodyAllowList())->assertValidate(['patient_token' => 'SYN-P01', 'line_items' => [['type' => 'SERVICE', 'amount' => 5, $key => 'Pembrolizumab']]]);
    }

    #[Test]
    #[DataProvider('refusedLineKeyProvider')]
    public function theParserDropsAFreeTextRowKeyWithTheNote(string $key): void
    {
        $result = $this->typed([], [['type' => 'SERVICE', 'amount' => '5', $key => 'Pembrolizumab']]);

        $this->assertStringNotContainsString('Pembrolizumab', (string) json_encode($result['body']));
        $this->assertStringNotContainsString($key, (string) json_encode($result['body']));
        $this->assertContains(self::NOTE, $result['notes']);
    }

    #[Test]
    public function theSendableLineItemKeysPassTheAllowListAndTheContractListStaysWhole(): void
    {
        (new BodyAllowList())->assertValidate(['patient_token' => 'SYN-P01', 'line_items' => [['type' => 'SERVICE', 'amount' => 5, 'code' => 'C-1', 'drug_code' => 'D-1']]]);
        $this->assertSame(['type', 'drug_name', 'drug_code', 'code', 'cancer_type', 'indication', 'amount'], (new \ReflectionClassConstant(BodyAllowList::class, 'LINE_ITEM'))->getValue(), 'LINE_ITEM stays the contract copy');
        foreach (['patient_name', 'nric'] as $key) {
            $this->assertNotContains($key, BodyAllowList::VALIDATE);
            $this->assertNotContains($key, BodyAllowList::PATIENT);
        }
    }
}
