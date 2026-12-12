<?php

/**
 * Integration test against the OmniSyn demo API. Runs only when all three environment variables are set:
 * OMNISYN_BASE_URL, OMNISYN_INTEGRATION_ID, OMNISYN_INTEGRATION_KEY.
 *
 * Values are read from the environment only, are never written anywhere and are never put into an assertion
 * message. Only synthetic tokens (SYN-P01 for the read, a generated OEMR- token for the write) are sent.
 *
 * Covers plan acceptance criterion 48.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';

use GuzzleHttp\Client;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Harness;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\OpenApi;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\OutcomeReader;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Probe;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-integration')]
final class OmniSynIntegrationTest extends TestCase
{
    private Harness $h;

    protected function setUp(): void
    {
        $base = getenv('OMNISYN_BASE_URL');
        $id = getenv('OMNISYN_INTEGRATION_ID');
        $key = getenv('OMNISYN_INTEGRATION_KEY');
        if (!is_string($base) || $base === '' || !is_string($id) || $id === '' || !is_string($key) || $key === '') {
            // The single env gate of the OmniSyn suite: no credentials, no live calls.
            $this->markTestSkipped('Set OMNISYN_BASE_URL, OMNISYN_INTEGRATION_ID and OMNISYN_INTEGRATION_KEY to run the demo-API integration test.');
        }

        $this->h = new Harness($this, [
            'baseUrl' => $base,
            'baseUri' => $base,
            'integrationId' => $id,
            'integrationKey' => $key,
            'integrationSecret' => $key,
            'apiKey' => $key,
            'key' => $key,
            'secret' => $key,
            'timeoutMs' => 10000,
            'timeout' => 10000,
        ]);
        // Real wall-clock time and a real PSR-18 client for this test only.
        $this->h->wire->with(new Client(['timeout' => 10, 'connect_timeout' => 5, 'http_errors' => false, 'allow_redirects' => false]));
        $this->h->wire->with(new class () implements \Psr\Clock\ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable();
            }
        });
    }

    #[Test]
    public function pingReturnsOk(): void
    {
        $result = $this->h->ping();
        $this->assertTrue(Probe::get($result, 'ok'));
        $integration = Probe::get($result, 'integration');
        $this->assertIsString($integration);
        $this->assertNotSame('', $integration);
    }

    #[Test]
    public function aSyntheticScenarioIsCheckedAndDecoded(): void
    {
        $fixture = OpenApi::obj(json_decode((string) file_get_contents(__DIR__ . '/fixtures/scenario_s01.json'), true, 512, JSON_THROW_ON_ERROR), 'fixture');
        $payload = [...OpenApi::obj($fixture['payload'] ?? null, 'payload'), 'encounter_ref' => 'ENC-ITEST-' . bin2hex(random_bytes(6))];
        $expect = OpenApi::obj($fixture['expect'] ?? null, 'expect');
        $expected = OpenApi::obj($expect['settlement'] ?? null, 'expect.settlement');

        $outcome = $this->h->validate($payload);

        $this->assertSame('Checked', Probe::kind($outcome), OutcomeReader::isSkipped($outcome) ? 'skipped with reason ' . OutcomeReader::reason($outcome) : 'outcome is ' . Probe::kind($outcome));
        $this->assertSame($expect['status'] ?? null, OutcomeReader::status($outcome));
        $settlement = Probe::get(OutcomeReader::claim($outcome), 'settlement');
        $this->assertEquals($expected['total'] ?? null, Probe::get($settlement, 'total'));
        $this->assertEquals($expected['corp'] ?? null, Probe::get($settlement, 'corp'));
        $this->assertEquals($expected['cash'] ?? null, Probe::get($settlement, 'cash'));
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function scenarioProvider(): iterable
    {
        yield 'S02 blocked by the age gate' => ['scenario_s02_blocked.json'];
        yield 'S03 advisory with corrections' => ['scenario_s03_advisory.json'];
        yield 'S38 referred, held for a ruling' => ['scenario_s38_referred.json'];
        yield 'X18 unpriced, a code with no cap' => ['scenario_x18_unpriced.json'];
    }

    #[Test]
    #[DataProvider('scenarioProvider')]
    public function aSyntheticScenarioMatchesItsRecordedOutcome(string $file): void
    {
        $fixture = OpenApi::obj(json_decode((string) file_get_contents(__DIR__ . '/fixtures/' . $file), true, 512, JSON_THROW_ON_ERROR), 'fixture');
        $payload = [...OpenApi::obj($fixture['payload'] ?? null, 'payload'), 'encounter_ref' => 'ENC-ITEST-' . bin2hex(random_bytes(6))];
        $expect = OpenApi::obj($fixture['expect'] ?? null, 'expect');

        $outcome = $this->h->validate($payload);

        $this->assertSame('Checked', Probe::kind($outcome), OutcomeReader::isSkipped($outcome) ? 'skipped with reason ' . OutcomeReader::reason($outcome) : 'outcome is ' . Probe::kind($outcome));
        $claim = OutcomeReader::claim($outcome);
        $this->assertSame($expect['status'] ?? null, OutcomeReader::status($outcome));
        if (array_key_exists('blocking', $expect)) {
            $blocking = Probe::get($claim, 'blocking');
            $this->assertIsArray($blocking);
            $expectedBlocking = $expect['blocking'];
            $this->assertIsInt($expectedBlocking);
            $this->assertCount($expectedBlocking, $blocking);
        }
        if (array_key_exists('settlement_null', $expect)) {
            $nullFields = $expect['settlement_null'];
            $this->assertIsArray($nullFields);
            $settlement = Probe::get($claim, 'settlement');
            foreach ($nullFields as $field) {
                $this->assertIsString($field);
                $this->assertNull(Probe::get($settlement, $field), 'settlement ' . $field . ' is null for an unpriced claim, never 0');
            }
            $this->assertNotNull(Probe::get($claim, 'unpriced'), 'the claim carries the unpriced detail');
        }
        if (array_key_exists('corrections', $expect)) {
            $corrections = Probe::get($claim, 'corrections');
            $this->assertIsArray($corrections);
            $expectedCorrections = $expect['corrections'];
            $this->assertIsInt($expectedCorrections);
            $this->assertCount($expectedCorrections, $corrections);
        }
        if (array_key_exists('err_codes', $expect)) {
            $codes = Probe::get($claim, 'errCodes');
            $this->assertIsArray($codes);
            $this->assertIsArray($expect['err_codes']);
            $this->assertEqualsCanonicalizing($expect['err_codes'], $codes);
        }
        if (array_key_exists('settlement', $expect)) {
            $expected = OpenApi::obj($expect['settlement'], 'expect.settlement');
            $settlement = Probe::get($claim, 'settlement');
            foreach ($expected as $field => $value) {
                $this->assertEquals($value, Probe::get($settlement, $field), 'settlement ' . $field);
            }
        }
    }

    #[Test]
    public function aSyntheticPatientCanBeUpsertedThenValidated(): void
    {
        $token = 'OEMR-ITEST' . bin2hex(random_bytes(6));
        $put = $this->h->putPatient($token, ['age' => 54, 'residency' => 'SC'], $this->h->user('CLINIC_DOCTOR'));
        $this->assertSame($token, Probe::get($put, 'patientToken'));

        $outcome = $this->h->validate([
            'patient_token' => $token,
            'encounter_ref' => 'ENC-ITEST-' . bin2hex(random_bytes(6)),
            'gross_sgd' => 100,
            'tosp_codes' => ['1B'],
        ]);
        $this->assertSame('Checked', Probe::kind($outcome), OutcomeReader::isSkipped($outcome) ? 'skipped with reason ' . OutcomeReader::reason($outcome) : 'outcome is ' . Probe::kind($outcome));
    }

    #[Test]
    public function aSkippedEventIsRecordedOnceAndReplaysWithTheSameKey(): void
    {
        $ref = 'ENC-ITEST-' . bin2hex(random_bytes(6));
        $key = 'oe-skip:' . bin2hex(random_bytes(10));
        $body = [
            'kind' => 'CHECK_SKIPPED',
            'encounter_ref' => $ref,
            'reason' => 'TIMEOUT',
            'occurred_at' => gmdate('Y-m-d\TH:i:s\Z'),
        ];
        $first = $this->h->postEvent($body, $key);
        $second = $this->h->postEvent($body, $key);

        $this->assertTrue(Probe::get($first, 'recorded'));
        $this->assertTrue(Probe::get($second, 'recorded'));
        $this->assertSame(Probe::get($first, 'eventId'), Probe::get($second, 'eventId'), 'same key records once');
    }

    #[Test]
    public function aWrongKeyIsAConfigurationFaultNotAnException(): void
    {
        $wrong = new Harness($this, [
            'baseUrl' => (string) getenv('OMNISYN_BASE_URL'),
            'baseUri' => (string) getenv('OMNISYN_BASE_URL'),
            'integrationId' => (string) getenv('OMNISYN_INTEGRATION_ID'),
            'integrationKey' => 'unit-test-fake-key-not-real',
            'integrationSecret' => 'unit-test-fake-key-not-real',
            'apiKey' => 'unit-test-fake-key-not-real',
            'key' => 'unit-test-fake-key-not-real',
            'secret' => 'unit-test-fake-key-not-real',
        ]);
        $wrong->wire->with(new Client(['timeout' => 10, 'connect_timeout' => 5, 'http_errors' => false, 'allow_redirects' => false]));
        $outcome = $wrong->validate([
            'patient_token' => 'SYN-P01',
            'encounter_ref' => 'ENC-ITEST-' . bin2hex(random_bytes(6)),
        ]);
        $this->assertSame('Skipped', Probe::kind($outcome));
        $this->assertContains(OutcomeReader::reason($outcome), ['HTTP_401', 'HTTP_403']);
    }
}
