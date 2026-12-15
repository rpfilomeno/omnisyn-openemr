<?php

/**
 * A CodeStore decorator that counts the reads and writes the seeder makes.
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

final class CountingCodeStore implements CodeStore
{
    public int $inserts = 0;
    public int $existenceReads = 0;
    /** @var list<CodeEntry> every entry passed to insertEntry, in order */
    public array $inserted = [];
    public ?int $failAtInsert = null;

    public function __construct(private readonly CodeStore $inner)
    {
    }

    public function typeId(string $typeKey): ?int
    {
        return $this->inner->typeId($typeKey);
    }

    public function exists(string $code, int $typeId): bool
    {
        $this->existenceReads++;
        return $this->inner->exists($code, $typeId);
    }

    public function existingCodes(int $typeId): array
    {
        $this->existenceReads++;
        return $this->inner->existingCodes($typeId);
    }

    public function insertEntry(CodeEntry $entry, int $typeId): int
    {
        if ($this->failAtInsert !== null && $this->inserts + 1 >= $this->failAtInsert) {
            throw new \RuntimeException('Injected insert failure');
        }
        $this->inserts++;
        $this->inserted[] = $entry;
        return $this->inner->insertEntry($entry, $typeId);
    }
}
