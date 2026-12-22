<?php

/**
 * Serves saved fee-sheet lines from an in-memory `billing` table and applies the same filters as the real reader
 * contract: the open pid and encounter, activity = 1, no diagnosis code types, in id order.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use OpenEMR\Modules\OmniSyn\Print\BillingLineReader;
use OpenEMR\Modules\OmniSyn\Print\BillItem;

final class FakeBillingLineReader implements BillingLineReader
{
    /** @var list<array{id: int, pid: int, encounter: int, activity: int, diagnosis: bool, item: BillItem}> */
    private array $rows = [];

    private int $nextId = 1;

    /** @var list<array{int, int}> */
    public array $reads = [];

    public function add(int $pid, int $encounter, BillItem $item, int $activity = 1, bool $diagnosis = false): self
    {
        $this->rows[] = ['id' => $this->nextId++, 'pid' => $pid, 'encounter' => $encounter, 'activity' => $activity, 'diagnosis' => $diagnosis, 'item' => $item];
        return $this;
    }

    public function savedLines(int $pid, int $encounter): array
    {
        $this->reads[] = [$pid, $encounter];
        $rows = array_filter(
            $this->rows,
            static fn (array $row): bool => $row['pid'] === $pid && $row['encounter'] === $encounter && $row['activity'] === 1 && !$row['diagnosis'],
        );
        usort($rows, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);
        return array_map(static fn (array $row): BillItem => $row['item'], $rows);
    }
}
