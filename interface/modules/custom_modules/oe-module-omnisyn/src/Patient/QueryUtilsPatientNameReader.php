<?php

/**
 * PatientNameReader over patient_data.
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

final readonly class QueryUtilsPatientNameReader implements PatientNameReader
{
    public function fullName(int $pid): ?string
    {
        $rows = QueryUtils::fetchRecords(
            <<<'SQL'
            SELECT fname, lname
            FROM patient_data
            WHERE pid = ?
            LIMIT 1
            SQL,
            [$pid]
        );
        $row = $rows[0] ?? null;
        if (!is_array($row)) {
            return null;
        }
        $first = $row['fname'] ?? null;
        $last = $row['lname'] ?? null;
        $name = trim((is_string($first) ? trim($first) : '') . ' ' . (is_string($last) ? trim($last) : ''));
        return $name === '' ? null : $name;
    }
}
