<?php

/**
 * FeeSheetMapper: only allow-listed keys, only sourced values, nothing rewritten, nothing computed.
 *
 * Covers plan acceptance criteria 25 to 27 (mapper side) and the gap decisions of plan section 3 and 9.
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
use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetLine;
use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetMapper;
use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetSnapshot;
use OpenEMR\Modules\OmniSyn\Mapping\MappingResult;
use OpenEMR\Modules\OmniSyn\Mapping\PatientTokenFactory;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeHttpClient;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Fixtures;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Harness;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\OpenApi;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Wire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class FeeSheetMapperTest extends TestCase
{
    private const PATIENT_TOKEN = 'OEMR-0123456789abcdef01234567';
    private const PID = 987654;
    private const ENCOUNTER = 555000111;
    private const MAPPED_KEYS = ['patient_token', 'encounter_ref', 'service_date', 'facility_id', 'tosp_codes', 'primary_diagnosis'];

    /**
     * @param list<array{0: string, 1: string}> $lines [code_type, code]
     * @param list<string> $tospTypes
     */
    private function map(array $lines, array $tospTypes = ['TOSP']): MappingResult
    {
        $built = [];
        foreach ($lines as [$type, $code]) {
            $built[] = new FeeSheetLine($type, $code, '', 1, '');
        }
        $snapshot = new FeeSheetSnapshot(self::PID, self::ENCOUNTER, '2026-11-27', 5, $built);
        $mapper = new FeeSheetMapper(
            new PatientTokenFactory(Wire::FAKE_SALT, 'default', [self::PID => self::PATIENT_TOKEN]),
            new EncounterRefFactory(Wire::FAKE_SALT, 'default'),
            new FacilityTokenFactory(Wire::FAKE_SALT, 'default'),
            new BodyAllowList(),
            $tospTypes,
        );
        return $mapper->map($snapshot);
    }

    #[Test]
    public function mapsTheSourcedKeysAndNothingOutsideTheContract(): void
    {
        $result = $this->map([['TOSP', '1B'], ['TOSP', '2C'], ['ICD10', 'J06.9']]);
        $out = $result->body;

        $this->assertSame(self::PATIENT_TOKEN, $out['patient_token']);
        $this->assertMatchesRegularExpression(OpenApi::regex('Ref'), $this->str($out, 'encounter_ref'));
        $this->assertStringStartsWith('ENC-', $this->str($out, 'encounter_ref'));
        $this->assertMatchesRegularExpression(OpenApi::regex('Code'), $this->str($out, 'facility_id'));
        $this->assertStringStartsWith('FAC-', $this->str($out, 'facility_id'));
        $this->assertSame('2026-11-27', $out['service_date']);
        $this->assertSame(['1B', '2C'], $out['tosp_codes']);
        $this->assertSame('J06.9', $out['primary_diagnosis']);
        $this->assertSame([], $result->notes);
        $this->assertSame([], OpenApi::violations(OpenApi::VALIDATE, $out));
        $this->assertSame([], array_diff(array_keys($out), OpenApi::topLevelKeys(OpenApi::VALIDATE)));
    }

    /**
     * @param array<string, mixed> $body
     */
    private function str(array $body, string $key): string
    {
        $value = $body[$key] ?? null;
        $this->assertIsString($value, $key);
        return $value;
    }

    #[Test]
    public function aKeyWithNoSourceIsAbsentNeverNullZeroOrEmpty(): void
    {
        $out = $this->map([['TOSP', '1B'], ['ICD10', 'J06.9']])->body;

        $unexpected = array_diff(array_keys($out), self::MAPPED_KEYS);
        $this->assertSame([], array_values($unexpected), 'keys without a source must not be set: ' . implode(', ', $unexpected));
        foreach (['gross_sgd', 'claim_type', 'care_setting', 'line_items', 'accident_flag', 'scheme', 'pa_policy_id', 'secondary_pa_policy_id', 'named_doctor', 'referral'] as $key) {
            $this->assertArrayNotHasKey($key, $out);
        }
        foreach ($out as $key => $value) {
            $this->assertNotNull($value, $key . ' is null');
            $this->assertNotSame('', $value, $key . ' is an empty string');
        }
    }

    #[Test]
    public function everySchemaKeyWithoutASourceIsAbsentFromTheOutput(): void
    {
        $out = $this->map([['TOSP', '1B'], ['ICD10', 'J06.9']])->body;
        $noSource = array_diff(OpenApi::topLevelKeys(OpenApi::VALIDATE), self::MAPPED_KEYS, ['gross_sgd', 'claim_type', 'care_setting']);
        $this->assertGreaterThan(40, count($noSource));
        foreach ($noSource as $key) {
            $this->assertArrayNotHasKey($key, $out, $key);
        }
    }

    #[Test]
    public function feesAndIdentifiersFromTheSnapshotNeverLeak(): void
    {
        // A fee-sheet line carries no money field at all, so no fee can reach the body.
        $properties = array_map(static fn (\ReflectionProperty $p): string => $p->getName(), (new \ReflectionClass(FeeSheetLine::class))->getProperties());
        $this->assertSame(['codeType', 'code', 'modifier', 'units', 'justify'], $properties);

        $out = $this->map([['TOSP', '1B'], ['ICD10', 'J06.9']])->body;
        $json = json_encode($out, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString((string) self::PID, $json, 'the pid is never sent');
        $this->assertStringNotContainsString((string) self::ENCOUNTER, $json, 'the raw encounter number is never sent');
    }

    #[Test]
    public function onlyTheConfiguredCodeTypesFeedTosp(): void
    {
        $out = $this->map([['CPT4', '99213'], ['TOSP', '1B'], ['HCPCS', 'J1234'], ['TOSP', '2C']])->body;
        $this->assertSame(['1B', '2C'], $out['tosp_codes']);
    }

    #[Test]
    public function withNoTospCodeTypeConfiguredTospCodesAreOmitted(): void
    {
        $out = $this->map([['TOSP', '1B']], [])->body;
        $this->assertArrayNotHasKey('tosp_codes', $out);
    }

    #[Test]
    public function moreThanTwentyCodesOmitsTheFieldInsteadOfTruncating(): void
    {
        $lines = [];
        for ($i = 1; $i <= 21; $i++) {
            $lines[] = ['TOSP', 'C' . $i];
        }
        $result = $this->map($lines);
        $this->assertArrayNotHasKey('tosp_codes', $result->body);
        $this->assertSame([FeeSheetMapper::NOTE_TOO_MANY_CODES], $result->notes);

        $twenty = $this->map(array_slice($lines, 0, 20))->body;
        $this->assertIsArray($twenty['tosp_codes']);
        $this->assertCount(20, $twenty['tosp_codes']);
    }

    #[Test]
    public function aFreeTextValueInACodeFieldIsDroppedNotRewritten(): void
    {
        $result = $this->map([
            ['TOSP', '1B'],
            ['TOSP', 'patient complains of chest pain'],
            ['TOSP', 'Tan Wei Ming'],
            ['TOSP', '2C'],
            ['TOSP', '../../etc'],
        ]);
        $out = $result->body;
        $this->assertSame(['1B', '2C'], $out['tosp_codes']);
        $this->assertSame(array_fill(0, 3, FeeSheetMapper::NOTE_CODE_DROPPED), $result->notes);
        $json = strtolower(json_encode($out, JSON_THROW_ON_ERROR));
        foreach (['chest', 'complains', 'tan', 'wei', 'ming', 'etc'] as $fragment) {
            $this->assertStringNotContainsString($fragment, $json, 'fragment of dropped free text survived: ' . $fragment);
        }
        $this->assertStringNotContainsString('chest', strtolower(implode(' ', $result->notes)), 'a note never echoes the dropped value');
    }

    #[Test]
    public function primaryDiagnosisIsSentOnlyWhenExactlyOneDiagnosisCodeExists(): void
    {
        $one = $this->map([['TOSP', '1B'], ['ICD10', 'J06.9']])->body;
        $this->assertSame('J06.9', $one['primary_diagnosis'], 'the code only, never a description');

        $two = $this->map([['TOSP', '1B'], ['ICD10', 'J06.9'], ['ICD10', 'I10']])->body;
        $this->assertArrayNotHasKey('primary_diagnosis', $two);

        $none = $this->map([['TOSP', '1B']])->body;
        $this->assertArrayNotHasKey('primary_diagnosis', $none);
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function validDiagnosisProvider(): iterable
    {
        yield 'with decimal' => ['K80.2'];
        yield 'three characters' => ['E11'];
        yield 'four decimals' => ['S72.0012'];
    }

    #[Test]
    #[DataProvider('validDiagnosisProvider')]
    public function aDiagnosisCodeInTheContractShapeIsSent(string $code): void
    {
        $this->assertSame($code, $this->map([['TOSP', '1B'], ['ICD10', $code]])->body['primary_diagnosis']);
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function invalidDiagnosisProvider(): iterable
    {
        yield 'free text' => ['patient has gallstones'];
        yield 'a name' => ['Tan Wei Ming'];
        yield 'lowercase letter' => ['k80.2'];
        yield 'one digit only' => ['K8'];
        yield 'four digits before the point' => ['K802'];
        yield 'empty decimal' => ['K80.'];
        yield 'five decimals' => ['K80.12345'];
        yield 'trailing text' => ['K80.2 extra'];
        yield 'leading text' => ['x K80.2'];
        yield 'trailing newline' => ["K80.2\n"];
    }

    #[Test]
    #[DataProvider('invalidDiagnosisProvider')]
    public function aDiagnosisValueBreakingThePatternIsNeverSent(string $code): void
    {
        $result = $this->map([['TOSP', '1B'], ['ICD10', $code]]);

        $this->assertArrayNotHasKey('primary_diagnosis', $result->body);
        $this->assertStringNotContainsString($code, json_encode($result->body, JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function aMappedBodyIsAcceptedByTheClientGuardAndSentUnchanged(): void
    {
        $body = $this->map([['TOSP', '1B'], ['ICD10', 'J06.9']])->body;
        $h = new Harness($this);
        $h->http->enqueue(FakeHttpClient::json(200, Fixtures::claim()));
        $h->validate($body);
        $this->assertSame(1, $h->http->count());
        $this->assertEquals($body, $h->http->requests()[0]->json());
        $h->assertAllRequestsContractClean($this);
    }
}
