<?php

/**
 * Test double: demo patient store and code store that remember what the seeder asked for.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use OpenEMR\Modules\OmniSyn\Provision\Catalogue\CodeEntry;
use OpenEMR\Modules\OmniSyn\Provision\CodeStore;
use OpenEMR\Modules\OmniSyn\Provision\DemoPatientStore;

final class RecordingDemoStore implements DemoPatientStore, CodeStore
{
    /** @var array<string, int> pubpid => pid */
    public array $pids = [];
    /** @var array<string, array{first: string, last: string, dob: string, sex: string, column: string, residency: string}> */
    public array $created = [];
    /** @var list<string> */
    public array $codes = [];
    /** @var list<string> */
    public array $insertedCodes = [];
    public int $nextPid = 100;

    public function hasColumn(string $column): bool
    {
        return true;
    }

    public function findPid(string $pubpid): ?int
    {
        return $this->pids[$pubpid] ?? null;
    }

    public function create(string $pubpid, string $firstName, string $lastName, string $dateOfBirth, string $sex, string $residencyColumn, string $residencyValue): int
    {
        $this->created[$pubpid] = ['first' => $firstName, 'last' => $lastName, 'dob' => $dateOfBirth, 'sex' => $sex, 'column' => $residencyColumn, 'residency' => $residencyValue];
        $this->pids[$pubpid] = $this->nextPid++;
        return $this->pids[$pubpid];
    }

    public function typeId(string $typeKey): int
    {
        return 4;
    }

    public function exists(string $code, int $typeId): bool
    {
        return in_array($code, $this->codes, true);
    }

    public function existingCodes(int $typeId): array
    {
        $existing = [];
        foreach ($this->codes as $code) {
            $existing[strtolower($code)] = true;
        }
        return $existing;
    }

    public function insertEntry(CodeEntry $entry, int $typeId): int
    {
        $this->codes[] = $entry->code;
        $this->insertedCodes[] = $entry->code;
        return count($this->insertedCodes);
    }
}
