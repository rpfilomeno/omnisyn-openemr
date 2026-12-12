<?php

/**
 * Settings stored in omnisyn_settings; the key and salt are encrypted at rest.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Settings;

use OpenEMR\Common\Crypto\CryptoGenException;
use OpenEMR\Common\Crypto\CryptoInterface;
use OpenEMR\Common\Database\QueryUtils;

final readonly class SettingsRepository implements SettingsRepositoryInterface
{
    public const KEY_ENABLED = 'enabled';
    public const KEY_BASE_URL = 'base_url';
    public const KEY_INTEGRATION_ID = 'integration_id';
    public const KEY_INTEGRATION_KEY = 'integration_key';
    public const KEY_SALT = 'salt';
    public const KEY_TIMEOUT_MS = 'timeout_ms';
    public const KEY_ROLE_MAP = 'role_map';
    public const KEY_FAILURES = 'circuit_failure_threshold';
    public const KEY_COOLDOWN = 'circuit_cooldown_seconds';
    public const KEY_BACKOFF_CAP = 'backoff_cap_seconds';
    public const KEY_TOSP = 'tosp_code_types';
    public const KEY_RESIDENCY_FIELD = 'residency_field_id';
    public const KEY_RESIDENCY_MAP = 'residency_map';
    public const KEY_TOKEN_OVERRIDES = 'patient_token_overrides';

    private const ENCRYPTED = [self::KEY_INTEGRATION_KEY, self::KEY_SALT];

    public function __construct(
        private CryptoInterface $crypto,
        private string $siteId,
    ) {
    }

    public function load(): OmniSynSettings
    {
        $raw = $this->readAll();
        if (($raw[self::KEY_SALT] ?? '') === '' && !$this->saltRowExists()) {
            // Only an absent row gets a new salt. An existing row that reads empty or fails to
            // decrypt is never replaced: a new salt would silently change every token and reference.
            $this->createSaltIfAbsent();
            $raw = $this->readAll();
        }
        $salt = $raw[self::KEY_SALT] ?? '';
        return new OmniSynSettings(
            // Without a readable salt no safe token can be built, so the module reports itself off.
            enabled: $salt !== '' && ($raw[self::KEY_ENABLED] ?? '') === '1',
            baseUrl: $raw[self::KEY_BASE_URL] ?? '',
            integrationId: $raw[self::KEY_INTEGRATION_ID] ?? '',
            integrationKey: $raw[self::KEY_INTEGRATION_KEY] ?? '',
            salt: $salt,
            timeoutMs: $this->intOr($raw[self::KEY_TIMEOUT_MS] ?? '', Defaults::TIMEOUT_MS),
            circuitFailureThreshold: $this->intOr($raw[self::KEY_FAILURES] ?? '', Defaults::CIRCUIT_FAILURE_THRESHOLD),
            circuitCooldownSeconds: $this->intOr($raw[self::KEY_COOLDOWN] ?? '', Defaults::CIRCUIT_COOLDOWN_SECONDS),
            backoffCapSeconds: $this->intOr($raw[self::KEY_BACKOFF_CAP] ?? '', Defaults::BACKOFF_CAP_SECONDS),
            roleMap: $this->stringMap($raw[self::KEY_ROLE_MAP] ?? ''),
            tospCodeTypes: $this->codeTypes($raw[self::KEY_TOSP] ?? ''),
            residencyFieldId: ($raw[self::KEY_RESIDENCY_FIELD] ?? '') === '' ? null : $raw[self::KEY_RESIDENCY_FIELD],
            residencyMap: $this->stringMap($raw[self::KEY_RESIDENCY_MAP] ?? ''),
            patientTokenOverrides: $this->overrides($raw[self::KEY_TOKEN_OVERRIDES] ?? ''),
            siteId: $this->siteId,
        );
    }

    public function save(array $values, ?string $integrationKey): void
    {
        foreach ($values as $key => $value) {
            if (in_array($key, self::ENCRYPTED, true)) {
                continue;
            }
            $this->write($key, $value);
        }
        if ($integrationKey !== null && $integrationKey !== '') {
            $this->write(self::KEY_INTEGRATION_KEY, $integrationKey);
        }
    }

    public function hasIntegrationKey(): bool
    {
        return ($this->readAll()[self::KEY_INTEGRATION_KEY] ?? '') !== '';
    }

    /**
     * @return array<string, string> decrypted values by key
     */
    private function readAll(): array
    {
        $rows = QueryUtils::fetchRecords(
            <<<'SQL'
            SELECT setting_key, setting_value, is_encrypted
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
            if (($row['is_encrypted'] ?? 0) == 1 && $value !== '') {
                try {
                    $value = $this->crypto->decryptFromDatabase($value);
                } catch (CryptoGenException) {
                    // An unreadable secret reads as unset so the module reports "not configured".
                    $value = '';
                }
            }
            $out[$key] = $value;
        }
        return $out;
    }

    private function saltRowExists(): bool
    {
        $count = QueryUtils::fetchSingleValue(
            <<<'SQL'
            SELECT COUNT(*) AS present FROM omnisyn_settings WHERE setting_key = ?
            SQL,
            'present',
            [self::KEY_SALT]
        );
        return is_numeric($count) && (int) $count > 0;
    }

    /**
     * INSERT IGNORE keeps the first writer's salt when two first loads race; both then re-read it.
     */
    private function createSaltIfAbsent(): void
    {
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            INSERT IGNORE INTO omnisyn_settings (setting_key, setting_value, is_encrypted)
            VALUES (?, ?, 1)
            SQL,
            [self::KEY_SALT, $this->crypto->encryptForDatabase(bin2hex(random_bytes(32)))]
        );
    }

    private function write(string $key, string $value): void
    {
        $encrypted = in_array($key, self::ENCRYPTED, true);
        $stored = $encrypted ? $this->crypto->encryptForDatabase($value) : $value;
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            INSERT INTO omnisyn_settings (setting_key, setting_value, is_encrypted)
            VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), is_encrypted = VALUES(is_encrypted)
            SQL,
            [$key, $stored, $encrypted ? 1 : 0]
        );
    }

    private function intOr(string $value, int $default): int
    {
        $parsed = filter_var($value, FILTER_VALIDATE_INT);
        return is_int($parsed) && $parsed > 0 ? $parsed : $default;
    }

    /**
     * @return array<string, string>
     */
    private function stringMap(string $json): array
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return [];
        }
        $out = [];
        foreach ($decoded as $key => $value) {
            if (is_string($value)) {
                $out[(string) $key] = $value;
            }
        }
        return $out;
    }

    /**
     * @return list<string>
     */
    private function codeTypes(string $csv): array
    {
        $out = [];
        foreach (explode(',', $csv) as $part) {
            $part = trim($part);
            if ($part !== '') {
                $out[] = $part;
            }
        }
        return $out;
    }

    /**
     * @return array<int, string>
     */
    private function overrides(string $json): array
    {
        $out = [];
        foreach ($this->stringMap($json) as $pid => $token) {
            $out[(int) $pid] = $token;
        }
        return $out;
    }
}
