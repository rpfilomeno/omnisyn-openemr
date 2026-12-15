<?php

/**
 * One ICD-10 diagnosis of the code lists, exactly what is written.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision\Catalogue;

final readonly class DiagnosisEntry
{
    public function __construct(
        public string $dxCode,
        public string $formattedCode,
        public string $shortText,
        public string $longText,
    ) {
    }
}
