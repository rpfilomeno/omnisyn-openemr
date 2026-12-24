<?php

/**
 * The time budget of one check: its arithmetic, its boundary, and what CheckController does when the budget is spent.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Client\CircuitState;
use OpenEMR\Modules\OmniSyn\Client\SkipReason;
use OpenEMR\Modules\OmniSyn\Outbox\OutboxEvent;
use OpenEMR\Modules\OmniSyn\Web\CheckBudget;
use OpenEMR\Modules\OmniSyn\Web\CheckDeadline;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ControllerRig;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeClock;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeHttpClient;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\MillisecondClock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class CheckBudgetTest extends TestCase
{
    private const PUT = 'PUT /integration/v1/patients/';
    private const VALIDATE = 'POST /integration/v1/claims/validate';
    private const EVENTS = 'POST /integration/v1/events';

    /**
     * @return iterable<string, array{int, int, int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function arithmeticProvider(): iterable
    {
        yield 'default timeout' => [3000, 9000, 19000];
        yield 'smallest setting' => [100, 300, 10300];
        yield 'largest setting' => [5000, 15000, 25000];
        yield 'one second' => [1000, 3000, 13000];
    }

    #[Test]
    #[DataProvider('arithmeticProvider')]
    public function theBudgetIsThreeCallsAndTheBrowserWaitsTenSecondsLonger(int $timeoutMs, int $total, int $abort): void
    {
        $budget = new CheckBudget(new FakeClock(), $timeoutMs);

        $this->assertSame($total, $budget->totalMs());
        $this->assertSame($abort, $budget->abortMs());
        $this->assertGreaterThan($budget->totalMs(), $budget->abortMs());
    }

    #[Test]
    public function aCallIsAllowedExactlyWhileAFullTimeoutStillFitsInTheBudget(): void
    {
        $clock = new FakeClock();
        $deadline = (new CheckBudget($clock, 3000))->start();

        $this->assertTrue($deadline->allowsCall(), 'at the start');
        $clock->advance(6);
        $this->assertTrue($deadline->allowsCall(), '6 s used + 3 s timeout = 9 s, exactly the budget');
        $clock->advance(1);
        $this->assertFalse($deadline->allowsCall(), '7 s used + 3 s timeout = 10 s is over the budget');
        $clock->advance(100);
        $this->assertFalse($deadline->allowsCall(), 'stays false');
    }

    #[Test]
    public function theBoundaryHoldsToTheMillisecond(): void
    {
        $clock = new MillisecondClock();
        $deadline = (new CheckBudget($clock, 3000))->start();

        $clock->advanceMs(5999);
        $this->assertTrue($deadline->allowsCall(), '5999 ms used');
        $clock->advanceMs(1);
        $this->assertTrue($deadline->allowsCall(), '6000 ms used');
        $clock->advanceMs(1);
        $this->assertFalse($deadline->allowsCall(), '6001 ms used');
    }

    #[Test]
    public function theBudgetScalesWithTheTimeoutSetting(): void
    {
        $clock = new FakeClock();
        $deadline = (new CheckBudget($clock, 1000))->start();

        $clock->advance(2);
        $this->assertTrue($deadline->allowsCall(), '2 s + 1 s = 3 s, the budget');
        $clock->advance(1);
        $this->assertFalse($deadline->allowsCall(), '3 s + 1 s = 4 s');
    }

    #[Test]
    public function eachStartIsMeasuredFromItsOwnMoment(): void
    {
        $clock = new FakeClock();
        $budget = new CheckBudget($clock, 3000);
        $first = $budget->start();
        $clock->advance(7);
        $second = $budget->start();

        $this->assertFalse($first->allowsCall());
        $this->assertTrue($second->allowsCall());
    }

    #[Test]
    public function aDeadlineBuiltDirectlyUsesItsStartAndBudgetAsGiven(): void
    {
        $clock = new MillisecondClock(1_800_000_010_000);

        $this->assertTrue((new CheckDeadline($clock, 1_800_000_010_000.0, 9000, 3000))->allowsCall());
        $this->assertTrue((new CheckDeadline($clock, 1_800_000_004_000.0, 9000, 3000))->allowsCall(), '6 s used');
        $this->assertFalse((new CheckDeadline($clock, 1_800_000_003_000.0, 9000, 3000))->allowsCall(), '7 s used');
        $this->assertFalse((new CheckDeadline($clock, 1_800_000_010_000.0, 2999, 3000))->allowsCall(), 'a budget smaller than one timeout');
        $this->assertTrue((new CheckDeadline($clock, 1_800_000_010_000.0, 3000, 3000))->allowsCall(), 'a budget of exactly one timeout');
    }

    #[Test]
    public function theInitPayloadExposesTheBrowserAbortTimeAndTheEncounterKey(): void
    {
        $rig = new ControllerRig($this);

        $body = ControllerRig::decode($rig->check()->handle($rig->post(['action' => 'init'])));

        $this->assertSame(19000, $body['check_timeout_ms']);
        $this->assertSame($rig->budget->abortMs(), $body['check_timeout_ms']);
        $this->assertSame($rig->encounterRef(), $body['encounter_key']);
        $this->assertNotSame('', $rig->encounterRef());
        $this->assertSame([], $rig->sent());
    }

    #[Test]
    public function theInitAbortTimeFollowsTheTimeoutSetting(): void
    {
        $rig = new ControllerRig($this, true, true, null, 5000);

        $body = ControllerRig::decode($rig->check()->handle($rig->post(['action' => 'init'])));

        $this->assertSame(25000, $body['check_timeout_ms']);
    }

    /**
     * @return iterable<string, array{int, int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function noEncounterProvider(): iterable
    {
        yield 'no encounter' => [5, 0];
        yield 'no patient' => [0, 7];
        yield 'neither' => [0, 0];
    }

    #[Test]
    #[DataProvider('noEncounterProvider')]
    public function theInitEncounterKeyIsEmptyWithoutAPatientAndEncounter(int $pid, int $encounter): void
    {
        $rig = new ControllerRig($this);
        $rig->gate->pid = $pid;
        $rig->gate->encounter = $encounter;

        $body = ControllerRig::decode($rig->check()->handle($rig->post(['action' => 'init'])));

        $this->assertSame('', $body['encounter_key']);
        $this->assertSame(19000, $body['check_timeout_ms']);
    }

    /**
     * Makes the clock jump by $seconds right after the $afterRequest-th request went out.
     */
    private function spendTimeAfter(ControllerRig $rig, int $afterRequest, int $seconds): void
    {
        $rig->h->http->afterRequest = static function (int $number) use ($rig, $afterRequest, $seconds): void {
            if ($number === $afterRequest) {
                $rig->h->clock->advance($seconds);
            }
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function runCheck(ControllerRig $rig): array
    {
        return ControllerRig::decode($rig->check()->handle($rig->checkPost(['source' => 'post'])));
    }

    private function put(ControllerRig $rig): string
    {
        return self::PUT . $rig->tokens->forPid(ControllerRig::PID);
    }

    #[Test]
    public function aBudgetSpentBeforeValidateMakesNoValidateCallAndReportsATimeoutThatIsQueuedButNotDelivered(): void
    {
        $rig = new ControllerRig($this);
        $rig->h->http->enqueue($rig->putOk());
        $this->spendTimeAfter($rig, 1, 7);

        $response = $this->runCheck($rig);

        $this->assertSame([$this->put($rig)], $rig->sent(), 'no validate and no event request');
        $this->assertSame('skipped', $response['state']);
        $this->assertFalse($response['blocks']);
        $this->assertFalse($response['needs_confirm']);
        $html = $response['html'];
        $this->assertIsString($html);
        $this->assertStringContainsString('OmniSyn: not checked', $html);
        $this->assertStringContainsString('TIMEOUT', $html);
        $this->assertStringNotContainsString('Configuration fault', $html);

        $events = $rig->outboxRepo->events();
        $this->assertCount(1, $events);
        $this->assertSame(SkipReason::Timeout, $events[0]->reason);
        $this->assertSame($rig->encounterRef(), $events[0]->encounterRef);
        $this->assertFalse($rig->outboxRepo->rows[1]['recorded']);
        $this->assertSame(0, $rig->outboxRepo->rows[1]['attempts'], 'queued, never attempted');

        $snapshot = $rig->h->store->get();
        $this->assertSame(CircuitState::Closed, $snapshot->state, 'running out of time is not an outage');
        $this->assertSame(0, $snapshot->consecutiveFailures);
    }

    #[Test]
    public function theQueuedEventIsDeliveredLaterByTheBackgroundRunner(): void
    {
        $rig = new ControllerRig($this);
        $rig->h->http->enqueue($rig->putOk(), ControllerRig::eventOk());
        $this->spendTimeAfter($rig, 1, 7);
        $this->runCheck($rig);
        $key = $rig->outboxRepo->events()[0]->idempotencyKey;

        $rig->h->http->afterRequest = null;
        $this->assertSame(1, $rig->runner->run());

        $this->assertSame([$this->put($rig), self::EVENTS], $rig->sent());
        $this->assertSame($key, $rig->h->http->requests()[1]->header('idempotency-key'));
        $this->assertTrue($rig->outboxRepo->rows[1]['recorded']);
    }

    /**
     * @return iterable<string, array{int, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function boundaryProvider(): iterable
    {
        yield '6 s used: a full timeout still fits' => [6, true];
        yield '7 s used: it does not' => [7, false];
    }

    #[Test]
    #[DataProvider('boundaryProvider')]
    public function validateIsSentExactlyWhileTheBudgetAllowsIt(int $seconds, bool $sent): void
    {
        $rig = new ControllerRig($this);
        $rig->h->http->enqueue($rig->putOk(), FakeHttpClient::json(200, $rig->claim('CLEARED')));
        $this->spendTimeAfter($rig, 1, $seconds);

        $response = $this->runCheck($rig);

        if ($sent) {
            $this->assertSame([$this->put($rig), self::VALIDATE], $rig->sent());
            $this->assertSame('checked', $response['state']);
            return;
        }
        $this->assertSame([$this->put($rig)], $rig->sent());
        $this->assertSame('skipped', $response['state']);
    }

    #[Test]
    #[DataProvider('boundaryProvider')]
    public function aSkipEndingWithTimeLeftIsDeliveredNowAndWithoutItIsOnlyQueued(int $seconds, bool $delivered): void
    {
        $rig = new ControllerRig($this);
        $rig->h->http->enqueue($rig->putOk(), FakeHttpClient::json(503, ['error' => 'down']), ControllerRig::eventOk());
        $this->spendTimeAfter($rig, 2, $seconds);

        $response = $this->runCheck($rig);

        $this->assertSame('skipped', $response['state']);
        $this->assertCount(1, $rig->outboxRepo->events());
        $this->assertSame(SkipReason::Http5xx, $rig->outboxRepo->events()[0]->reason);
        $this->assertSame($delivered, $rig->outboxRepo->rows[1]['recorded']);
        $this->assertSame($delivered ? [$this->put($rig), self::VALIDATE, self::EVENTS] : [$this->put($rig), self::VALIDATE], $rig->sent());
    }

    #[Test]
    #[DataProvider('boundaryProvider')]
    public function aPatientSyncSkipIsDeliveredNowOnlyWhileTimeIsLeft(int $seconds, bool $delivered): void
    {
        $rig = new ControllerRig($this);
        $rig->h->http->enqueue(FakeHttpClient::json(503, ['error' => 'down']), ControllerRig::eventOk());
        $this->spendTimeAfter($rig, 1, $seconds);

        $response = $this->runCheck($rig);

        $this->assertSame('skipped', $response['state']);
        $this->assertSame($delivered, $rig->outboxRepo->rows[1]['recorded']);
        $this->assertSame($delivered ? [$this->put($rig), self::EVENTS] : [$this->put($rig)], $rig->sent());
    }

    #[Test]
    public function theDeadlineIsCheckedAgainBeforeTheResyncPut(): void
    {
        $rig = new ControllerRig($this);
        $rig->h->http->enqueue($rig->putOk(), FakeHttpClient::json(404, ['error' => 'unknown patient', 'code' => 'NOT_FOUND']));
        $this->spendTimeAfter($rig, 2, 7);

        $response = $this->runCheck($rig);

        $this->assertSame([$this->put($rig), self::VALIDATE], $rig->sent(), 'no second PUT, no retry, no event');
        $this->assertSame('skipped', $response['state']);
        $html = $response['html'];
        $this->assertIsString($html);
        $this->assertStringContainsString('TIMEOUT', $html);
        $this->assertStringNotContainsString('Contract fault', $html);
        $this->assertSame([SkipReason::Timeout], array_map(static fn (OutboxEvent $e): SkipReason => $e->reason, $rig->outboxRepo->events()));
        $this->assertFalse($rig->outboxRepo->rows[1]['recorded']);
        $this->assertSame(0, $rig->outboxRepo->rows[1]['attempts']);
    }

    #[Test]
    public function theDeadlineIsCheckedAgainBeforeTheRetryValidate(): void
    {
        $rig = new ControllerRig($this);
        $rig->h->http->enqueue($rig->putOk(), FakeHttpClient::json(404, ['error' => 'unknown patient', 'code' => 'NOT_FOUND']), $rig->putOk());
        $this->spendTimeAfter($rig, 3, 7);

        $response = $this->runCheck($rig);

        $this->assertSame([$this->put($rig), self::VALIDATE, $this->put($rig)], $rig->sent(), 'the re-sync went out, the retry validate did not');
        $this->assertSame('skipped', $response['state']);
        $this->assertSame([SkipReason::Timeout], array_map(static fn (OutboxEvent $e): SkipReason => $e->reason, $rig->outboxRepo->events()));
        $this->assertFalse($rig->outboxRepo->rows[1]['recorded']);
        $this->assertSame(0, $rig->outboxRepo->rows[1]['attempts']);
    }

    #[Test]
    public function withExactlyTheBudgetLeftTheResyncAndTheRetryBothGoOut(): void
    {
        $rig = new ControllerRig($this);
        $rig->h->http->enqueue(
            $rig->putOk(),
            FakeHttpClient::json(404, ['error' => 'unknown patient', 'code' => 'NOT_FOUND']),
            $rig->putOk(),
            FakeHttpClient::json(200, $rig->claim('CLEARED')),
        );
        $this->spendTimeAfter($rig, 2, 6);

        $response = $this->runCheck($rig);

        $this->assertSame([$this->put($rig), self::VALIDATE, $this->put($rig), self::VALIDATE], $rig->sent());
        $this->assertSame('checked', $response['state']);
        $this->assertSame([], $rig->outboxRepo->rows);
    }
}
