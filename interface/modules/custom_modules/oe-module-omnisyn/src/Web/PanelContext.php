<?php

/**
 * Facts the result panel shows besides the claim result: all optional, and never a patient name.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Web;

final readonly class PanelContext
{
    /**
     * @param ?string $encounterDate the encounter service date as stored
     * @param ?string $patientToken the opaque patient token that OmniSyn knows
     * @param ?string $claimType the claim type that was sent, when the clerk gave one
     * @param ?int $responseMs elapsed milliseconds of the validate call, measured by the module
     */
    public function __construct(
        public ?string $encounterDate = null,
        public ?string $patientToken = null,
        public ?string $claimType = null,
        public ?int $responseMs = null,
    ) {
    }
}
