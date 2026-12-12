<?php

/**
 * Result of making sure a patient exists at OmniSyn.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Patient;

use OpenEMR\Modules\OmniSyn\Client\Dto\Skipped;

final readonly class PatientSyncOutcome
{
    private function __construct(
        public ?string $patientToken,
        public ?SetupIssue $issue,
        public ?Skipped $skipped,
    ) {
    }

    public static function ready(string $patientToken): self
    {
        return new self($patientToken, null, null);
    }

    public static function setupIncomplete(SetupIssue $issue): self
    {
        return new self(null, $issue, null);
    }

    public static function skipped(Skipped $skipped): self
    {
        return new self(null, null, $skipped);
    }

    public function isReady(): bool
    {
        return $this->patientToken !== null;
    }
}
