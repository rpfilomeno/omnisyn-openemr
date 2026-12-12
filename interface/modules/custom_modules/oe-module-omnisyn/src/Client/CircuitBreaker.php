<?php

/**
 * Opens after consecutive outage-type failures; one probe after the cooldown.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Client;

use Psr\Clock\ClockInterface;

final readonly class CircuitBreaker
{
    public function __construct(
        private CircuitStateStore $store,
        private ClockInterface $clock,
        private int $failureThreshold,
        private int $cooldownSeconds,
    ) {
    }

    /**
     * True when a request may be sent now. While OPEN this is false, except
     * for the single probe once the cooldown has passed.
     */
    public function allowRequest(): bool
    {
        if ($this->store->get()->state === CircuitState::Closed) {
            return true;
        }
        return $this->store->claimProbe($this->now(), $this->cooldownSeconds);
    }

    public function isOpen(): bool
    {
        return $this->store->get()->state !== CircuitState::Closed;
    }

    public function recordSuccess(): void
    {
        $current = $this->store->get();
        if ($current->state === CircuitState::Closed && $current->consecutiveFailures === 0) {
            return;
        }
        $this->store->put(CircuitSnapshot::closed());
    }

    /**
     * The server answered, even if with a refusal (401, 403, a 4xx contract error). That ends a
     * half-open probe by closing the circuit; the caller still reports the refusal itself.
     * A closed circuit is left untouched.
     */
    public function recordReachable(): void
    {
        if ($this->store->get()->state === CircuitState::Closed) {
            return;
        }
        $this->store->put(CircuitSnapshot::closed());
    }

    /**
     * A failure that must not open the circuit by itself, but must end a half-open probe:
     * a non-closed circuit re-opens and restarts the cooldown, a closed one is left untouched.
     */
    public function recordProbeFailure(): void
    {
        $current = $this->store->get();
        if ($current->state === CircuitState::Closed) {
            return;
        }
        $this->store->put(new CircuitSnapshot(CircuitState::Open, $current->consecutiveFailures, $this->now(), null));
    }

    public function recordFailure(): void
    {
        // Read-modify-write on purpose: the CircuitStateStore contract has no atomic increment,
        // and a lost increment under concurrent failures only delays opening by one failure.
        // The part that must be exclusive, the half-open probe, is claimed atomically in the store.
        $current = $this->store->get();
        $now = $this->now();
        if ($current->state !== CircuitState::Closed) {
            // A failed probe re-opens the circuit and restarts the cooldown.
            $this->store->put(new CircuitSnapshot(CircuitState::Open, $current->consecutiveFailures, $now, null));
            return;
        }
        $failures = $current->consecutiveFailures + 1;
        if ($failures >= $this->failureThreshold) {
            $this->store->put(new CircuitSnapshot(CircuitState::Open, $failures, $now, null));
            return;
        }
        $this->store->put(new CircuitSnapshot(CircuitState::Closed, $failures, null, null));
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }
}
