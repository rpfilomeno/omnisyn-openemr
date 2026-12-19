<?php

/**
 * In-memory FeeOverlayStore over a MemoryCodeStore: the fee state of every code row, with a log of every write.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Provision\Catalogue;

use OpenEMR\Modules\OmniSyn\Provision\FeeOverlayStore;
use OpenEMR\Modules\OmniSyn\Provision\StoredFee;

final class MemoryFeeOverlayStore implements FeeOverlayStore
{
    private const ID_BASE = 100000;

    /** @var array<int, array{key: string, fee: ?string, price: bool, superbill: string}> code id => state */
    public array $rows = [];

    /** @var list<array{string, int, string}> kind (fee or superbill), code id, value, in call order */
    public array $writes = [];

    /** @var array<string, int> */
    private array $ids = [];

    public function __construct(private readonly MemoryCodeStore $codes)
    {
    }

    /**
     * Makes the stored state of an existing row differ from what the seed inserted (an admin edit, or a row made by an
     * older version).
     */
    public function preset(string $code, int $typeId, ?string $fee, bool $standardPrice, string $superbill): void
    {
        $this->state($code, $typeId);
        $id = $this->ids[$typeId . ':' . strtolower($code)];
        $this->rows[$id] = ['key' => strtolower($code), 'fee' => $fee, 'price' => $standardPrice, 'superbill' => $superbill];
    }

    public function find(string $code, int $typeId): ?StoredFee
    {
        if (!$this->codes->exists($code, $typeId)) {
            return null;
        }
        $id = $this->state($code, $typeId);
        $row = $this->rows[$id];
        return new StoredFee($id, $row['fee'], $row['price'], $row['superbill']);
    }

    public function fillFee(int $codeId, string $fee): void
    {
        $this->writes[] = ['fee', $codeId, $fee];
        $row = $this->rows[$codeId];
        $row['fee'] = $fee;
        $row['price'] = true;
        $this->rows[$codeId] = $row;
    }

    public function fillSuperbill(int $codeId, string $superbill): void
    {
        $this->writes[] = ['superbill', $codeId, $superbill];
        $row = $this->rows[$codeId];
        $row['superbill'] = $superbill;
        $this->rows[$codeId] = $row;
    }

    /**
     * @return array{fee: ?string, price: bool, superbill: string}
     */
    public function stateOf(string $code, int $typeId): array
    {
        $row = $this->rows[$this->state($code, $typeId)];
        return ['fee' => $row['fee'], 'price' => $row['price'], 'superbill' => $row['superbill']];
    }

    private function state(string $code, int $typeId): int
    {
        $key = $typeId . ':' . strtolower($code);
        if (!isset($this->ids[$key])) {
            $this->ids[$key] = self::ID_BASE + count($this->ids);
            $entry = $this->codes->codes[$typeId][strtolower($code)] ?? null;
            $this->rows[$this->ids[$key]] = [
                'key' => strtolower($code),
                'fee' => $entry?->fee,
                'price' => $entry?->fee !== null,
                'superbill' => $entry->superbill ?? '',
            ];
        }
        return $this->ids[$key];
    }
}
