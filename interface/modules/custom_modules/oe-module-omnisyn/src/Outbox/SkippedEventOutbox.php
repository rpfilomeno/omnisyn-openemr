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
use OpenEMR\Modules\OmniSyn\Auth\ActorRoleLookupInterface;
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
        private ?ActorRoleLookupInterface $actors = null,
    ) {
    }

    /**
     * Queues one event for a skipped check, then tries one immediate delivery unless $deliverNow is
     * false (the caller is out of time; the background service delivers it later).
     * The same skip of the same encounter at the same moment collapses to one row.
     */
    public function record(ActingUser $user, string $encounterRef, Skipped $skipped, bool $deliverNow = true): void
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
        if ($id === null || !$deliverNow) {
            return;
        }
        $this->deliver(new OutboxRow($id, $event, 0, null));
    }

    /**
     * One attempt with a fresh token and the stored Idempotency-Key. When a role lookup is wired,
     * the acting user's role is resolved again: a user who lost the mapping sends nothing, and
     * the row stays queued (it shows in the stale count on the settings page).
     */
    public function deliver(OutboxRow $row): DeliveryResult
    {
        $role = $row->event->actorRole;
        if ($this->actors !== null) {
            $current = $this->actors->currentRole($row->event->actorUserId);
            if ($current === null) {
                $this->repository->markFailed($row->id, $this->nextAttempt($row->attempts), null);
                return DeliveryResult::Withheld;
            }
            $role = $current;
        }
        $user = new ActingUser($row->event->actorUserId, $role, $row->event->facilityToken);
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
