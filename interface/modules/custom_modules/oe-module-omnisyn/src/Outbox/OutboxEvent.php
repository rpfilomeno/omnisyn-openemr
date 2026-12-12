<?php

/**
 * A CHECK_SKIPPED event waiting to be recorded. Contract-allowed values plus the actor.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Outbox;

use OpenEMR\Modules\OmniSyn\Auth\ActingRole;
use OpenEMR\Modules\OmniSyn\Client\SkipReason;

final readonly class OutboxEvent
{
    public function __construct(
        public string $encounterRef,
        public SkipReason $reason,
        public string $occurredAt,
        public string $idempotencyKey,
        public string $actorUserId,
        public ActingRole $actorRole,
        public string $facilityToken,
    ) {
    }

    /**
     * @return array{kind: string, encounter_ref: string, reason: string, occurred_at: string}
     */
    public function body(): array
    {
        return [
            'kind' => 'CHECK_SKIPPED',
            'encounter_ref' => $this->encounterRef,
            'reason' => $this->reason->value,
            'occurred_at' => $this->occurredAt,
        ];
    }
}
