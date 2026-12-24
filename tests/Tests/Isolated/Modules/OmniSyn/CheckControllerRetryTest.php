<?php

/**
 * CheckController: the unknown-patient re-sync and single retry, and the rule that a check request never drains other waiting events.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';

use GuzzleHttp\Psr7\Response as PsrResponse;
use OpenEMR\Modules\OmniSyn\Client\SkipReason;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ControllerRig;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeHttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class CheckControllerRetryTest extends TestCase
{
    private const PUT = 'PUT /integration/v1/patients/';
    private const VALIDATE = 'POST /integration/v1/claims/validate';
    private const EVENTS = 'POST /integration/v1/events';

    private static function notFound(): PsrResponse
    {
        return FakeHttpClient::json(404, ['error' => 'unknown patient', 'code' => 'NOT_FOUND']);
    }

    /**
     * @return array<string, mixed>
     */
    private function check(ControllerRig $rig): array
    {
        return ControllerRig::decode($rig->check()->handle($rig->checkPost(['source' => 'post'])));
    }

    private function put(ControllerRig $rig): string
    {
        return self::PUT . $rig->tokens->forPid(ControllerRig::PID);
    }

    #[Test]
    public function aUnknownPatientIsPutAgainAndValidateRetriedOnceWithTheSameBodyAndKey(): void
    {
        $rig = new ControllerRig($this);
        $rig->h->http->enqueue(
            $rig->putOk(),
            self::notFound(),
            $rig->putOk(),
            FakeHttpClient::json(200, $rig->claim('CLEARED')),
        );

        $body = $this->check($rig);

        $this->assertSame([$this->put($rig), self::VALIDATE, $this->put($rig), self::VALIDATE], $rig->sent());
        $requests = $rig->h->http->requests();
        $this->assertSame($requests[0]->body, $requests[2]->body, 'the patient body is unchanged by the re-sync');
        $this->assertNotSame('', $requests[0]->body);
        $this->assertSame($requests[1]->body, $requests[3]->body, 'the retry sends the identical validate body');
        $this->assertNotNull($requests[1]->header('idempotency-key'));
        $this->assertSame($requests[1]->header('idempotency-key'), $requests[3]->header('idempotency-key'));
        $this->assertSame('checked', $body['state']);
        $this->assertFalse($body['blocks']);
        $this->assertIsString($body['html']);
        $this->assertStringContainsString('omnisyn-pill--CLEARED', $body['html']);
        $this->assertSame([], $rig->outboxRepo->rows, 'a recovered check queues nothing');
    }

    #[Test]
    public function aSecondUnknownPatientIsAContractFaultSkipQueuedWithNoThirdValidateAndNoFurtherPut(): void
    {
        $rig = new ControllerRig($this);
        $rig->h->http->enqueue(
            $rig->putOk(),
            self::notFound(),
            $rig->putOk(),
            self::notFound(),
            ControllerRig::eventOk(),
        );

        $body = $this->check($rig);

        $this->assertSame([$this->put($rig), self::VALIDATE, $this->put($rig), self::VALIDATE, self::EVENTS], $rig->sent());
        $this->assertSame('skipped', $body['state']);
        $this->assertFalse($body['blocks']);
        $this->assertFalse($body['needs_confirm']);
        $this->assertIsString($body['html']);
        $this->assertStringContainsString('SCHEMA_MISMATCH', $body['html']);
        $this->assertStringContainsString('Contract fault', $body['html']);

        $events = $rig->outboxRepo->events();
        $this->assertCount(1, $events);
        $this->assertSame(SkipReason::SchemaMismatch, $events[0]->reason);
        $this->assertSame($rig->encounterRef(), $events[0]->encounterRef);
        $posted = $rig->h->http->requests()[4];
        $this->assertSame($events[0]->idempotencyKey, $posted->header('idempotency-key'));
        $this->assertSame('SCHEMA_MISMATCH', $posted->json()['reason'] ?? null);
    }

    /**
     * @return iterable<string, array{PsrResponse, SkipReason}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function nonUnknownPatientFailureProvider(): iterable
    {
        yield '400' => [FakeHttpClient::json(400, ['error' => 'bad', 'code' => 'VALIDATION']), SkipReason::SchemaMismatch];
        yield '422' => [FakeHttpClient::json(422, ['error' => 'bad', 'code' => 'VALIDATION']), SkipReason::SchemaMismatch];
        yield '500' => [FakeHttpClient::json(500, ['error' => 'down']), SkipReason::Http5xx];
        yield '401' => [FakeHttpClient::json(401, ['error' => 'no']), SkipReason::Http401];
        yield '403' => [FakeHttpClient::json(403, ['error' => 'no']), SkipReason::Http403];
    }

    #[Test]
    #[DataProvider('nonUnknownPatientFailureProvider')]
    public function aFailureOtherThanNotFoundNeverTriggersAResyncOrARetry(PsrResponse $failure, SkipReason $reason): void
    {
        $rig = new ControllerRig($this);
        $rig->h->http->enqueue($rig->putOk(), $failure, ControllerRig::eventOk());

        $body = $this->check($rig);

        $this->assertSame([$this->put($rig), self::VALIDATE, self::EVENTS], $rig->sent());
        $this->assertSame('skipped', $body['state']);
        $events = $rig->outboxRepo->events();
        $this->assertCount(1, $events);
        $this->assertSame($reason, $events[0]->reason);
    }

    #[Test]
    public function aSuccessfulCheckDoesNotDrainWaitingEventsAndTheBackgroundRunnerStillDeliversThem(): void
    {
        $rig = new ControllerRig($this);
        $rig->h->http->enqueue(
            $rig->putOk(),
            FakeHttpClient::json(503, ['error' => 'down']),
            FakeHttpClient::json(500, ['message' => 'events down']),
            FakeHttpClient::json(200, $rig->claim('CLEARED')),
            ControllerRig::eventOk(),
        );
        $this->assertSame('skipped', $this->check($rig)['state']);
        $this->assertFalse($rig->outboxRepo->rows[1]['recorded']);
        $firstKey = $rig->outboxRepo->rows[1]['event']->idempotencyKey;
        $rig->h->clock->advance(3600);

        $this->assertSame('checked', $this->check($rig)['state']);

        $this->assertSame([$this->put($rig), self::VALIDATE, self::EVENTS, self::VALIDATE], $rig->sent(), 'no event request in the check request');
        $this->assertFalse($rig->outboxRepo->rows[1]['recorded'], 'the waiting event is left for the background runner');
        $this->assertSame(1, $rig->outboxRepo->rows[1]['attempts']);
        $this->assertCount(1, $rig->outboxRepo->rows);

        $this->assertSame(1, $rig->runner->run());

        $this->assertSame([$this->put($rig), self::VALIDATE, self::EVENTS, self::VALIDATE, self::EVENTS], $rig->sent());
        $this->assertTrue($rig->outboxRepo->rows[1]['recorded']);
        $this->assertSame($firstKey, $rig->h->http->requests()[4]->header('idempotency-key'));
    }

    #[Test]
    public function aSkippedCheckDoesNotDrainOtherWaitingEvents(): void
    {
        $rig = new ControllerRig($this);
        $rig->h->http->enqueue(
            $rig->putOk(),
            FakeHttpClient::json(503, ['error' => 'down']),
            FakeHttpClient::json(500, ['message' => 'events down']),
            FakeHttpClient::json(503, ['error' => 'still down']),
            ControllerRig::eventOk(),
        );
        $this->assertSame('skipped', $this->check($rig)['state']);
        $rig->h->clock->advance(3600);

        $this->assertSame('skipped', $this->check($rig)['state']);

        $this->assertSame([$this->put($rig), self::VALIDATE, self::EVENTS, self::VALIDATE, self::EVENTS], $rig->sent());
        $this->assertFalse($rig->outboxRepo->rows[1]['recorded'], 'the old event is not drained by a skip');
        $this->assertSame(1, $rig->outboxRepo->rows[1]['attempts']);
        $this->assertTrue($rig->outboxRepo->rows[2]['recorded'], 'only the new skip is delivered');
    }
}
