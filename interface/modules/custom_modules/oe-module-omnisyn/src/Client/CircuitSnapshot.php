<?php

/**
 * Persisted circuit breaker state.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Client;

final readonly class CircuitSnapshot
{
    public function __construct(
        public CircuitState $state,
        public int $consecutiveFailures,
        public ?int $openedAt,
        public ?int $probeStartedAt,
    ) {
    }

    public static function closed(): self
    {
        return new self(CircuitState::Closed, 0, null, null);
    }
}
