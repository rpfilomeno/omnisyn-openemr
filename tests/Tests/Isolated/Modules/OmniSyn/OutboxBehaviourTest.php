<?php

/**
 * SkippedEventOutbox and OutboxRunner on an in-memory repository: de-duplication, retry backoff schedule,
 * circuit-held rows, batch limits and the kill switch.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';

use GuzzleHttp\Psr7\Response;
use OpenEMR\Modules\OmniSyn\Auth\ActingRole;
use OpenEMR\Modules\OmniSyn\Auth\ActingUser;
use OpenEMR\Modules\OmniSyn\Client\CircuitSnapshot;
use OpenEMR\Modules\OmniSyn\Client\CircuitState;
use OpenEMR\Modules\OmniSyn\Client\Dto\Skipped;
use OpenEMR\Modules\OmniSyn\Client\IdempotencyKeyFactory;
use OpenEMR\Modules\OmniSyn\Client\SkipReason;
use OpenEMR\Modules\OmniSyn\Outbox\DeliveryResult;
use OpenEMR\Modules\OmniSyn\Outbox\OutboxRow;
use OpenEMR\Modules\OmniSyn\Outbox\OutboxRunner;
use OpenEMR\Modules\OmniSyn\Outbox\SkippedEventOutbox;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeHttpClient;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Harness;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\InMemoryOutboxRepository;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Wire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class OutboxBehaviourTest extends TestCase
{
    private Harness $h;
    private InMemoryOutboxRepository $repo;
    private SkippedEventOutbox $outbox;
    private ActingUser $user;

    protected function setUp(): void
    {
        $this->h = new Harness($this);
        $this->repo = new InMemoryOutboxRepository();
        $this->outbox = new SkippedEventOutbox($this->repo, $this->h->clientInstance(), new IdempotencyKeyFactory(), $this->h->clock, 900);
        $this->user = new ActingUser('42', ActingRole::ClinicClerk, Wire::FACILITY_TOKEN);
    }

    private function runner(bool $enabled = true, int $batch = 20): OutboxRunner
    {
        return new OutboxRunner($enabled, $this->repo, $this->outbox, $this->h->clock, $batch);
    }

    private static function eventOk(): Response
    {
        return FakeHttpClient::json(201, ['recorded' => true, 'event_id' => 'evt-1']);
    }

    private static function serverError(): Response
    {
        return FakeHttpClient::json(500, ['message' => 'down']);
    }

    #[Test]
    public function recordingQueuesAndDeliversOnceWithTheContractBody(): void
    {
        $this->h->http->enqueue(self::eventOk());

        $this->outbox->record($this->user, 'ENC-0123456789abcdef01234567', new Skipped(SkipReason::Timeout));

        $this->assertCount(1, $this->repo->events());
        $this->assertTrue($this->repo->rows[1]['recorded']);
        $request = $this->h->http->requests()[0];
        $this->assertSame('POST', $request->method);
        $this->assertSame('/integration/v1/events', $request->path);
        $this->assertSame($this->repo->events()[0]->body(), $request->json());
        $this->assertSame($this->repo->events()[0]->idempotencyKey, $request->header('idempotency-key'));
    }

    #[Test]
    public function theSameSkipRecordedAgainInTheSameInstantIsQueuedOnceAndDeliveredOnce(): void
    {
        $this->h->http->enqueue(self::eventOk());
        $skipped = new Skipped(SkipReason::Http5xx, 503);

        $this->outbox->record($this->user, 'ENC-0123456789abcdef01234567', $skipped);
        $this->outbox->record($this->user, 'ENC-0123456789abcdef01234567', $skipped);

        $this->assertCount(1, $this->repo->events());
        $this->assertCount(1, $this->h->http->requests(), 'a duplicate key is not delivered a second time');
    }

    /**
     * @return iterable<string, array{int, int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function backoffProvider(): iterable
    {
        yield 'first failure waits 60 s' => [0, 60];
        yield 'second failure waits 120 s' => [1, 120];
        yield 'third failure waits 240 s' => [2, 240];
        yield 'fourth failure waits 480 s' => [3, 480];
        yield 'fifth failure is capped at 900 s' => [4, 900];
        yield 'many failures stay capped' => [30, 900];
    }

    #[Test]
    #[DataProvider('backoffProvider')]
    public function aFailedDeliveryIsRetriedAfterTheExponentialBackoffCappedAtTheSetting(int $attemptsSoFar, int $expectedDelay): void
    {
        $event = $this->enqueueRowWithAttempts($attemptsSoFar);
        $now = $this->h->clock->timestamp();

        $result = $this->outbox->deliver($event);

        $this->assertSame(DeliveryResult::Failed, $result);
        $row = $this->repo->rows[$event->id];
        $this->assertFalse($row['recorded']);
        $this->assertSame($attemptsSoFar + 1, $row['attempts']);
        $this->assertSame(500, $row['lastStatus']);
        $this->assertSame($now + $expectedDelay, $row['next']->getTimestamp());
    }

    private function enqueueRowWithAttempts(int $attempts): OutboxRow
    {
        $this->h->http->enqueue(FakeHttpClient::json(500, ['message' => 'down']));
        $this->outbox->record($this->user, 'ENC-0123456789abcdef01234567', new Skipped(SkipReason::Timeout));
        // The first delivery above failed and counted one attempt; bring the stored count to the wanted value.
        $this->repo->reschedule(1, $attempts, $this->h->clock->now());
        $this->h->http->enqueue(self::serverError());
        $row = $this->repo->due($this->h->clock->now(), 10)[0];
        $this->assertSame($attempts, $row->attempts);
        return $row;
    }

    #[Test]
    public function aRowIsNotDueBeforeItsBackoffEnds(): void
    {
        $this->h->http->enqueue(self::serverError());
        $this->outbox->record($this->user, 'ENC-0123456789abcdef01234567', new Skipped(SkipReason::Timeout));

        $this->assertSame([], $this->repo->due($this->h->clock->now(), 10));
        $this->h->clock->advance(59);
        $this->assertSame([], $this->repo->due($this->h->clock->now(), 10));
        $this->h->clock->advance(1);
        $this->assertCount(1, $this->repo->due($this->h->clock->now(), 10));
    }

    #[Test]
    public function anOpenCircuitHoldsTheRowWithoutCountingAnAttemptOrSendingAnything(): void
    {
        $this->h->store->put(new CircuitSnapshot(CircuitState::Open, 5, $this->h->clock->timestamp(), null));

        $this->outbox->record($this->user, 'ENC-0123456789abcdef01234567', new Skipped(SkipReason::Timeout));

        $this->assertSame([], $this->h->http->requests());
        $this->assertFalse($this->repo->rows[1]['recorded']);
        $this->assertSame(0, $this->repo->rows[1]['attempts']);
        $row = $this->repo->due($this->h->clock->now(), 10)[0];
        $this->assertSame(DeliveryResult::Held, $this->outbox->deliver($row));
    }

    #[Test]
    public function theRunnerDeliversDueRowsAndCountsRecordedOnes(): void
    {
        $this->h->http->setDefault(self::serverError());
        foreach (['ENC-aaaaaaaaaaaaaaaaaaaaaaaa', 'ENC-bbbbbbbbbbbbbbbbbbbbbbbb', 'ENC-cccccccccccccccccccccccc'] as $ref) {
            $this->outbox->record($this->user, $ref, new Skipped(SkipReason::Timeout));
        }
        $this->assertCount(3, $this->repo->events());
        $this->h->clock->advance(3600);
        $before = count($this->h->http->requests());
        $this->h->http->enqueue(self::eventOk(), self::serverError(), self::eventOk());

        $recorded = $this->runner()->run();

        $this->assertSame(2, $recorded);
        $this->assertCount($before + 3, $this->h->http->requests());
        $this->assertTrue($this->repo->rows[1]['recorded']);
        $this->assertFalse($this->repo->rows[2]['recorded']);
        $this->assertTrue($this->repo->rows[3]['recorded']);
    }

    #[Test]
    public function theRunnerHonoursTheLimitAndTheBatchSize(): void
    {
        $this->h->http->setDefault(self::serverError());
        foreach (['ENC-aaaaaaaaaaaaaaaaaaaaaaaa', 'ENC-bbbbbbbbbbbbbbbbbbbbbbbb', 'ENC-cccccccccccccccccccccccc'] as $ref) {
            $this->outbox->record($this->user, $ref, new Skipped(SkipReason::Timeout));
        }
        $this->h->clock->advance(3600);
        $this->h->http->setDefault(self::eventOk());
        $before = count($this->h->http->requests());

        $this->assertSame(1, $this->runner(true, 20)->run(1));
        $this->assertCount($before + 1, $this->h->http->requests());
        $this->assertSame(2, $this->runner(true, 2)->run());
        $this->assertCount($before + 3, $this->h->http->requests());
    }

    #[Test]
    public function theRunnerStopsTheBatchAtTheFirstCircuitHeldRow(): void
    {
        $this->h->http->setDefault(self::serverError());
        foreach (['ENC-aaaaaaaaaaaaaaaaaaaaaaaa', 'ENC-bbbbbbbbbbbbbbbbbbbbbbbb'] as $ref) {
            $this->outbox->record($this->user, $ref, new Skipped(SkipReason::Timeout));
        }
        $this->h->clock->advance(3600);
        $this->h->store->put(new CircuitSnapshot(CircuitState::Open, 5, $this->h->clock->timestamp(), null));
        $before = count($this->h->http->requests());

        $this->assertSame(0, $this->runner()->run());
        $this->assertCount($before, $this->h->http->requests());
    }

    #[Test]
    public function theRunnerAsksTheClientForExactlyOneRowWhenTheFirstIsHeldAndLeavesTheRestUntouched(): void
    {
        $client = new class implements \OpenEMR\Modules\OmniSyn\Client\OmniSynClientInterface {
            public int $eventCalls = 0;

            public \OpenEMR\Modules\OmniSyn\Client\Dto\EventResult|Skipped $answer;

            public function __construct()
            {
                $this->answer = new Skipped(SkipReason::CircuitOpen);
            }

            public function ping(ActingUser $user): \OpenEMR\Modules\OmniSyn\Client\Dto\PingResult|Skipped
            {
                throw new \LogicException('unexpected');
            }

            public function putPatient(ActingUser $user, string $patientToken, array $body): \OpenEMR\Modules\OmniSyn\Client\Dto\PatientPutResult|Skipped
            {
                throw new \LogicException('unexpected');
            }

            public function validate(ActingUser $user, array $body): \OpenEMR\Modules\OmniSyn\Client\Dto\CheckOutcome
            {
                throw new \LogicException('unexpected');
            }

            public function getClaim(ActingUser $user, string $claimRef): \OpenEMR\Modules\OmniSyn\Client\Dto\ClaimResult|Skipped
            {
                throw new \LogicException('unexpected');
            }

            public function getTasks(ActingUser $user, string $claimRef): \OpenEMR\Modules\OmniSyn\Client\Dto\TasksResult|Skipped
            {
                throw new \LogicException('unexpected');
            }

            public function postSkippedEvent(ActingUser $user, array $body, string $idempotencyKey): \OpenEMR\Modules\OmniSyn\Client\Dto\EventResult|Skipped
            {
                $this->eventCalls++;
                return $this->answer;
            }
        };
        $repo = new InMemoryOutboxRepository();
        $outbox = new SkippedEventOutbox($repo, $client, new IdempotencyKeyFactory(), $this->h->clock, 900);
        $now = $this->h->clock->now();
        foreach (['ENC-aaaaaaaaaaaaaaaaaaaaaaaa', 'ENC-bbbbbbbbbbbbbbbbbbbbbbbb', 'ENC-cccccccccccccccccccccccc'] as $ref) {
            $repo->enqueue(
                new \OpenEMR\Modules\OmniSyn\Outbox\OutboxEvent($ref, SkipReason::Timeout, '2026-11-27T09:30:00.000Z', 'oe-skip:' . $ref, '42', ActingRole::ClinicClerk, Wire::FACILITY_TOKEN),
                $now,
            );
        }

        $runner = new OutboxRunner(true, $repo, $outbox, $this->h->clock, 20);

        $this->assertSame(0, $runner->run());
        $this->assertSame(1, $client->eventCalls, 'the batch stops at the first held row');
        foreach ($repo->rows as $row) {
            $this->assertFalse($row['recorded']);
            $this->assertSame(0, $row['attempts'], 'a held row is not counted as a failed attempt');
        }
    }

    #[Test]
    public function theRunnerDoesNothingWhenTheKillSwitchIsOff(): void
    {
        $this->h->http->setDefault(self::serverError());
        $this->outbox->record($this->user, 'ENC-aaaaaaaaaaaaaaaaaaaaaaaa', new Skipped(SkipReason::Timeout));
        $this->h->clock->advance(3600);
        $before = count($this->h->http->requests());
        $this->h->http->setDefault(self::eventOk());

        $this->assertSame(0, $this->runner(false)->run());
        $this->assertCount($before, $this->h->http->requests());
        $this->assertFalse($this->repo->rows[1]['recorded']);
    }

    #[Test]
    public function statsCountOnlyWaitingRowsAndShowTheLastStatus(): void
    {
        $this->h->http->enqueue(self::serverError());
        $this->outbox->record($this->user, 'ENC-aaaaaaaaaaaaaaaaaaaaaaaa', new Skipped(SkipReason::Timeout));

        $stats = $this->repo->stats();
        $this->assertSame(1, $stats->waiting);
        $this->assertSame(500, $stats->lastHttpStatus);

        $this->h->clock->advance(3600);
        $this->h->http->enqueue(self::eventOk());
        $this->runner()->run();
        $this->assertSame(0, $this->repo->stats()->waiting);
    }
}
