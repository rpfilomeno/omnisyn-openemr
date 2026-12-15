<?php

/**
 * In-memory CodeStore for the isolated tests of the code list seed.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Provision\Catalogue;

use OpenEMR\Modules\OmniSyn\Provision\Catalogue\CodeEntry;
use OpenEMR\Modules\OmniSyn\Provision\CodeStore;

final class MemoryCodeStore implements CodeStore
{
    /** @var array<int, array<string, CodeEntry>> type id => lower case code => row */
    public array $codes = [];
    private int $nextId = 1;

    /**
     * @param array<string, int> $types code type key => id
     */
    public function __construct(private readonly array $types)
    {
    }

    public function typeId(string $typeKey): ?int
    {
        return $this->types[$typeKey] ?? null;
    }

    public function exists(string $code, int $typeId): bool
    {
        return isset($this->codes[$typeId][strtolower($code)]);
    }

    public function existingCodes(int $typeId): array
    {
        $existing = [];
        foreach (array_keys($this->codes[$typeId] ?? []) as $code) {
            $existing[(string) $code] = true;
        }
        return $existing;
    }

    public function insertEntry(CodeEntry $entry, int $typeId): int
    {
        $this->codes[$typeId][strtolower($entry->code)] = $entry;
        return $this->nextId++;
    }
}
