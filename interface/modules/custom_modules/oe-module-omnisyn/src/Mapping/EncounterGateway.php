<?php

/**
 * Reads form_encounter and billing. Fees, notes and insurance data are never selected.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Mapping;

use OpenEMR\Common\Database\QueryUtils;

final class EncounterGateway implements EncounterGatewayInterface
{
    public function header(int $pid, int $encounter): ?EncounterHeader
    {
        $rows = QueryUtils::fetchRecords(
            <<<'SQL'
            SELECT `date`, facility_id
            FROM form_encounter
            WHERE pid = ? AND encounter = ?
            LIMIT 1
            SQL,
            [$pid, $encounter]
        );
        $row = $rows[0] ?? null;
        if (!is_array($row)) {
            return null;
        }
        $date = $row['date'] ?? null;
        $facility = $row['facility_id'] ?? 0;
        return new EncounterHeader(
            is_string($date) && strlen($date) >= 10 ? substr($date, 0, 10) : null,
            is_numeric($facility) ? (int) $facility : 0,
        );
    }

    public function savedLines(int $pid, int $encounter): array
    {
        $rows = QueryUtils::fetchRecords(
            <<<'SQL'
            SELECT code_type, code, modifier, units, justify
            FROM billing
            WHERE pid = ? AND encounter = ? AND activity = 1 AND code_type != 'COPAY'
            ORDER BY id ASC
            SQL,
            [$pid, $encounter]
        );
        $lines = [];
        foreach ($rows as $row) {
            $units = $row['units'] ?? 1;
            $lines[] = new FeeSheetLine(
                is_string($row['code_type'] ?? null) ? trim($row['code_type']) : '',
                is_string($row['code'] ?? null) ? trim($row['code']) : '',
                is_string($row['modifier'] ?? null) ? trim($row['modifier']) : '',
                is_numeric($units) && (int) $units > 0 ? (int) $units : 1,
                is_string($row['justify'] ?? null) ? trim($row['justify']) : '',
            );
        }
        return $lines;
    }
}
