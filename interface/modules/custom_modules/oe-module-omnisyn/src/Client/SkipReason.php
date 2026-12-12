<?php

/**
 * Reasons a check was skipped. Values are the contract's CheckSkipReason enum.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Client;

enum SkipReason: string
{
    case Timeout = 'TIMEOUT';
    case NetworkError = 'NETWORK_ERROR';
    case Http401 = 'HTTP_401';
    case Http403 = 'HTTP_403';
    case Http5xx = 'HTTP_5XX';
    case CircuitOpen = 'CIRCUIT_OPEN';
    case SchemaMismatch = 'SCHEMA_MISMATCH';
    // OUTAGE_SIMULATED exists in the contract but is a demo-side value; this module never emits it.
}
