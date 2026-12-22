<?php

/**
 * Module table rows of deleted demo patients, through the core query helper.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

use OpenEMR\Common\Database\QueryUtils;

final readonly class QueryUtilsDemoModuleRowStore implements DemoModuleRowStore
{
    public function removeOutbox(array $encounterRefs): int
    {
        $removed = 0;
        foreach ($encounterRefs as $ref) {
            $count = QueryUtils::fetchSingleValue(
                <<<'SQL'
                SELECT COUNT(*) AS n FROM omnisyn_outbox
                WHERE encounter_ref = ?
                SQL,
                'n',
                [$ref]
            );
            QueryUtils::sqlStatementThrowException(
                <<<'SQL'
                DELETE FROM omnisyn_outbox
                WHERE encounter_ref = ?
                SQL,
                [$ref]
            );
            $removed += is_numeric($count) ? (int) $count : 0;
        }
        return $removed;
    }

    public function removePatientSync(array $pids): int
    {
        $removed = 0;
        foreach ($pids as $pid) {
            $count = QueryUtils::fetchSingleValue(
                <<<'SQL'
                SELECT COUNT(*) AS n FROM omnisyn_patient_sync
                WHERE pid = ?
                SQL,
                'n',
                [$pid]
            );
            QueryUtils::sqlStatementThrowException(
                <<<'SQL'
                DELETE FROM omnisyn_patient_sync
                WHERE pid = ?
                SQL,
                [$pid]
            );
            $removed += is_numeric($count) ? (int) $count : 0;
        }
        return $removed;
    }

    public function removeEncounterPanels(array $pids): int
    {
        // A site upgraded without provisioning has no such table yet: nothing to remove, and the reset must go on.
        if (!QueryUtils::existsTable('omnisyn_encounter_panel')) {
            return 0;
        }
        $removed = 0;
        foreach ($pids as $pid) {
            QueryUtils::sqlStatementThrowException(
                <<<'SQL'
                DELETE FROM omnisyn_encounter_panel
                WHERE pid = ?
                SQL,
                [$pid]
            );
            $affected = QueryUtils::affectedRows();
            $removed += is_int($affected) ? $affected : 0;
        }
        return $removed;
    }
}
