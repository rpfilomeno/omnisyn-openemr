<?php

/**
 * Held-out acceptance test: a schema-driven sweep of the PHI guard.
 *
 * For every allowed key of every outgoing body a valid sample must pass; for a broad list of identity-shaped and
 * free-text key names (alone and nested in line_items) the guard must fire and nothing may be sent.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance;

require_once dirname(__DIR__) . '/Support/autoload.php';

use LogicException;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeHttpClient;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Fixtures;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Harness;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\OpenApi;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class PhiGuardSchemaSweepTest extends TestCase
{
    private const NO_SAMPLE = "\0no-sample";

    /**
     * @return list<string>
     */
    private static function phiKeys(): array
    {
        $keys = [];
        foreach (['name', 'full_name', 'first_name', 'last_name', 'patient_name', 'fname', 'lname', 'nric', 'fin', 'passport', 'ssn', 'dob', 'birth_date', 'date_of_birth', 'address', 'street', 'postal_code', 'phone', 'mobile', 'email', 'pid', 'mrn', 'policy_number', 'insurance_id', 'diagnosis_text', 'diagnosis_description', 'injury_description', 'symptoms', 'note', 'notes', 'comment', 'comments', 'free_text', 'remarks', 'narrative', 'clinical_notes', 'drug_name_free', 'physician', 'doctor_name', 'employer', 'decided_by'] as $key) {
            $keys[] = $key;
            $keys[] = strtoupper($key);
        }
        return $keys;
    }

    /**
     * @return iterable<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function phiKeyProvider(): iterable
    {
        foreach (self::phiKeys() as $key) {
            foreach (['validate', 'patient', 'event', 'line_item'] as $where) {
                yield $where . ' / ' . $key => [$where, $key];
            }
        }
    }

    #[Test]
    #[DataProvider('phiKeyProvider')]
    public function identityAndFreeTextKeysAreRefusedAndNothingIsSent(string $where, string $key): void
    {
        $h = new Harness($this);
        $h->http->setDefault(FakeHttpClient::json(200, Fixtures::claim()));
        $threw = false;
        try {
            match ($where) {
                'validate' => $h->validate([...Fixtures::validateBody(), $key => 'x']),
                'patient' => $h->putPatient('OEMR-0001', [...Fixtures::patientBody(), $key => 'x']),
                'event' => $h->postEvent([...Fixtures::eventBody(), $key => 'x'], 'oe-skip:0123456789abcdef'),
                'line_item' => $h->validate([...Fixtures::validateBody(), 'line_items' => [['type' => 'SERVICE', 'amount' => 1, $key => 'x']]]),
                default => throw new \UnexpectedValueException('unknown target ' . $where),
            };
        } catch (LogicException) {
            $threw = true;
        }
        $this->assertTrue($threw, $where . ' accepted key ' . $key);
        $this->assertSame(0, $h->http->count());
    }

    /**
     * @param array<string, mixed> $schema
     */
    private static function sample(array $schema): mixed
    {
        $schema = OpenApi::resolve($schema);
        if (isset($schema['anyOf']) && is_array($schema['anyOf'])) {
            foreach ($schema['anyOf'] as $alt) {
                $resolved = OpenApi::resolve(OpenApi::obj($alt));
                if (($resolved['type'] ?? null) !== 'null') {
                    return self::sample($resolved);
                }
            }
            return self::NO_SAMPLE;
        }
        if (array_key_exists('const', $schema)) {
            return $schema['const'];
        }
        if (isset($schema['enum']) && is_array($schema['enum'])) {
            return OpenApi::strings($schema['enum'], 'enum')[0] ?? self::NO_SAMPLE;
        }
        $rawType = $schema['type'] ?? null;
        $type = is_array($rawType) ? ($rawType[0] ?? null) : $rawType;
        $minimum = isset($schema['minimum']) && is_int($schema['minimum']) ? $schema['minimum'] : 1;
        switch ($type) {
            case 'boolean':
                return true;
            case 'integer':
            case 'number':
                return max(1, $minimum);
            case 'string':
                $pattern = isset($schema['pattern']) && is_string($schema['pattern']) ? $schema['pattern'] : '';
                if ($pattern === '') {
                    return 'x';
                }
                foreach (['AB1', 'SYN-P01', '2026-11-27', 'J06.9', 'REF-1', 'Drug1', 'LabelOne', 'ABC', 'AB-1', '2026-11-27T09:30:00.000Z', 'ONE_TWO'] as $candidate) {
                    if (preg_match('~' . str_replace('~', '\~', $pattern) . '~', $candidate) === 1) {
                        return $candidate;
                    }
                }
                return self::NO_SAMPLE;
            case 'array':
                $item = self::sample(isset($schema['items']) ? OpenApi::obj($schema['items']) : []);
                return $item === self::NO_SAMPLE ? self::NO_SAMPLE : [$item];
            case 'object':
                $out = [];
                $properties = OpenApi::obj($schema['properties'] ?? [], 'properties');
                foreach (OpenApi::strings($schema['required'] ?? [], 'required') as $required) {
                    $value = self::sample(OpenApi::obj($properties[$required] ?? null, $required));
                    if ($value === self::NO_SAMPLE) {
                        return self::NO_SAMPLE;
                    }
                    $out[$required] = $value;
                }
                return $out;
            default:
                return self::NO_SAMPLE;
        }
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function validateKeyProvider(): iterable
    {
        foreach (OpenApi::topLevelKeys(OpenApi::VALIDATE) as $key) {
            yield $key => [$key];
        }
    }

    #[Test]
    #[DataProvider('validateKeyProvider')]
    public function everyAllowedValidateKeyWithAValidSampleIsAcceptedAndSent(string $key): void
    {
        $schema = OpenApi::at(OpenApi::requestSchema(OpenApi::VALIDATE), 'properties', $key);
        $value = self::sample($schema);
        if ($value === self::NO_SAMPLE) {
            $this->fail('no sample generator for key ' . $key . ' - extend the sweep, do not skip it');
        }
        $body = [...Fixtures::validateBody(), $key => $value];
        $this->assertSame([], OpenApi::violations(OpenApi::VALIDATE, $body), 'sample for ' . $key . ' is not contract-valid');

        $h = new Harness($this);
        $h->http->setDefault(FakeHttpClient::json(200, Fixtures::claim()));
        $h->validate($body);
        $this->assertSame(1, $h->http->count(), 'the guard must not refuse an allow-listed key: ' . $key);
        $h->assertAllRequestsContractClean($this);
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function patientKeyProvider(): iterable
    {
        foreach (OpenApi::topLevelKeys(OpenApi::PATIENT) as $key) {
            yield $key => [$key];
        }
    }

    #[Test]
    #[DataProvider('patientKeyProvider')]
    public function everyAllowedPatientKeyWithAValidSampleIsAcceptedAndSent(string $key): void
    {
        $schema = OpenApi::at(OpenApi::requestSchema(OpenApi::PATIENT), 'properties', $key);
        $value = self::sample($schema);
        if ($value === self::NO_SAMPLE) {
            $this->fail('no sample generator for key ' . $key . ' - extend the sweep, do not skip it');
        }
        $body = [...Fixtures::patientBody(), $key => $value];
        $this->assertSame([], OpenApi::violations(OpenApi::PATIENT, $body), 'sample for ' . $key . ' is not contract-valid');

        $h = new Harness($this);
        $h->http->setDefault(FakeHttpClient::json(201, ['patient_token' => 'OEMR-0001', 'created' => true]));
        $h->putPatient('OEMR-0001', $body);
        $this->assertSame(1, $h->http->count(), $key);
        $h->assertAllRequestsContractClean($this);
    }
}
