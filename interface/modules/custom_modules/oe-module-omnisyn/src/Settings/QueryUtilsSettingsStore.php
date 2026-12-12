<?php

/**
 * SettingsStore over the omnisyn_settings table.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Settings;

use OpenEMR\Common\Database\QueryUtils;

final readonly class QueryUtilsSettingsStore implements SettingsStore
{
    public function readAll(): array
    {
        $rows = QueryUtils::fetchRecords(
            <<<'SQL'
            SELECT
                setting_key,
                setting_value,
                is_encrypted
            FROM omnisyn_settings
            SQL
        );
        $out = [];
        foreach ($rows as $row) {
            $key = $row['setting_key'] ?? null;
            $value = $row['setting_value'] ?? '';
            if (!is_string($key) || !is_string($value)) {
                continue;
            }
            $out[] = ['key' => $key, 'value' => $value, 'encrypted' => ($row['is_encrypted'] ?? 0) == 1];
        }
        return $out;
    }

    public function exists(string $key): bool
    {
        $count = QueryUtils::fetchSingleValue(
            <<<'SQL'
            SELECT COUNT(*) AS present FROM omnisyn_settings
            WHERE setting_key = ?
            SQL,
            'present',
            [$key]
        );
        return is_numeric($count) && (int) $count > 0;
    }

    public function write(string $key, string $value, bool $encrypted): void
    {
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            INSERT INTO omnisyn_settings (setting_key, setting_value, is_encrypted)
            VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE setting_value = VALUES (setting_value),
            is_encrypted = VALUES (is_encrypted)
            SQL,
            [$key, $value, $encrypted ? 1 : 0]
        );
    }

    public function insertIfAbsent(string $key, string $value, bool $encrypted): void
    {
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            INSERT IGNORE INTO omnisyn_settings (setting_key, setting_value, is_encrypted)
            VALUES (?, ?, ?)
            SQL,
            [$key, $value, $encrypted ? 1 : 0]
        );
    }
}
