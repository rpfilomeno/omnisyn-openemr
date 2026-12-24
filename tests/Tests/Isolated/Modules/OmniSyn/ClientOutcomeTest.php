<?php

/**
 * Client outcomes through a fake PSR-18 client: every network or HTTP condition becomes a value.
 *
 * Covers plan acceptance criteria 14, 16, 17, 22 and the request shape of 2.6.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeHttpClient;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Fixtures;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Harness;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\OutcomeReader;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Probe;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ReferenceJwt;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Wire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class ClientOutcomeTest extends TestCase
{
    /**
     * @return iterable<string, array{callable(): (\Throwable|\Psr\Http\Message\ResponseInterface), string, ?int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function skippedConditionsProvider(): iterable
    {
        $req = static fn (): Request => new Request('POST', 'https://omnisyn.invalid.example/integration/v1/claims/validate');
        yield 'timeout' => [
            static fn (): \Throwable => new ConnectException('cURL error 28: Operation timed out after 3001 milliseconds', $req(), null, ['errno' => 28]),
            'TIMEOUT',
            null,
        ];
        yield 'dns failure' => [
            static fn (): \Throwable => new ConnectException('cURL error 6: Could not resolve host: omnisyn.invalid.example', $req(), null, ['errno' => 6]),
            'NETWORK_ERROR',
            null,
        ];
        yield 'connection refused' => [
            static fn (): \Throwable => new ConnectException('cURL error 7: Failed to connect', $req(), null, ['errno' => 7]),
            'NETWORK_ERROR',
            null,
        ];
        yield 'http 500' => [static fn (): \GuzzleHttp\Psr7\Response => FakeHttpClient::json(500, ['error' => 'x']), 'HTTP_5XX', 500];
        yield 'http 502' => [static fn (): \GuzzleHttp\Psr7\Response => FakeHttpClient::json(502, ['error' => 'x']), 'HTTP_5XX', 502];
        yield 'http 503' => [static fn (): \GuzzleHttp\Psr7\Response => FakeHttpClient::json(503, ['error' => 'x']), 'HTTP_5XX', 503];
        yield 'http 401' => [static fn (): \GuzzleHttp\Psr7\Response => FakeHttpClient::json(401, ['error' => 'x', 'code' => 'UNAUTHENTICATED']), 'HTTP_401', 401];
        yield 'http 403' => [static fn (): \GuzzleHttp\Psr7\Response => FakeHttpClient::json(403, ['error' => 'x', 'code' => 'FORBIDDEN']), 'HTTP_403', 403];
        yield '200 without status' => [
            static fn (): \GuzzleHttp\Psr7\Response => FakeHttpClient::json(200, array_diff_key(Fixtures::claim(), ['status' => true])),
            'SCHEMA_MISMATCH',
            null,
        ];
        yield '200 with unknown status' => [
            static fn (): \GuzzleHttp\Psr7\Response => FakeHttpClient::json(200, Fixtures::claim('MAYBE_OK')),
            'SCHEMA_MISMATCH',
            null,
        ];
        yield '200 with wrong type for status' => [
            static fn (): \GuzzleHttp\Psr7\Response => FakeHttpClient::json(200, Fixtures::claim('CLEARED', ['status' => ['CLEARED']])),
            'SCHEMA_MISMATCH',
            null,
        ];
        yield '200 not json' => [static fn (): \GuzzleHttp\Psr7\Response => FakeHttpClient::json(200, '<html>oops</html>'), 'SCHEMA_MISMATCH', null];
        yield '200 json array root' => [static fn (): \GuzzleHttp\Psr7\Response => FakeHttpClient::json(200, '[]'), 'SCHEMA_MISMATCH', null];
        yield '400 bad request' => [static fn (): \GuzzleHttp\Psr7\Response => FakeHttpClient::json(400, ['error' => 'bad']), 'SCHEMA_MISMATCH', 400];
        yield '422 unknown field' => [
            static fn (): \GuzzleHttp\Psr7\Response => FakeHttpClient::json(422, ['error' => 'unknown field in body: x', 'code' => 'UNKNOWN_FIELD', 'field' => 'x']),
            'SCHEMA_MISMATCH',
            422,
        ];
        yield '422 phi refused' => [
            static fn (): \GuzzleHttp\Psr7\Response => FakeHttpClient::json(422, ['error' => 'identity', 'code' => 'PHI_REFUSED']),
            'SCHEMA_MISMATCH',
            422,
        ];
        yield '404 unknown patient' => [static fn (): \GuzzleHttp\Psr7\Response => FakeHttpClient::json(404, ['error' => 'nf', 'code' => 'NOT_FOUND']), 'SCHEMA_MISMATCH', 404];
        yield '429 rate limited' => [static fn (): \GuzzleHttp\Psr7\Response => FakeHttpClient::json(429, ['error' => 'slow', 'code' => 'RATE_LIMITED']), 'NETWORK_ERROR', 429];
        yield '418 other 4xx' => [static fn (): \GuzzleHttp\Psr7\Response => FakeHttpClient::json(418, ['error' => 'tea']), 'NETWORK_ERROR', 418];
    }

    /**
     * @param callable(): (\Throwable|\Psr\Http\Message\ResponseInterface) $make
     */
    #[Test]
    #[DataProvider('skippedConditionsProvider')]
    public function everyFailureConditionIsAValueWithTheContractReason(callable $make, string $reason, ?int $status): void
    {
        $h = new Harness($this);
        $h->http->setDefault($make());

        $outcome = $h->validate(Fixtures::validateBody());

        $this->assertSame('Skipped', Probe::kind($outcome), 'no exception and no Checked for ' . $reason);
        $this->assertSame($reason, OutcomeReader::reason($outcome));
        if ($status !== null) {
            $this->assertSame($status, OutcomeReader::httpStatus($outcome));
        }
        $h->assertAllRequestsContractClean($this);
    }

    #[Test]
    public function aMissingGrossAnswerIsNeitherCheckedNorSkippedAndNamesTheField(): void
    {
        $h = new Harness($this);
        $h->http->setDefault(FakeHttpClient::json(400, ['error' => 'gross_sgd is required for this claim type', 'code' => 'VALIDATION', 'missing' => ['gross_sgd']]));

        $outcome = $h->validate(Fixtures::validateBody());

        $this->assertNotSame('Skipped', Probe::kind($outcome));
        $this->assertNotSame('Checked', Probe::kind($outcome));
        $this->assertSame('gross_sgd', Probe::get($outcome, 'field'));
        $this->assertSame(1, $h->http->count(), 'no retry');
        $h->assertAllRequestsContractClean($this);
    }

    #[Test]
    public function aMissingGrossAnswerDoesNotCountAgainstTheCircuitBreaker(): void
    {
        $h = new Harness($this);
        $h->http->setDefault(FakeHttpClient::json(400, ['error' => 'gross_sgd is required for this claim type', 'code' => 'VALIDATION', 'missing' => ['gross_sgd']]));

        for ($i = 0; $i < 10; ++$i) {
            $h->validate(Fixtures::validateBody());
        }

        $this->assertSame(0, $h->store->get()->consecutiveFailures);
        $this->assertSame(10, $h->http->count(), 'the breaker never opened, so every call went out');
    }

    #[Test]
    public function aMissingGrossAnswerIsLoggedWithItsStatusAndNeverItsBody(): void
    {
        $h = new Harness($this);
        $h->http->setDefault(FakeHttpClient::json(400, ['error' => 'SECRET-SERVER-TEXT', 'code' => 'VALIDATION', 'missing' => ['gross_sgd']]));

        $h->validate(Fixtures::validateBody());

        $log = $h->logger->dump();
        $this->assertStringContainsString('400', $log);
        $this->assertStringNotContainsString('SECRET-SERVER-TEXT', $log);
    }

    /**
     * @return iterable<string, array{\Psr\Http\Message\ResponseInterface}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function otherBadRequestProvider(): iterable
    {
        yield 'another field' => [FakeHttpClient::json(400, ['error' => 'x', 'code' => 'VALIDATION', 'missing' => ['service_date']])];
        yield 'the code is not VALIDATION' => [FakeHttpClient::json(400, ['error' => 'x', 'code' => 'NOT_VALIDATION', 'missing' => ['gross_sgd']])];
        yield 'not json' => [FakeHttpClient::json(400, 'gross_sgd is required')];
        yield 'json scalar' => [FakeHttpClient::json(400, '"gross_sgd"')];
    }

    #[Test]
    #[DataProvider('otherBadRequestProvider')]
    public function anyOther400IsStillASchemaMismatchSkip(\Psr\Http\Message\ResponseInterface $reply): void
    {
        $h = new Harness($this);
        $h->http->setDefault($reply);

        $outcome = $h->validate(Fixtures::validateBody());

        $this->assertSame('Skipped', Probe::kind($outcome));
        $this->assertSame('SCHEMA_MISMATCH', OutcomeReader::reason($outcome));
        $this->assertSame(400, OutcomeReader::httpStatus($outcome));
    }

    #[Test]
    public function aClearedResponseKeepsSettlementValuesExactlyIncludingNullAndZero(): void
    {
        $settlement = [
            'corp' => 2200,
            'subsidy' => 0,
            'ip' => null,
            'medisave' => null,
            'cash' => 0,
            'total' => 2200,
            'known_total_sgd' => 2200,
            'prevented_leakage_sgd' => 12.5,
        ];
        $h = new Harness($this);
        $h->http->enqueue(FakeHttpClient::json(200, Fixtures::claim('CLEARED', ['settlement' => $settlement])));

        $outcome = $h->validate(Fixtures::validateBody());

        $this->assertSame('Checked', Probe::kind($outcome));
        $this->assertSame('CLEARED', OutcomeReader::status($outcome));
        $decoded = Probe::get(OutcomeReader::claim($outcome), 'settlement');
        foreach ($settlement as $field => $expected) {
            $this->assertSame($expected, Probe::get($decoded, $field), 'settlement.' . $field);
        }
        $this->assertNull(Probe::get($decoded, 'ip'));
        $this->assertSame(0, Probe::get($decoded, 'cash'));
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function statusProvider(): iterable
    {
        foreach (['CLEARED', 'ADVISORY', 'BLOCKED', 'REFERRED', 'STATUTORY_OVERRIDE', 'UNPRICED'] as $status) {
            yield $status => [$status];
        }
    }

    #[Test]
    #[DataProvider('statusProvider')]
    public function everyContractStatusDecodesToChecked(string $status): void
    {
        $h = new Harness($this);
        $h->http->enqueue(FakeHttpClient::json(200, Fixtures::claim($status)));
        $outcome = $h->validate(Fixtures::validateBody());
        $this->assertSame('Checked', Probe::kind($outcome));
        $this->assertSame($status, OutcomeReader::status($outcome));
    }

    #[Test]
    public function requestShapeMatchesTheContract(): void
    {
        $h = new Harness($this);
        $h->http->enqueue(FakeHttpClient::json(200, Fixtures::claim()));
        $body = Fixtures::validateBody();
        $h->validate($body);

        $this->assertSame(1, $h->http->count());
        $r = $h->http->requests()[0];
        $this->assertSame('POST', $r->method);
        $this->assertSame('/integration/v1/claims/validate', $r->path);
        $this->assertSame(Wire::INTEGRATION_ID, $r->header('x-omnisyn-integration'));
        $this->assertStringContainsString('application/json', (string) $r->header('content-type'));
        $this->assertStringContainsString('application/json', (string) $r->header('accept'));
        $this->assertNotNull($r->header('idempotency-key'));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9._:-]{8,128}$/', (string) $r->header('idempotency-key'));
        $this->assertNotNull($r->bearer());
        $this->assertTrue(ReferenceJwt::verify((string) $r->bearer(), Wire::FAKE_KEY));
        $this->assertEquals($body, $r->json(), 'body is sent as given, with no extra keys and no value rewriting');
    }

    #[Test]
    public function allSixOperationsUseTheirContractPathMethodAndHeaders(): void
    {
        $h = new Harness($this);
        $h->http->enqueue(
            FakeHttpClient::json(200, ['ok' => true, 'integration' => Wire::INTEGRATION_ID, 'server_time' => '2026-11-27T09:30:00.000Z', 'rule_year' => '2026-11-27']),
            FakeHttpClient::json(201, ['patient_token' => 'OEMR-0001', 'created' => true]),
            FakeHttpClient::json(200, Fixtures::claim()),
            FakeHttpClient::json(200, Fixtures::claim()),
            FakeHttpClient::json(200, ['claim_ref' => 'CLM-DEMO-0001', 'tasks' => []]),
            FakeHttpClient::json(201, ['recorded' => true, 'event_id' => '1']),
        );

        $h->ping();
        $h->putPatient('OEMR-0001', Fixtures::patientBody());
        $h->validate(Fixtures::validateBody());
        $h->getClaim('CLM-DEMO-0001');
        $h->getTasks('CLM-DEMO-0001');
        $h->postEvent(Fixtures::eventBody(), 'oe-skip:0123456789abcdef');

        $seen = array_map(
            static fn ($r): string => $r->method . ' ' . $r->path . ($r->query !== '' ? '?' . $r->query : ''),
            $h->http->requests(),
        );
        $this->assertSame([
            'GET /integration/v1/ping',
            'PUT /integration/v1/patients/OEMR-0001',
            'POST /integration/v1/claims/validate',
            'GET /integration/v1/claims/CLM-DEMO-0001',
            'GET /integration/v1/tasks?claim_ref=CLM-DEMO-0001',
            'POST /integration/v1/events',
        ], $seen);

        foreach ($h->http->requests() as $r) {
            $this->assertSame(Wire::INTEGRATION_ID, $r->header('x-omnisyn-integration'));
            $this->assertNotNull($r->bearer());
        }
        $this->assertNotNull($h->http->requests()[2]->header('idempotency-key'));
        $this->assertSame('oe-skip:0123456789abcdef', $h->http->requests()[5]->header('idempotency-key'));
        $h->assertAllRequestsContractClean($this);
    }

    #[Test]
    public function aBaseUrlWithATrailingSlashStillProducesTheContractPath(): void
    {
        $h = new Harness($this, ['baseUrl' => 'https://omnisyn.invalid.example/', 'baseUri' => 'https://omnisyn.invalid.example/']);
        $h->http->enqueue(FakeHttpClient::json(200, ['ok' => true, 'integration' => 'x', 'server_time' => '2026-11-27T09:30:00.000Z', 'rule_year' => '2026-11-27']));
        $h->ping();
        $this->assertSame('/integration/v1/ping', $h->http->requests()[0]->path);
    }

    #[Test]
    public function clientNeverSendsADecisionOrAnythingOutsideTheContract(): void
    {
        $h = new Harness($this);
        $h->http->setDefault(FakeHttpClient::json(200, Fixtures::claim()));
        $h->validate(Fixtures::validateBody());
        $h->getClaim('CLM-DEMO-0001');
        $h->getTasks('CLM-DEMO-0001');
        $h->assertAllRequestsContractClean($this);
        foreach ($h->http->requests() as $r) {
            $this->assertNotSame('DELETE', $r->method);
            $this->assertNotSame('PATCH', $r->method);
        }
    }

    #[Test]
    public function aTasksResponseCarriesTasksThroughUnchanged(): void
    {
        $h = new Harness($this);
        $task = [
            'task_id' => '7',
            'task_ref' => 'TASK-DEMO-0007',
            'task_type' => 'CONFIRM_ACCIDENT',
            'state' => 'PENDING',
            'reason' => 'The accident is not yet confirmed.',
            'recommendation' => 'Ask the employer for the incident report reference.',
            'decided_by' => null,
        ];
        $h->http->enqueue(FakeHttpClient::json(200, ['claim_ref' => 'CLM-DEMO-0001', 'tasks' => [$task]]));
        $result = $h->getTasks('CLM-DEMO-0001');

        $tasks = Probe::get($result, 'tasks');
        $this->assertIsArray($tasks);
        $this->assertCount(1, $tasks);
        $this->assertSame('TASK-DEMO-0007', Probe::get($tasks[0], 'taskRef'));
        $this->assertSame('PENDING', Probe::get($tasks[0], 'state'));
    }
}
