<?php

/**
 * Drains due outbox rows. Does nothing while the kill switch is off.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Outbox;

use Psr\Clock\ClockInterface;

final readonly class OutboxRunner
{
    public function __construct(
        private bool $enabled,
        private OutboxRepositoryInterface $repository,
        private SkippedEventOutbox $outbox,
        private ClockInterface $clock,
        private int $batchSize,
    ) {
    }

    /**
     * @return int number of events recorded in this run
     */
    public function run(?int $limit = null): int
    {
        if (!$this->enabled) {
            return 0;
        }
        $recorded = 0;
        foreach ($this->repository->due($this->clock->now(), $limit ?? $this->batchSize) as $row) {
            $result = $this->outbox->deliver($row);
            if ($result === DeliveryResult::Held) {
                break;
            }
            if ($result === DeliveryResult::Recorded) {
                $recorded++;
            }
        }
        return $recorded;
    }
}
