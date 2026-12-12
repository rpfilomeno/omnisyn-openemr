<?php

/**
 * In-memory patient sync state.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use OpenEMR\Modules\OmniSyn\Patient\PatientSyncRepositoryInterface;

final class InMemoryPatientSyncRepository implements PatientSyncRepositoryInterface
{
    /** @var array<int, string> */
    private array $hashes = [];

    public function storedHash(int $pid): ?string
    {
        return $this->hashes[$pid] ?? null;
    }

    public function store(int $pid, string $patientToken, string $attrsHash): void
    {
        $this->hashes[$pid] = $attrsHash;
    }
}
