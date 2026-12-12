<?php

/**
 * Storage for events waiting to be recorded at OmniSyn.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Outbox;

interface OutboxRepositoryInterface
{
    /**
     * @return int|null the new row id, or null when the idempotency key already exists
     */
    public function enqueue(OutboxEvent $event, \DateTimeImmutable $now): ?int;

    /**
     * Unrecorded rows whose next attempt is due, oldest first.
     *
     * @return list<OutboxRow>
     */
    public function due(\DateTimeImmutable $now, int $limit): array;

    public function markRecorded(int $id, \DateTimeImmutable $now): void;

    /**
     * Counts one failed attempt and schedules the next one. The row is never abandoned.
     */
    public function markFailed(int $id, \DateTimeImmutable $nextAttempt, ?int $httpStatus): void;

    public function stats(): OutboxStats;
}
