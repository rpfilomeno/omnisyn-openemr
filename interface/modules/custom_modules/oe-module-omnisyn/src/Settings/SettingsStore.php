<?php

/**
 * Raw key/value rows behind the settings; values are exactly as stored (possibly ciphertext).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Settings;

interface SettingsStore
{
    /**
     * @return list<array{key: string, value: string, encrypted: bool}>
     */
    public function readAll(): array;

    public function exists(string $key): bool;

    /**
     * Insert or overwrite the row for the key.
     */
    public function write(string $key, string $value, bool $encrypted): void;

    /**
     * Insert the row only when no row exists for the key; an existing row is left untouched.
     */
    public function insertIfAbsent(string $key, string $value, bool $encrypted): void;
}
