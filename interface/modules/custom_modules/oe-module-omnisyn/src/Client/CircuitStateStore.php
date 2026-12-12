<?php

/**
 * Shared storage for the circuit breaker; PHP has no memory across requests.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Client;

interface CircuitStateStore
{
    public function get(): CircuitSnapshot;

    public function put(CircuitSnapshot $snapshot): void;

    /**
     * Atomically move OPEN (cooled down) or a stale HALF_OPEN probe to HALF_OPEN.
     * Exactly one concurrent caller may win.
     */
    public function claimProbe(int $now, int $cooldownSeconds): bool;
}
