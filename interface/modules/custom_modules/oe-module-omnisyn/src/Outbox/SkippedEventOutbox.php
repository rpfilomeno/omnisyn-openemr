<?php

/**
 * Queues CHECK_SKIPPED events and delivers them with a stable Idempotency-Key.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Outbox;

use OpenEMR\Modules\OmniSyn\Auth\ActingUser;
use OpenEMR\Modules\OmniSyn\Client\Dto\Skipped;
use OpenEMR\Modules\OmniSyn\Client\IdempotencyKeyFactory;
use OpenEMR\Modules\OmniSyn\Client\OmniSynClientInterface;
use OpenEMR\Modules\OmniSyn\Client\SkipReason;
use OpenEMR\Modules\OmniSyn\Settings\Defaults;
use Psr\Clock\ClockInterface;

final readonly class SkippedEventOutbox
{
    public function __construct(
        private OutboxRepositoryInterface $repository,
        private OmniSynClientInterface $client,
        private IdempotencyKeyFactory $keys,
        private ClockInterface $clock,
        private int $backoffCapSeconds,
    ) {
    }

    /**
     * Queues one event for a skipped check, then tries one immediate delivery.
     * The same skip of the same encounter at the same moment collapses to one row.
     */
    public function record(ActingUser $user, string $encounterRef, Skipped $skipped): void
    {
        $now = $this->clock->now();
        $occurredAt = $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
        $event = new OutboxEvent(
            $encounterRef,
            $skipped->reason,
            $occurredAt,
            $this->keys->forEvent($encounterRef, $skipped->reason->value, $occurredAt),
            $user->userId,
            $user->role,
            $user->facilityToken,
        );
        $id = $this->repository->enqueue($event, $now);
        if ($id === null) {
            return;
        }
        $this->deliver(new OutboxRow($id, $event, 0, null));
    }

    /**
     * One attempt with a fresh token and the stored Idempotency-Key.
     */
    public function deliver(OutboxRow $row): DeliveryResult
    {
        $user = new ActingUser($row->event->actorUserId, $row->event->actorRole, $row->event->facilityToken);
        $result = $this->client->postSkippedEvent($user, $row->event->body(), $row->event->idempotencyKey);
        if (!$result instanceof Skipped) {
            $this->repository->markRecorded($row->id, $this->clock->now());
            return DeliveryResult::Recorded;
        }
        if ($result->reason === SkipReason::CircuitOpen) {
            return DeliveryResult::Held;
        }
        $this->repository->markFailed($row->id, $this->nextAttempt($row->attempts), $result->httpStatus);
        return DeliveryResult::Failed;
    }

    private function nextAttempt(int $attempts): \DateTimeImmutable
    {
        $delay = min($this->backoffCapSeconds, Defaults::BACKOFF_BASE_SECONDS * (2 ** min($attempts, 16)));
        return $this->clock->now()->modify('+' . $delay . ' seconds');
    }
}
