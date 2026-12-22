<?php

/**
 * Reads the patient's name for the printout. The name is shown on paper only and never sent to OmniSyn.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Patient;

interface PatientNameReader
{
    /**
     * @return ?string the first and last name, or null when neither is stored
     */
    public function fullName(int $pid): ?string;
}
