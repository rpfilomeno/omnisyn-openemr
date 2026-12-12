<?php

/**
 * A call that produced no answer. Never carries a body or a message.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Client\Dto;

use OpenEMR\Modules\OmniSyn\Client\SkipReason;

final readonly class Skipped implements CheckOutcome
{
    public function __construct(
        public SkipReason $reason,
        public ?int $httpStatus = null,
        public bool $contractFault = false,
        public bool $unknownPatient = false,
    ) {
    }

    /**
     * HTTP 401 and 403 mean the integration is misconfigured, not that OmniSyn is down.
     */
    public function isConfigurationFault(): bool
    {
        return $this->reason === SkipReason::Http401 || $this->reason === SkipReason::Http403;
    }
}
