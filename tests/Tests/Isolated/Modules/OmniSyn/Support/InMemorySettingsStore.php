<?php

/**
 * In-memory SettingsStore recording every write and insertIfAbsent call.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use OpenEMR\Modules\OmniSyn\Settings\SettingsStore;

final class InMemorySettingsStore implements SettingsStore
{
    /** @var array<string, array{value: string, encrypted: bool}> */
    public array $rows = [];

    /** @var list<array{op: string, key: string, value: string, encrypted: bool}> */
    public array $calls = [];

    /** Runs once, just before the first insertIfAbsent lands (simulates a racing writer). */
    public ?\Closure $beforeInsert = null;

    public function readAll(): array
    {
        $out = [];
        foreach ($this->rows as $key => $row) {
            $out[] = ['key' => $key, 'value' => $row['value'], 'encrypted' => $row['encrypted']];
        }
        return $out;
    }

    public function exists(string $key): bool
    {
        return isset($this->rows[$key]);
    }

    public function write(string $key, string $value, bool $encrypted): void
    {
        $this->calls[] = ['op' => 'write', 'key' => $key, 'value' => $value, 'encrypted' => $encrypted];
        $this->rows[$key] = ['value' => $value, 'encrypted' => $encrypted];
    }

    public function insertIfAbsent(string $key, string $value, bool $encrypted): void
    {
        if ($this->beforeInsert !== null) {
            $hook = $this->beforeInsert;
            $this->beforeInsert = null;
            $hook();
        }
        $this->calls[] = ['op' => 'insertIfAbsent', 'key' => $key, 'value' => $value, 'encrypted' => $encrypted];
        $this->rows[$key] ??= ['value' => $value, 'encrypted' => $encrypted];
    }
}
