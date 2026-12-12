<?php

/**
 * Outbox rows in omnisyn_outbox.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Outbox;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\OmniSyn\Auth\ActingRole;
use OpenEMR\Modules\OmniSyn\Client\SkipReason;
use OpenEMR\Modules\OmniSyn\SystemClock;
use Psr\Clock\ClockInterface;

final readonly class OutboxRepository implements OutboxRepositoryInterface
{
    private const FORMAT = 'Y-m-d H:i:s';
    private const STALE_AFTER = '-24 hours';

    public function __construct(private ClockInterface $clock = new SystemClock())
    {
    }

    public function enqueue(OutboxEvent $event, \DateTimeImmutable $now): ?int
    {
        if ($this->idByKey($event->idempotencyKey) !== null) {
            // Already queued: the runner owns its delivery.
            return null;
        }
        $stamp = $now->format(self::FORMAT);
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            INSERT IGNORE INTO omnisyn_outbox (
                encounter_ref,
                reason,
                occurred_at,
                idempotency_key,
                actor_user_id,
                actor_role,
                facility_token, attempts, next_attempt_at, created_at
            )
            VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?, ?)
            SQL,
            [
                $event->encounterRef,
                $event->reason->value,
                $event->occurredAt,
                $event->idempotencyKey,
                $event->actorUserId,
                $event->actorRole->value,
                $event->facilityToken,
                $stamp,
                $stamp,
            ]
        );
        // The row is looked up by its unique key; neither the affected-row count nor the
        // last insert id is trusted. A racing writer that won the insert yields the same id,
        // and a repeated delivery is harmless because the Idempotency-Key is the same.
        return $this->idByKey($event->idempotencyKey);
    }

    private function idByKey(string $idempotencyKey): ?int
    {
        $id = QueryUtils::fetchSingleValue(
            <<<'SQL'
            SELECT id FROM omnisyn_outbox
            WHERE idempotency_key = ?
            SQL,
            'id',
            [$idempotencyKey]
        );
        return is_numeric($id) ? (int) $id : null;
    }

    public function due(\DateTimeImmutable $now, int $limit): array
    {
        $rows = QueryUtils::fetchRecords(
            <<<'SQL'
            SELECT
                id,
                encounter_ref,
                reason,
                occurred_at,
                idempotency_key,
                actor_user_id,
                actor_role,
                facility_token,
                attempts,
                last_http_status
            FROM omnisyn_outbox
            WHERE recorded_at IS NULL AND next_attempt_at <= ?
            ORDER BY id ASC
            SQL . ' LIMIT ' . max(0, $limit),
            [$now->format(self::FORMAT)]
        );
        $out = [];
        foreach ($rows as $row) {
            $reason = SkipReason::tryFrom(is_string($row['reason'] ?? null) ? $row['reason'] : '');
            $role = ActingRole::tryFrom(is_string($row['actor_role'] ?? null) ? $row['actor_role'] : '');
            if ($reason === null || $role === null) {
                continue;
            }
            $status = $row['last_http_status'] ?? null;
            $out[] = new OutboxRow(
                $this->intValue($row['id'] ?? null),
                new OutboxEvent(
                    $this->stringValue($row['encounter_ref'] ?? null),
                    $reason,
                    $this->stringValue($row['occurred_at'] ?? null),
                    $this->stringValue($row['idempotency_key'] ?? null),
                    $this->stringValue($row['actor_user_id'] ?? null),
                    $role,
                    $this->stringValue($row['facility_token'] ?? null),
                ),
                $this->intValue($row['attempts'] ?? null),
                is_numeric($status) ? (int) $status : null,
            );
        }
        return $out;
    }

    private function intValue(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private function stringValue(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    public function markRecorded(int $id, \DateTimeImmutable $now): void
    {
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            UPDATE omnisyn_outbox SET recorded_at = ?
            WHERE id = ?
            SQL,
            [$now->format(self::FORMAT), $id]
        );
    }

    public function markFailed(int $id, \DateTimeImmutable $nextAttempt, ?int $httpStatus): void
    {
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            UPDATE omnisyn_outbox
            SET attempts = attempts + 1, next_attempt_at = ?, last_http_status = ?
            WHERE id = ?
            SQL,
            [$nextAttempt->format(self::FORMAT), $httpStatus, $id]
        );
    }

    public function stats(): OutboxStats
    {
        $count = QueryUtils::fetchSingleValue(
            <<<'SQL'
            SELECT COUNT(*) AS waiting FROM omnisyn_outbox
            WHERE recorded_at IS NULL
            SQL,
            'waiting'
        );
        $last = QueryUtils::fetchSingleValue(
            <<<'SQL'
            SELECT last_http_status FROM omnisyn_outbox
            WHERE recorded_at IS NULL AND last_http_status IS NOT NULL
            ORDER BY id DESC LIMIT 1
            SQL,
            'last_http_status'
        );
        $stale = QueryUtils::fetchSingleValue(
            <<<'SQL'
            SELECT COUNT(*) AS stale FROM omnisyn_outbox
            WHERE recorded_at IS NULL AND created_at < ?
            SQL,
            'stale',
            [$this->clock->now()->modify(self::STALE_AFTER)->format(self::FORMAT)]
        );
        return new OutboxStats(
            is_numeric($count) ? (int) $count : 0,
            is_numeric($last) ? (int) $last : null,
            is_numeric($stale) ? (int) $stale : 0,
        );
    }
}
