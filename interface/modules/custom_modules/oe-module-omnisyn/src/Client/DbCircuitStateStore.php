<?php

/**
 * Circuit state kept in one omnisyn_circuit row.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Client;

use OpenEMR\Common\Database\QueryUtils;

final class DbCircuitStateStore implements CircuitStateStore
{
    public function get(): CircuitSnapshot
    {
        $rows = QueryUtils::fetchRecords(
            <<<'SQL'
            SELECT
                state,
                consecutive_failures,
                opened_at,
                probe_started_at
            FROM omnisyn_circuit
            WHERE id = 1
            SQL
        );
        $row = $rows[0] ?? null;
        if (!is_array($row)) {
            return CircuitSnapshot::closed();
        }
        $state = CircuitState::tryFrom(is_string($row['state'] ?? null) ? $row['state'] : '') ?? CircuitState::Closed;
        return new CircuitSnapshot(
            $state,
            $this->toInt($row['consecutive_failures'] ?? 0) ?? 0,
            $this->toInt($row['opened_at'] ?? null),
            $this->toInt($row['probe_started_at'] ?? null),
        );
    }

    public function put(CircuitSnapshot $snapshot): void
    {
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            INSERT INTO omnisyn_circuit (
                id, state, consecutive_failures, opened_at, probe_started_at
            )
            VALUES (1, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
            state = VALUES (state),
            consecutive_failures = VALUES (consecutive_failures),
            opened_at = VALUES (opened_at),
            probe_started_at = VALUES (probe_started_at)
            SQL,
            [$snapshot->state->value, $snapshot->consecutiveFailures, $snapshot->openedAt, $snapshot->probeStartedAt]
        );
    }

    public function claimProbe(int $now, int $cooldownSeconds): bool
    {
        $cutoff = $now - $cooldownSeconds;
        // Each claimer stamps its own random token. Two claimers in the same second share
        // probe_started_at, so only the token tells them apart; the UPDATE's row count is not
        // trusted either (the connection's counting mode changes what it reports).
        $token = bin2hex(random_bytes(16));
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            UPDATE omnisyn_circuit
            SET state = 'HALF_OPEN', probe_started_at = ?, probe_token = ?
            WHERE
                id = 1
                AND (
                    (state = 'OPEN' AND opened_at <= ?)
                    OR (state = 'HALF_OPEN' AND probe_started_at <= ?)
                )
            SQL,
            [$now, $token, $cutoff, $cutoff]
        );
        $stored = QueryUtils::fetchSingleValue(
            <<<'SQL'
            SELECT probe_token FROM omnisyn_circuit
            WHERE id = 1 AND state = 'HALF_OPEN'
            SQL,
            'probe_token'
        );
        return is_string($stored) && hash_equals($token, $stored);
    }

    private function toInt(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
