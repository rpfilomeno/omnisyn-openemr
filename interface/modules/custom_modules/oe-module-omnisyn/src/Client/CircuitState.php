<?php

/**
 * States of the circuit breaker, persisted as strings.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Client;

enum CircuitState: string
{
    case Closed = 'CLOSED';
    case Open = 'OPEN';
    case HalfOpen = 'HALF_OPEN';
}
