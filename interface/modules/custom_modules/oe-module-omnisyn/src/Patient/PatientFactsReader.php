<?php

/**
 * Reads date of birth and the admin-chosen residency column from patient_data.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Patient;

use OpenEMR\Common\Database\QueryUtils;

final class PatientFactsReader implements PatientFactsReaderInterface
{
    public function read(int $pid, ?string $residencyFieldId): ?PatientFacts
    {
        $residencyColumn = null;
        if ($residencyFieldId !== null && preg_match('/^[A-Za-z0-9_]+$/D', $residencyFieldId) === 1) {
            // Only a real patient_data column may be selected, so the name is never free text in SQL.
            $columns = QueryUtils::listTableFields('patient_data');
            if (in_array($residencyFieldId, $columns, true)) {
                $residencyColumn = $residencyFieldId;
            }
        }
        $select = $residencyColumn === null ? 'NULL' : QueryUtils::escapeColumnName($residencyColumn, ['patient_data']);
        $rows = QueryUtils::fetchRecords(
            'SELECT DOB, ' . $select . ' AS residency_value FROM patient_data WHERE pid = ? LIMIT 1',
            [$pid]
        );
        $row = $rows[0] ?? null;
        if (!is_array($row)) {
            return null;
        }
        $dob = $row['DOB'] ?? null;
        $residency = $row['residency_value'] ?? null;
        return new PatientFacts(
            is_string($dob) ? $dob : null,
            is_string($residency) ? $residency : null,
        );
    }
}
