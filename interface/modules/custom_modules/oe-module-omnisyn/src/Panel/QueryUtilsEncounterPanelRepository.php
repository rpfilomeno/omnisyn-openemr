<?php

/**
 * Reads and writes omnisyn_encounter_panel through QueryUtils.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Panel;

use OpenEMR\Common\Database\QueryUtils;

final readonly class QueryUtilsEncounterPanelRepository implements EncounterPanelRepositoryInterface
{
    public function find(int $pid, int $encounter): ?StoredPanel
    {
        $rows = QueryUtils::fetchRecords(
            <<<'SQL'
            SELECT claim_type, care_setting
            FROM omnisyn_encounter_panel
            WHERE pid = ? AND encounter = ?
            LIMIT 1
            SQL,
            [$pid, $encounter]
        );
        if ($rows === []) {
            return null;
        }
        $claimType = $rows[0]['claim_type'] ?? null;
        $careSetting = $rows[0]['care_setting'] ?? null;
        return StoredPanel::parse($claimType, $careSetting);
    }

    public function remember(
        int $pid,
        int $encounter,
        ?string $claimType,
        ?string $careSetting,
        string $userId,
        \DateTimeImmutable $at,
    ): void {
        if ($claimType === null && $careSetting === null) {
            QueryUtils::sqlStatementThrowException(
                <<<'SQL'
                DELETE FROM omnisyn_encounter_panel
                WHERE pid = ? AND encounter = ?
                SQL,
                [$pid, $encounter]
            );
            return;
        }
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            INSERT INTO omnisyn_encounter_panel (pid, encounter, claim_type, care_setting, updated_by, updated_at)
            VALUES (?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
            claim_type = VALUES (claim_type),
            care_setting = VALUES (care_setting),
            updated_by = VALUES (updated_by),
            updated_at = VALUES (updated_at)
            SQL,
            [$pid, $encounter, $claimType, $careSetting, $userId, $at->format('Y-m-d H:i:s')]
        );
    }
}
