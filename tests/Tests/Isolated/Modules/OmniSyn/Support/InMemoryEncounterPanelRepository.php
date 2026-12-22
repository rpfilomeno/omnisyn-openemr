<?php

/**
 * In-memory store of the claim type and care setting remembered per encounter (plan omnisyn-saved-sheet-toolbar).
 * One row per pid and encounter, as the unique key of the real table; remembering two empty values removes the row.
 * What it is given is kept as given, so a test sees exactly what the controller passed.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use OpenEMR\Modules\OmniSyn\Panel\EncounterPanelRepositoryInterface;
use OpenEMR\Modules\OmniSyn\Panel\StoredPanel;

final class InMemoryEncounterPanelRepository implements EncounterPanelRepositoryInterface
{
    /** @var array<string, array{pid: int, encounter: int, claimType: ?string, careSetting: ?string, userId: string, at: \DateTimeImmutable}> */
    public array $rows = [];

    /** @var int how many times remember() was called, whatever it did */
    public int $rememberCalls = 0;

    /** @var int how many times find() was called */
    public int $findCalls = 0;

    /** @var ?\Throwable thrown by remember() when set */
    public ?\Throwable $failRemember = null;

    /** @var ?\Throwable thrown by find() when set */
    public ?\Throwable $failFind = null;

    public function find(int $pid, int $encounter): ?StoredPanel
    {
        $this->findCalls++;
        if ($this->failFind !== null) {
            throw $this->failFind;
        }
        $row = $this->rows[self::key($pid, $encounter)] ?? null;
        if ($row === null) {
            return null;
        }
        return new StoredPanel(claimType: $row['claimType'], careSetting: $row['careSetting']);
    }

    public function remember(int $pid, int $encounter, ?string $claimType, ?string $careSetting, string $userId, \DateTimeImmutable $at): void
    {
        $this->rememberCalls++;
        if ($this->failRemember !== null) {
            throw $this->failRemember;
        }
        if ($claimType === null && $careSetting === null) {
            unset($this->rows[self::key($pid, $encounter)]);
            return;
        }
        $this->rows[self::key($pid, $encounter)] = [
            'pid' => $pid,
            'encounter' => $encounter,
            'claimType' => $claimType,
            'careSetting' => $careSetting,
            'userId' => $userId,
            'at' => $at,
        ];
    }

    /**
     * Plants a row as the database would hold it, including a value the module would never write.
     */
    public function plant(int $pid, int $encounter, ?string $claimType, ?string $careSetting): self
    {
        $this->rows[self::key($pid, $encounter)] = [
            'pid' => $pid,
            'encounter' => $encounter,
            'claimType' => $claimType,
            'careSetting' => $careSetting,
            'userId' => '0',
            'at' => new \DateTimeImmutable('@0'),
        ];
        return $this;
    }

    private static function key(int $pid, int $encounter): string
    {
        return $pid . ':' . $encounter;
    }
}
