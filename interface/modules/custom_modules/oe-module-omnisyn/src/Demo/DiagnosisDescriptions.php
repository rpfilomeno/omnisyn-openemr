<?php

/**
 * Read-only source of the description of a diagnosis code, shown on a fee sheet line added by the dropdown.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Demo;

interface DiagnosisDescriptions
{
    /**
     * The description of the code, or an empty string when the code type is not a diagnosis type this source
     * knows, or the code is not stored.
     *
     * @param string $type the code type key, such as ICD10
     */
    public function describe(string $type, string $code): string;
}
