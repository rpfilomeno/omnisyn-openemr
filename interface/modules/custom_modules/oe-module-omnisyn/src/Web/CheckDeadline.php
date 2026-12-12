<?php

/**
 * The running clock of one check: tells whether another outgoing call still fits.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Web;

use Psr\Clock\ClockInterface;

final readonly class CheckDeadline
{
    public function __construct(
        private ClockInterface $clock,
        private float $startedAtMs,
        private int $totalMs,
        private int $callTimeoutMs,
    ) {
    }

    /**
     * True when a call that may take a full transport timeout still ends inside the budget.
     *
     * The answer depends on the clock, so two calls can differ although the object is immutable.
     *
     * @phpstan-impure
     */
    public function allowsCall(): bool
    {
        $now = (float) $this->clock->now()->format('U.u') * 1000.0;
        return ($now - $this->startedAtMs) + $this->callTimeoutMs <= $this->totalMs;
    }
}
