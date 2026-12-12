<?php

/**
 * Circuit breaker states driven through the client with a fake clock and an in-memory state store.
 *
 * Covers plan acceptance criterion 18 (closed, open, half-open probe, close, re-open; 401/403 never trip it).
 * The store is the module's own InMemoryCircuitStateStore, see Support/CircuitStore.php.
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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class CircuitBreakerTest extends TestCase
{
    private const THRESHOLD = 3;
    private const COOLDOWN = 30;

    private function harness(): Harness
    {
        $h = new Harness($this, [
            'circuitFailureThreshold' => self::THRESHOLD,
            'failureThreshold' => self::THRESHOLD,
            'threshold' => self::THRESHOLD,
            'circuitCooldownSeconds' => self::COOLDOWN,
            'cooldownSeconds' => self::COOLDOWN,
            'cooldown' => self::COOLDOWN,
        ]);
        return $h;
    }

    private static function fail503(): \GuzzleHttp\Psr7\Response
    {
        return FakeHttpClient::json(503, ['error' => 'down']);
    }

    private function tripOpen(Harness $h): void
    {
        for ($i = 0; $i < self::THRESHOLD; $i++) {
            $outcome = $h->validate(Fixtures::validateBody());
            $this->assertSame('HTTP_5XX', OutcomeReader::reason($outcome));
        }
        $this->assertSame(self::THRESHOLD, $h->http->count());
    }

    #[Test]
    public function belowTheThresholdEveryCallStillGoesOut(): void
    {
        $h = $this->harness();
        $h->http->setDefault(self::fail503());
        for ($i = 0; $i < self::THRESHOLD; $i++) {
            $this->assertSame('HTTP_5XX', OutcomeReader::reason($h->validate(Fixtures::validateBody())));
        }
        $this->assertSame(self::THRESHOLD, $h->http->count());
    }

    #[Test]
    public function afterTheThresholdTheNextCallIsCircuitOpenAndSendsNothing(): void
    {
        $h = $this->harness();
        $h->http->setDefault(self::fail503());
        $this->tripOpen($h);

        $outcome = $h->validate(Fixtures::validateBody());
        $this->assertSame('Skipped', Probe::kind($outcome));
        $this->assertSame('CIRCUIT_OPEN', OutcomeReader::reason($outcome));
        $this->assertSame(self::THRESHOLD, $h->http->count(), 'no new request while open');

        for ($i = 0; $i < 5; $i++) {
            $this->assertSame('CIRCUIT_OPEN', OutcomeReader::reason($h->validate(Fixtures::validateBody())));
        }
        $this->assertSame(self::THRESHOLD, $h->http->count());
    }

    #[Test]
    public function stillOpenJustBeforeTheCooldownEnds(): void
    {
        $h = $this->harness();
        $h->http->setDefault(self::fail503());
        $this->tripOpen($h);
        $h->clock->advance(self::COOLDOWN - 1);
        $this->assertSame('CIRCUIT_OPEN', OutcomeReader::reason($h->validate(Fixtures::validateBody())));
        $this->assertSame(self::THRESHOLD, $h->http->count());
    }

    #[Test]
    public function afterTheCooldownExactlyOneProbeIsSent(): void
    {
        $h = $this->harness();
        $h->http->setDefault(self::fail503());
        $this->tripOpen($h);
        $h->clock->advance(self::COOLDOWN);

        $probe = $h->validate(Fixtures::validateBody());
        $this->assertSame(self::THRESHOLD + 1, $h->http->count(), 'one probe request');
        $this->assertSame('HTTP_5XX', OutcomeReader::reason($probe), 'the probe really went out and failed');

        // A probe in flight or just failed must not let a second call through at the same instant.
        $this->assertSame('CIRCUIT_OPEN', OutcomeReader::reason($h->validate(Fixtures::validateBody())));
        $this->assertSame(self::THRESHOLD + 1, $h->http->count());
    }

    #[Test]
    public function aSuccessfulProbeClosesTheCircuit(): void
    {
        $h = $this->harness();
        $h->http->enqueue(self::fail503(), self::fail503(), self::fail503());
        $this->tripOpen($h);
        $h->clock->advance(self::COOLDOWN);
        $h->http->setDefault(FakeHttpClient::json(200, Fixtures::claim()));

        $this->assertSame('Checked', Probe::kind($h->validate(Fixtures::validateBody())));
        $this->assertSame('Checked', Probe::kind($h->validate(Fixtures::validateBody())));
        $this->assertSame('Checked', Probe::kind($h->validate(Fixtures::validateBody())));
        $this->assertSame(self::THRESHOLD + 3, $h->http->count(), 'closed again: every call is sent');
    }

    #[Test]
    public function aFailedProbeReopensAndRestartsTheCooldown(): void
    {
        $h = $this->harness();
        $h->http->setDefault(self::fail503());
        $this->tripOpen($h);
        $h->clock->advance(self::COOLDOWN);
        $h->validate(Fixtures::validateBody());
        $this->assertSame(self::THRESHOLD + 1, $h->http->count());

        $h->clock->advance(self::COOLDOWN - 1);
        $this->assertSame('CIRCUIT_OPEN', OutcomeReader::reason($h->validate(Fixtures::validateBody())));
        $this->assertSame(self::THRESHOLD + 1, $h->http->count(), 'cooldown restarted at the failed probe');

        $h->clock->advance(1);
        $h->validate(Fixtures::validateBody());
        $this->assertSame(self::THRESHOLD + 2, $h->http->count(), 'second probe after the new cooldown');
    }

    #[Test]
    public function aFailureWhileHalfOpenStoresAnOpenCircuitOpenedNowWithTheFailuresKept(): void
    {
        $clock = new \OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeClock(1_000);
        $store = new \OpenEMR\Modules\OmniSyn\Client\InMemoryCircuitStateStore();
        $breaker = new \OpenEMR\Modules\OmniSyn\Client\CircuitBreaker($store, $clock, self::THRESHOLD, self::COOLDOWN);
        $store->put(new \OpenEMR\Modules\OmniSyn\Client\CircuitSnapshot(\OpenEMR\Modules\OmniSyn\Client\CircuitState::Open, 3, 1_000, null));
        $clock->advance(self::COOLDOWN);

        $this->assertTrue($breaker->allowRequest(), 'the probe is allowed after the cooldown');
        $this->assertSame(\OpenEMR\Modules\OmniSyn\Client\CircuitState::HalfOpen, $store->get()->state);

        $clock->advance(5);
        $breaker->recordFailure();

        $snapshot = $store->get();
        $this->assertSame(\OpenEMR\Modules\OmniSyn\Client\CircuitState::Open, $snapshot->state);
        $this->assertSame(1_000 + self::COOLDOWN + 5, $snapshot->openedAt, 'the cooldown restarts at the failed probe');
        $this->assertNull($snapshot->probeStartedAt);
        $this->assertSame(3, $snapshot->consecutiveFailures);
        $this->assertTrue($breaker->isOpen());

        $clock->advance(self::COOLDOWN - 1);
        $this->assertFalse($breaker->allowRequest(), 'still cooling down');
        $clock->advance(1);
        $this->assertTrue($breaker->allowRequest(), 'a new probe once the restarted cooldown ends');
    }

    #[Test]
    public function aSuccessResetsTheConsecutiveFailureCount(): void
    {
        $h = $this->harness();
        $h->http->enqueue(self::fail503(), self::fail503(), FakeHttpClient::json(200, Fixtures::claim()), self::fail503(), self::fail503());
        for ($i = 0; $i < 5; $i++) {
            $h->validate(Fixtures::validateBody());
        }
        $h->http->setDefault(FakeHttpClient::json(200, Fixtures::claim()));
        $this->assertSame('Checked', Probe::kind($h->validate(Fixtures::validateBody())), 'two plus two failures with a success between must not open the circuit');
        $this->assertSame(6, $h->http->count());
    }

    #[Test]
    public function timeoutsAndNetworkErrorsCountTowardsOpening(): void
    {
        $h = $this->harness();
        $req = new Request('POST', 'https://omnisyn.invalid.example/integration/v1/claims/validate');
        $h->http->enqueue(
            new ConnectException('cURL error 28: Operation timed out', $req, null, ['errno' => 28]),
            new ConnectException('cURL error 6: Could not resolve host', $req, null, ['errno' => 6]),
            self::fail503(),
        );
        $this->assertSame('TIMEOUT', OutcomeReader::reason($h->validate(Fixtures::validateBody())));
        $this->assertSame('NETWORK_ERROR', OutcomeReader::reason($h->validate(Fixtures::validateBody())));
        $this->assertSame('HTTP_5XX', OutcomeReader::reason($h->validate(Fixtures::validateBody())));
        $this->assertSame('CIRCUIT_OPEN', OutcomeReader::reason($h->validate(Fixtures::validateBody())));
        $this->assertSame(3, $h->http->count());
    }

    #[Test]
    public function aSchemaMismatchOn200CountsTowardsOpening(): void
    {
        $h = $this->harness();
        $h->http->setDefault(FakeHttpClient::json(200, ['unexpected' => true]));
        for ($i = 0; $i < self::THRESHOLD; $i++) {
            $this->assertSame('SCHEMA_MISMATCH', OutcomeReader::reason($h->validate(Fixtures::validateBody())));
        }
        $this->assertSame('CIRCUIT_OPEN', OutcomeReader::reason($h->validate(Fixtures::validateBody())));
        $this->assertSame(self::THRESHOLD, $h->http->count());
    }

    /**
     * @return iterable<string, array{int, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function configFaultProvider(): iterable
    {
        yield '401' => [401, 'HTTP_401'];
        yield '403' => [403, 'HTTP_403'];
        yield '400 contract fault' => [400, 'SCHEMA_MISMATCH'];
    }

    #[Test]
    #[DataProvider('configFaultProvider')]
    public function configurationAndContractFaultsNeverOpenTheCircuit(int $status, string $reason): void
    {
        $h = $this->harness();
        $h->http->setDefault(FakeHttpClient::json($status, ['error' => 'fault']));
        $calls = self::THRESHOLD * 3;
        for ($i = 0; $i < $calls; $i++) {
            $this->assertSame($reason, OutcomeReader::reason($h->validate(Fixtures::validateBody())), 'call ' . $i);
        }
        $this->assertSame($calls, $h->http->count(), 'every call must still be sent');
    }

    #[Test]
    public function pingBypassesAnOpenCircuitAndDoesNotMoveIt(): void
    {
        $h = $this->harness();
        $h->http->setDefault(self::fail503());
        $this->tripOpen($h);

        $h->ping();
        $this->assertSame(self::THRESHOLD + 1, $h->http->count(), 'Test connection must reach the server even while open');
        $this->assertSame('CIRCUIT_OPEN', OutcomeReader::reason($h->validate(Fixtures::validateBody())), 'a failed ping does not extend or reset the breaker');
        $this->assertSame(self::THRESHOLD + 1, $h->http->count());
    }

    #[Test]
    public function whileOpenAPatientPutIsNotSent(): void
    {
        $h = $this->harness();
        $h->http->setDefault(self::fail503());
        $this->tripOpen($h);
        $h->putPatient('OEMR-0001', Fixtures::patientBody());
        $this->assertSame(self::THRESHOLD, $h->http->count());
    }
}
