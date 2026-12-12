<?php

/**
 * Time budget of one user-facing fee sheet check, derived from the transport timeout.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Web;

use OpenEMR\Modules\OmniSyn\Settings\Defaults;
use Psr\Clock\ClockInterface;

final readonly class CheckBudget
{
    public function __construct(private ClockInterface $clock, private int $callTimeoutMs)
    {
    }

    /**
     * Milliseconds the server may spend on outgoing calls for one check.
     */
    public function totalMs(): int
    {
        return Defaults::CHECK_BUDGET_CALLS * $this->callTimeoutMs;
    }

    /**
     * Milliseconds after which the browser stops waiting. Always above the server budget,
     * so a BLOCKED answer is never lost to a client side abort.
     */
    public function abortMs(): int
    {
        return $this->totalMs() + Defaults::CHECK_ABORT_MARGIN_MS;
    }

    public function start(): CheckDeadline
    {
        return new CheckDeadline($this->clock, $this->nowMs(), $this->totalMs(), $this->callTimeoutMs);
    }

    private function nowMs(): float
    {
        return (float) $this->clock->now()->format('U.u') * 1000.0;
    }
}
