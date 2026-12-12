<?php

/**
 * Stores which patient attribute set was last accepted. Holds no PHI.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Patient;

interface PatientSyncRepositoryInterface
{
    /**
     * @return string|null the stored attribute hash, or null when never synced
     */
    public function storedHash(int $pid): ?string;

    public function store(int $pid, string $patientToken, string $attrsHash): void;
}
