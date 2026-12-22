<?php

/**
 * Removes the module's own rows that belong to deleted demo patients.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

interface DemoModuleRowStore
{
    /**
     * Removes outbox rows by the exact encounter reference. Opens no transaction.
     *
     * @param list<string> $encounterRefs
     * @return int rows removed
     */
    public function removeOutbox(array $encounterRefs): int;

    /**
     * Removes patient sync rows by pid. Opens no transaction.
     *
     * @param list<int> $pids
     * @return int rows removed
     */
    public function removePatientSync(array $pids): int;

    /**
     * Removes remembered claim type and care setting rows by pid. Opens no transaction. Does nothing
     * and returns 0 when the table does not exist yet. The reset does not report the count.
     *
     * @param list<int> $pids
     * @return int rows removed
     */
    public function removeEncounterPanels(array $pids): int;
}
