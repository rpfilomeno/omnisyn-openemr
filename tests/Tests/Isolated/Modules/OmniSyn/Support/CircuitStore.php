<?php

/**
 * Supplies the in-memory circuit-state store for breaker tests: the module's own
 * InMemoryCircuitStateStore, which implements CircuitStateStore.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use OpenEMR\Modules\OmniSyn\Client\CircuitStateStore;
use OpenEMR\Modules\OmniSyn\Client\InMemoryCircuitStateStore;

final class CircuitStore
{
    public static function create(): CircuitStateStore
    {
        return new InMemoryCircuitStateStore();
    }
}
