<?php

/**
 * Whether the signed-in user may read the patient's name for the printout. A separate check from the fee sheet one.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Web;

interface PatientNameAccess
{
    public function mayReadPatientName(): bool;
}
