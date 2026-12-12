<?php

/**
 * In-memory outbox. enqueue() returns null for an already queued Idempotency-Key, like the real repository.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use DateTimeImmutable;
use OpenEMR\Modules\OmniSyn\Outbox\OutboxEvent;
use OpenEMR\Modules\OmniSyn\Outbox\OutboxRepositoryInterface;
use OpenEMR\Modules\OmniSyn\Outbox\OutboxRow;
use OpenEMR\Modules\OmniSyn\Outbox\OutboxStats;

final class InMemoryOutboxRepository implements OutboxRepositoryInterface
{
    /** @var array<int, array{event: OutboxEvent, attempts: int, next: DateTimeImmutable, recorded: bool, lastStatus: ?int}> */
    public array $rows = [];

    /** Reported as OutboxStats::staleOverDay. */
    public int $staleOverDay = 0;

    private int $nextId = 1;

    public function enqueue(OutboxEvent $event, DateTimeImmutable $now): ?int
    {
        foreach ($this->rows as $row) {
            if ($row['event']->idempotencyKey === $event->idempotencyKey) {
                return null;
            }
        }
        $id = $this->nextId++;
        $this->rows[$id] = ['event' => $event, 'attempts' => 0, 'next' => $now, 'recorded' => false, 'lastStatus' => null];
        return $id;
    }

    /**
     * @return list<OutboxRow>
     */
    public function due(DateTimeImmutable $now, int $limit): array
    {
        $out = [];
        foreach ($this->rows as $id => $row) {
            if ($row['recorded'] || $row['next'] > $now) {
                continue;
            }
            if (count($out) >= $limit) {
                break;
            }
            $out[] = new OutboxRow($id, $row['event'], $row['attempts'], $row['lastStatus']);
        }
        return $out;
    }

    public function markRecorded(int $id, DateTimeImmutable $now): void
    {
        $row = $this->rows[$id] ?? null;
        if ($row === null) {
            return;
        }
        $row['recorded'] = true;
        $this->rows[$id] = $row;
    }

    public function markFailed(int $id, DateTimeImmutable $nextAttempt, ?int $httpStatus): void
    {
        $row = $this->rows[$id] ?? null;
        if ($row === null) {
            return;
        }
        $row['attempts']++;
        $row['next'] = $nextAttempt;
        $row['lastStatus'] = $httpStatus;
        $this->rows[$id] = $row;
    }

    /**
     * Test hook: sets the stored attempt count and the time the row becomes due.
     */
    public function reschedule(int $id, int $attempts, DateTimeImmutable $next): void
    {
        $row = $this->rows[$id] ?? null;
        if ($row === null) {
            return;
        }
        $row['attempts'] = $attempts;
        $row['next'] = $next;
        $this->rows[$id] = $row;
    }

    public function stats(): OutboxStats
    {
        $waiting = 0;
        $last = null;
        foreach ($this->rows as $row) {
            if (!$row['recorded']) {
                $waiting++;
                $last = $row['lastStatus'] ?? $last;
            }
        }
        return new OutboxStats($waiting, $last, $this->staleOverDay);
    }

    /**
     * @return list<OutboxEvent>
     */
    public function events(): array
    {
        return array_values(array_map(static fn (array $row): OutboxEvent => $row['event'], $this->rows));
    }
}
