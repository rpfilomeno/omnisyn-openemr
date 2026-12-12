<?php

/**
 * Half-open probes and events: an answer of any kind ends a probe, event failures never open the validate circuit, and an open circuit holds events back.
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
use OpenEMR\Modules\OmniSyn\Client\CircuitBreaker;
use OpenEMR\Modules\OmniSyn\Client\CircuitSnapshot;
use OpenEMR\Modules\OmniSyn\Client\CircuitState;
use OpenEMR\Modules\OmniSyn\Client\InMemoryCircuitStateStore;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeClock;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeHttpClient;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Fixtures;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Harness;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\OutcomeReader;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Probe;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class CircuitProbeContractTest extends TestCase
{
    private const THRESHOLD = 3;
    private const COOLDOWN = 30;
    private const KEY = 'oe-skip:0123456789abcdef';

    private function harness(): Harness
    {
        return new Harness($this, [
            'circuitFailureThreshold' => self::THRESHOLD,
            'failureThreshold' => self::THRESHOLD,
            'threshold' => self::THRESHOLD,
            'circuitCooldownSeconds' => self::COOLDOWN,
            'cooldownSeconds' => self::COOLDOWN,
            'cooldown' => self::COOLDOWN,
        ]);
    }

    private static function fail503(): \GuzzleHttp\Psr7\Response
    {
        return FakeHttpClient::json(503, ['error' => 'down']);
    }

    private function tripOpen(Harness $h): void
    {
        $h->http->enqueue(self::fail503(), self::fail503(), self::fail503());
        for ($i = 0; $i < self::THRESHOLD; $i++) {
            $this->assertSame('HTTP_5XX', OutcomeReader::reason($h->validate(Fixtures::validateBody())));
        }
        $this->assertSame(CircuitState::Open, $h->store->get()->state);
    }

    private function breaker(InMemoryCircuitStateStore $store, FakeClock $clock): CircuitBreaker
    {
        return new CircuitBreaker($store, $clock, self::THRESHOLD, self::COOLDOWN);
    }

    #[Test]
    public function recordReachableClosesANonClosedCircuitAndLeavesAClosedOneAlone(): void
    {
        $clock = new FakeClock(1_000);
        $store = new InMemoryCircuitStateStore();
        $breaker = $this->breaker($store, $clock);

        $store->put(new CircuitSnapshot(CircuitState::Closed, 2, null, null));
        $breaker->recordReachable();
        $this->assertEquals(new CircuitSnapshot(CircuitState::Closed, 2, null, null), $store->get(), 'a closed circuit keeps its failure count');

        $store->put(new CircuitSnapshot(CircuitState::Open, 3, 900, null));
        $breaker->recordReachable();
        $this->assertEquals(CircuitSnapshot::closed(), $store->get());

        $store->put(new CircuitSnapshot(CircuitState::HalfOpen, 3, 900, 1_000));
        $breaker->recordReachable();
        $this->assertEquals(CircuitSnapshot::closed(), $store->get());
    }

    #[Test]
    public function recordProbeFailureReopensANonClosedCircuitNowAndLeavesAClosedOneAlone(): void
    {
        $clock = new FakeClock(1_000);
        $store = new InMemoryCircuitStateStore();
        $breaker = $this->breaker($store, $clock);

        $store->put(new CircuitSnapshot(CircuitState::Closed, 2, null, null));
        $breaker->recordProbeFailure();
        $this->assertEquals(new CircuitSnapshot(CircuitState::Closed, 2, null, null), $store->get(), 'no failure is counted and nothing opens');

        $store->put(new CircuitSnapshot(CircuitState::HalfOpen, 3, 900, 990));
        $breaker->recordProbeFailure();
        $this->assertEquals(new CircuitSnapshot(CircuitState::Open, 3, 1_000, null), $store->get(), 'open again, cooldown restarts now, failures kept');

        $clock->advance(10);
        $store->put(new CircuitSnapshot(CircuitState::Open, 3, 900, null));
        $breaker->recordProbeFailure();
        $this->assertEquals(new CircuitSnapshot(CircuitState::Open, 3, 1_010, null), $store->get());
    }

    /**
     * @return iterable<string, array{int, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function answeredProvider(): iterable
    {
        yield '401' => [401, 'HTTP_401'];
        yield '403' => [403, 'HTTP_403'];
        yield '400' => [400, 'SCHEMA_MISMATCH'];
        yield '422' => [422, 'SCHEMA_MISMATCH'];
        yield '404' => [404, 'SCHEMA_MISMATCH'];
    }

    #[Test]
    #[DataProvider('answeredProvider')]
    public function aRefusalAnsweringAHalfOpenProbeClosesTheCircuitButStillReturnsTheSameSkip(int $status, string $reason): void
    {
        $h = $this->harness();
        $this->tripOpen($h);
        $h->clock->advance(self::COOLDOWN);
        $h->http->enqueue(FakeHttpClient::json($status, ['error' => 'refused']));

        $outcome = $h->validate(Fixtures::validateBody());

        $this->assertSame('Skipped', Probe::kind($outcome));
        $this->assertSame($reason, OutcomeReader::reason($outcome));
        $this->assertSame($status, OutcomeReader::httpStatus($outcome));
        $this->assertEquals(CircuitSnapshot::closed(), $h->store->get(), 'the server answered, so the probe is over');

        $sent = $h->http->count();
        $h->http->enqueue(FakeHttpClient::json(200, Fixtures::claim()));
        $this->assertSame('Checked', Probe::kind($h->validate(Fixtures::validateBody())), 'the next call goes out');
        $this->assertSame($sent + 1, $h->http->count());
    }

    #[Test]
    public function aRefusalOnAClosedCircuitDoesNotResetTheFailureCount(): void
    {
        $h = $this->harness();
        $h->http->enqueue(self::fail503(), self::fail503(), FakeHttpClient::json(401, ['error' => 'no']), self::fail503());

        $h->validate(Fixtures::validateBody());
        $h->validate(Fixtures::validateBody());
        $this->assertSame(2, $h->store->get()->consecutiveFailures);
        $this->assertSame('HTTP_401', OutcomeReader::reason($h->validate(Fixtures::validateBody())));
        $this->assertEquals(new CircuitSnapshot(CircuitState::Closed, 2, null, null), $h->store->get());

        $h->validate(Fixtures::validateBody());
        $this->assertSame(CircuitState::Open, $h->store->get()->state, 'the third outage in a row still opens it');
    }

    /**
     * @return iterable<string, array{\Closure(): (\Psr\Http\Message\ResponseInterface|\Throwable)}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function eventFailureProvider(): iterable
    {
        $request = new Request('POST', 'https://omnisyn.invalid.example/integration/v1/events');
        yield 'HTTP 500' => [static fn (): \Psr\Http\Message\ResponseInterface => FakeHttpClient::json(500, ['error' => 'boom'])];
        yield 'HTTP 503' => [static fn (): \Psr\Http\Message\ResponseInterface => FakeHttpClient::json(503, ['error' => 'down'])];
        yield 'timeout' => [static fn (): \Throwable => new ConnectException('cURL error 28: Operation timed out', $request, null, ['errno' => 28])];
        yield 'network error' => [static fn (): \Throwable => new ConnectException('cURL error 6: Could not resolve host', $request, null, ['errno' => 6])];
        yield 'unreadable 201' => [static fn (): \Psr\Http\Message\ResponseInterface => FakeHttpClient::json(201, ['unexpected' => true])];
        yield 'HTTP 429' => [static fn (): \Psr\Http\Message\ResponseInterface => FakeHttpClient::json(429, ['error' => 'slow down'])];
    }

    /**
     * @param \Closure(): (\Psr\Http\Message\ResponseInterface|\Throwable) $failure
     */
    #[Test]
    #[DataProvider('eventFailureProvider')]
    public function failedEventsNeverCountTowardsOpeningTheValidateCircuit(\Closure $failure): void
    {
        $h = $this->harness();
        $calls = self::THRESHOLD * 3;
        for ($i = 0; $i < $calls; $i++) {
            $h->http->enqueue($failure());
            $outcome = $h->postEvent(Fixtures::eventBody(), self::KEY);
            $this->assertSame('Skipped', Probe::kind($outcome));
            $this->assertNotSame('CIRCUIT_OPEN', OutcomeReader::reason($outcome), 'event ' . $i . ' is still sent');
        }

        $this->assertSame($calls, $h->http->count());
        $this->assertEquals(CircuitSnapshot::closed(), $h->store->get());
        $h->http->enqueue(FakeHttpClient::json(200, Fixtures::claim()));
        $this->assertSame('Checked', Probe::kind($h->validate(Fixtures::validateBody())));
    }

    #[Test]
    public function anEventFailureOnAClosedCircuitDoesNotAddToTheValidateFailureCount(): void
    {
        $h = $this->harness();
        $h->http->enqueue(self::fail503(), self::fail503(), self::fail503(), self::fail503());

        $h->validate(Fixtures::validateBody());
        $h->validate(Fixtures::validateBody());
        $h->postEvent(Fixtures::eventBody(), self::KEY);
        $h->postEvent(Fixtures::eventBody(), self::KEY);

        $this->assertEquals(new CircuitSnapshot(CircuitState::Closed, 2, null, null), $h->store->get());
    }

    #[Test]
    public function anOpenCircuitHoldsEventsBackWithoutSendingAnything(): void
    {
        $h = $this->harness();
        $this->tripOpen($h);
        $sent = $h->http->count();

        $outcome = $h->postEvent(Fixtures::eventBody(), self::KEY);

        $this->assertSame('Skipped', Probe::kind($outcome));
        $this->assertSame('CIRCUIT_OPEN', OutcomeReader::reason($outcome));
        $this->assertSame($sent, $h->http->count());
        $this->assertSame(CircuitState::Open, $h->store->get()->state);
    }

    #[Test]
    public function aSuccessfulEventDuringAHalfOpenProbeClosesTheCircuit(): void
    {
        $h = $this->harness();
        $this->tripOpen($h);
        $h->clock->advance(self::COOLDOWN);
        $h->http->enqueue(FakeHttpClient::json(201, ['recorded' => true, 'event_id' => '1']));

        $outcome = $h->postEvent(Fixtures::eventBody(), self::KEY);

        $this->assertSame('EventResult', Probe::kind($outcome));
        $this->assertEquals(CircuitSnapshot::closed(), $h->store->get());
    }

    #[Test]
    public function aSuccessfulEventOnAClosedCircuitDoesNotResetTheValidateFailureCount(): void
    {
        $h = $this->harness();
        $h->http->enqueue(self::fail503(), self::fail503(), FakeHttpClient::json(201, ['recorded' => true, 'event_id' => '1']), self::fail503());

        $h->validate(Fixtures::validateBody());
        $h->validate(Fixtures::validateBody());
        $this->assertSame('EventResult', Probe::kind($h->postEvent(Fixtures::eventBody(), self::KEY)));
        $this->assertEquals(new CircuitSnapshot(CircuitState::Closed, 2, null, null), $h->store->get());

        $h->validate(Fixtures::validateBody());
        $this->assertSame(CircuitState::Open, $h->store->get()->state, 'two outages, an event, then the third outage: still opens');
    }

    #[Test]
    public function aFailedEventDuringAHalfOpenProbeReopensTheCircuitAndRestartsTheCooldown(): void
    {
        $h = $this->harness();
        $this->tripOpen($h);
        $h->clock->advance(self::COOLDOWN);
        $h->http->enqueue(self::fail503());

        $outcome = $h->postEvent(Fixtures::eventBody(), self::KEY);

        $this->assertSame('HTTP_5XX', OutcomeReader::reason($outcome));
        $snapshot = $h->store->get();
        $this->assertSame(CircuitState::Open, $snapshot->state);
        $this->assertSame($h->clock->timestamp(), $snapshot->openedAt, 'the cooldown restarts at the failed probe');
        $this->assertNull($snapshot->probeStartedAt);
        $this->assertSame(self::THRESHOLD, $snapshot->consecutiveFailures);

        $sent = $h->http->count();
        $h->clock->advance(self::COOLDOWN - 1);
        $this->assertSame('CIRCUIT_OPEN', OutcomeReader::reason($h->validate(Fixtures::validateBody())));
        $this->assertSame($sent, $h->http->count());
        $h->clock->advance(1);
        $h->http->enqueue(FakeHttpClient::json(200, Fixtures::claim()));
        $this->assertSame('Checked', Probe::kind($h->validate(Fixtures::validateBody())), 'a new probe after the restarted cooldown');
    }

    #[Test]
    public function aRefusalToAnEventDuringAHalfOpenProbeClosesTheCircuit(): void
    {
        $h = $this->harness();
        $this->tripOpen($h);
        $h->clock->advance(self::COOLDOWN);
        $h->http->enqueue(FakeHttpClient::json(403, ['error' => 'no']));

        $outcome = $h->postEvent(Fixtures::eventBody(), self::KEY);

        $this->assertSame('HTTP_403', OutcomeReader::reason($outcome));
        $this->assertEquals(CircuitSnapshot::closed(), $h->store->get());
    }
}
