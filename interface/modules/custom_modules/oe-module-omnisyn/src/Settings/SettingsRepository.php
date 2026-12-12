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
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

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
        private SettingsStore $store,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function load(): OmniSynSettings
    {
        $raw = $this->readAll();
        if (($raw[self::KEY_SALT] ?? '') === '' && !$this->store->exists(self::KEY_SALT)) {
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
        $out = [];
        foreach ($this->store->readAll() as $row) {
            $value = $row['value'];
            if ($row['encrypted'] && $value !== '') {
                try {
                    $value = $this->crypto->decryptFromDatabase($value);
                } catch (CryptoGenException $e) {
                    // An unreadable secret reads as unset so the module reports "not configured".
                    $this->logger->error('OmniSyn could not decrypt a stored setting; it is treated as unset', [
                        'setting_key' => $row['key'],
                        'exception' => $e,
                    ]);
                    $value = '';
                }
            }
            $out[$row['key']] = $value;
        }
        return $out;
    }

    /**
     * insertIfAbsent keeps the first writer's salt when two first loads race; both then re-read it.
     */
    private function createSaltIfAbsent(): void
    {
        $this->store->insertIfAbsent(
            self::KEY_SALT,
            $this->crypto->encryptForDatabase(bin2hex(random_bytes(32))),
            true
        );
    }

    private function write(string $key, string $value): void
    {
        $encrypted = in_array($key, self::ENCRYPTED, true);
        $this->store->write($key, $encrypted ? $this->crypto->encryptForDatabase($value) : $value, $encrypted);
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
