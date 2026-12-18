<?php

/**
 * Looks up the public patient id of a patient.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Demo;

interface PubpidReader
{
    /**
     * The pubpid of the patient, or null when there is no such patient or it has none.
     */
    public function pubpid(int $pid): ?string;
}
