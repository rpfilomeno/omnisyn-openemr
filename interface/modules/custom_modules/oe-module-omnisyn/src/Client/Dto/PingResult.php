<?php

/**
 * Heartbeat response.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Client\Dto;

final readonly class PingResult
{
    public function __construct(
        public bool $ok,
        public string $integration,
        public string $serverTime,
        public string $ruleYear,
    ) {
    }
}
