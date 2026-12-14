<?php

/**
 * ClerkFieldParser and ClerkFields: typed values pass through, invalid ones are dropped with a note.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Clerk;

require_once __DIR__ . '/../Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Mapping\BodyAllowList;
use OpenEMR\Modules\OmniSyn\Mapping\ClerkFieldParser;
use OpenEMR\Modules\OmniSyn\Mapping\ClerkFields;
use OpenEMR\Modules\OmniSyn\Mapping\DisallowedFieldException;
use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetMapper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class ClerkFieldParserTest extends TestCase
{
    #[Test]
    public function validValuesKeepTheirTypes(): void
    {
        $result = (new ClerkFieldParser())->parse([
            'screening' => 'false',
            'named_doctor' => 'true',
            'other_payer_paid_sgd' => '2000',
            'approved_log_sgd' => '12.5',
            'mc_days' => '0',
            'scheme' => 'CDMP',
            'accident_ref' => 'PA-ACC-P01-S44',
            'exclusion' => '',
        ], []);
        $this->assertSame([], $result->notes);
        $this->assertSame(false, $result->fields->values['screening']);
        $this->assertSame(true, $result->fields->values['named_doctor']);
        $this->assertSame(2000, $result->fields->values['other_payer_paid_sgd']);
        $this->assertSame(12.5, $result->fields->values['approved_log_sgd']);
        $this->assertSame(0, $result->fields->values['mc_days']);
        $this->assertSame('PA-ACC-P01-S44', $result->fields->values['accident_ref']);
        $this->assertArrayNotHasKey('exclusion', $result->fields->values);
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function invalidProvider(): array
    {
        return [
            'enum outside list' => ['scheme', 'XYZ'],
            'boolean text' => ['screening', 'yes'],
            'negative' => ['other_payer_paid_sgd', '-1'],
            'exponent' => ['approved_log_sgd', '1e3'],
            'letters' => ['other_payer_paid_sgd', '12abc'],
            'above max' => ['other_payer_paid_sgd', '100000001'],
            'decimal whole' => ['mc_days', '1.5'],
            'above whole max' => ['light_duty_days', '367'],
            'days above max' => ['days_since_accident', '36501'],
            'token with space' => ['accident_ref', 'A B'],
            'token with slash' => ['admission_token', 'A/B'],
            'pick-list value' => ['referral', 'NOT_LISTED'],
            'nric' => ['accident_ref', 'S1234567A'],
            'nric lower' => ['admission_token', 's1234567a'],
            'digits only' => ['accident_ref', '91234567'],
            'unknown key' => ['patient_name', 'Jane'],
            'module owned key' => ['encounter_ref', 'ENC-1'],
        ];
    }

    #[Test]
    #[DataProvider('invalidProvider')]
    public function invalidValueIsDroppedWithOneNoteAndNoEcho(string $key, string $value): void
    {
        $result = (new ClerkFieldParser())->parse([$key => $value], []);
        $this->assertSame([], $result->fields->values);
        $this->assertSame([FeeSheetMapper::NOTE_PASSTHROUGH_DROPPED], $result->notes);
        $this->assertStringNotContainsString($value, implode('|', $result->notes));
    }

    #[Test]
    public function lineRowsAreNarrowed(): void
    {
        $result = (new ClerkFieldParser())->parse([], [
            ['type' => 'SERVICE', 'amount' => '100', 'code' => 'ABC-1', 'drug_name' => 'X'],
            ['type' => '', 'amount' => ''],
            ['type' => 'SERVICE', 'amount' => 'x'],
            ['type' => 'CDL_DRUG'],
        ]);
        $this->assertSame([['type' => 'SERVICE', 'amount' => 100, 'code' => 'ABC-1']], $result->fields->lineItems);
        $this->assertSame([FeeSheetMapper::NOTE_PASSTHROUGH_DROPPED], $result->notes);
    }

    #[Test]
    public function valueObjectRefusesUnvalidatedEntries(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ClerkFields(['patient_token' => 'OEMR-1']);
    }

    #[Test]
    public function allowListRefusesFreeTextLineItemKeys(): void
    {
        $this->expectException(DisallowedFieldException::class);
        (new BodyAllowList())->assertValidate(['line_items' => [['type' => 'SERVICE', 'amount' => 1, 'drug_name' => 'X']]]);
    }
}
