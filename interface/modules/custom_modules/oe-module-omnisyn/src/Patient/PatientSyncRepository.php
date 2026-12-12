<?php

/**
 * Sync state in omnisyn_patient_sync.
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

final class PatientSyncRepository implements PatientSyncRepositoryInterface
{
    public function storedHash(int $pid): ?string
    {
        $rows = QueryUtils::fetchRecords(
            <<<'SQL'
            SELECT attrs_hash
            FROM omnisyn_patient_sync
            WHERE pid = ?
            SQL,
            [$pid]
        );
        $hash = $rows[0]['attrs_hash'] ?? null;
        return is_string($hash) ? $hash : null;
    }

    public function store(int $pid, string $patientToken, string $attrsHash): void
    {
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            INSERT INTO omnisyn_patient_sync (pid, patient_token, attrs_hash, synced_at)
            VALUES (?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE
                patient_token = VALUES(patient_token),
                attrs_hash = VALUES(attrs_hash),
                synced_at = VALUES(synced_at)
            SQL,
            [$pid, $patientToken, $attrsHash]
        );
    }
}
