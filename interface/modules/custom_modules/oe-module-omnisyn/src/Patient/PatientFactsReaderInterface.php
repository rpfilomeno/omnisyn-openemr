<?php

/**
 * Reads the patient facts the attribute mapper needs.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Patient;

interface PatientFactsReaderInterface
{
    public function read(int $pid, ?string $residencyFieldId): ?PatientFacts;
}
