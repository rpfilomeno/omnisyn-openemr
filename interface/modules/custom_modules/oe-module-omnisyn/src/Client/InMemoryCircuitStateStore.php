<?php

/**
 * Circuit state held in memory, for tests and single-process use.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Client;

final class InMemoryCircuitStateStore implements CircuitStateStore
{
    private CircuitSnapshot $snapshot;

    public function __construct()
    {
        $this->snapshot = CircuitSnapshot::closed();
    }

    public function get(): CircuitSnapshot
    {
        return $this->snapshot;
    }

    public function put(CircuitSnapshot $snapshot): void
    {
        $this->snapshot = $snapshot;
    }

    public function claimProbe(int $now, int $cooldownSeconds): bool
    {
        $current = $this->snapshot;
        $due = ($current->state === CircuitState::Open && ($current->openedAt ?? $now) <= $now - $cooldownSeconds)
            || ($current->state === CircuitState::HalfOpen && ($current->probeStartedAt ?? $now) <= $now - $cooldownSeconds);
        if (!$due) {
            return false;
        }
        $this->snapshot = new CircuitSnapshot(CircuitState::HalfOpen, $current->consecutiveFailures, $current->openedAt, $now);
        return true;
    }
}
