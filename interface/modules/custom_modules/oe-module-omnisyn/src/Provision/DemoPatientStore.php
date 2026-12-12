<?php

/**
 * Synthetic patients the demo seed adds.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

interface DemoPatientStore
{
    public function hasColumn(string $column): bool;

    /**
     * The pid of the patient with this pubpid, or null when there is none.
     */
    public function findPid(string $pubpid): ?int;

    /**
     * Creates the patient through the core patient service and returns its pid.
     * Throws when the service refuses the record.
     *
     * @param string $dateOfBirth Y-m-d
     */
    public function create(string $pubpid, string $firstName, string $lastName, string $dateOfBirth, string $sex, string $residencyColumn, string $residencyValue): int;
}
