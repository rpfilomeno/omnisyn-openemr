<?php

/**
 * Settings store whose writes fail, with the written value embedded in the exception message and as a call
 * argument, so a trace or message that reached a log would carry it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Modules\OmniSyn\Settings\SettingsStore;

final readonly class ThrowingSettingsStore implements SettingsStore
{
    public function __construct(private InMemorySettingsStore $inner)
    {
    }

    public function readAll(): array
    {
        return $this->inner->readAll();
    }

    public function exists(string $key): bool
    {
        return $this->inner->exists($key);
    }

    public function write(string $key, string $value, bool $encrypted): void
    {
        if ($key === 'salt') {
            $this->inner->write($key, $value, $encrypted);
            return;
        }
        throw new SqlQueryException(
            'INSERT INTO omnisyn_settings VALUES (' . $key . ', ' . $value . ')',
            'forced failure while writing ' . $key . ' = ' . $value
        );
    }

    public function insertIfAbsent(string $key, string $value, bool $encrypted): void
    {
        $this->inner->insertIfAbsent($key, $value, $encrypted);
    }
}
