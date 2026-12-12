<?php

/**
 * Provisioning step 2: seeds absent settings from the environment, through the same rules as the settings form.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

use OpenEMR\Modules\OmniSyn\Settings\SettingsRepository;
use OpenEMR\Modules\OmniSyn\Settings\SettingsRepositoryInterface;
use OpenEMR\Modules\OmniSyn\Settings\SettingsRules;
use OpenEMR\Modules\OmniSyn\Settings\SettingsStore;

final readonly class SettingsApplier
{
    public const DEFAULT_TOSP_CODE_TYPES = 'CPT4';
    public const DEFAULT_RESIDENCY_FIELD = 'citizenship';
    /** @var array<string, string> */
    public const DEFAULT_RESIDENCY_MAP = ['Singaporean' => 'SC', 'Permanent Resident' => 'PR'];

    private const TRUTHY = ['1', 'true', 'yes', 'on'];
    private const JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT;

    /**
     * @param \Closure(): list<string> $knownGroups ACL group titles a role map may name
     */
    public function __construct(
        private EnvReader $env,
        private SettingsStore $store,
        private SettingsRepositoryInterface $repository,
        private SettingsRules $rules,
        private \Closure $knownGroups,
    ) {
    }

    /**
     * Credentials (URL, id, key) are filled when their row is absent or empty. Every other setting is filled only
     * when its row is absent, because a present row, even an empty one, is an admin save. A value that fails the
     * form's rules is skipped and the other settings still apply.
     */
    public function apply(): ProvisionReport
    {
        $stored = $this->storedValues();
        $report = new ProvisionReport();
        $toSave = [];
        $newKey = null;

        $candidates = [
            [SettingsRepository::KEY_BASE_URL, true, $this->baseUrl()],
            [SettingsRepository::KEY_INTEGRATION_ID, true, $this->integrationId()],
            [SettingsRepository::KEY_INTEGRATION_KEY, true, $this->integrationKey()],
            [SettingsRepository::KEY_ROLE_MAP, false, $this->roleMap()],
            [SettingsRepository::KEY_TOSP, false, $this->tospCodeTypes()],
            [SettingsRepository::KEY_RESIDENCY_FIELD, false, $this->effectiveResidencyField()],
            [SettingsRepository::KEY_RESIDENCY_MAP, false, $this->residencyMap()],
            [SettingsRepository::KEY_TOKEN_OVERRIDES, false, $this->tokenOverrides()],
        ];
        foreach ($candidates as [$key, $credential, $value]) {
            $present = array_key_exists($key, $stored);
            if ($credential ? ($stored[$key] ?? '') !== '' : $present) {
                $report = $report->with(Step::Settings, $key, Outcome::AlreadyPresent);
                continue;
            }
            if ($value === null) {
                $report = $report->with(Step::Settings, $key, Outcome::Skipped);
                continue;
            }
            if ($key === SettingsRepository::KEY_INTEGRATION_KEY) {
                $newKey = $value;
            } else {
                $toSave[$key] = $value;
            }
            $stored[$key] = $value;
            $report = $report->with(Step::Settings, $key, Outcome::Applied);
        }

        $enabled = $this->enabledValue($stored);
        if (array_key_exists(SettingsRepository::KEY_ENABLED, $stored)) {
            $report = $report->with(Step::Settings, SettingsRepository::KEY_ENABLED, Outcome::AlreadyPresent);
        } elseif ($enabled === null) {
            $report = $report->with(Step::Settings, SettingsRepository::KEY_ENABLED, Outcome::Skipped);
        } else {
            $toSave[SettingsRepository::KEY_ENABLED] = $enabled;
            $report = $report->with(Step::Settings, SettingsRepository::KEY_ENABLED, Outcome::Applied);
        }

        if ($toSave !== [] || $newKey !== null) {
            $this->repository->save($toSave, $newKey);
        }
        return $report;
    }

    /**
     * The residency field the environment asks for: its value, or the default when the variable is unset. Null when
     * the value is refused.
     */
    public function effectiveResidencyField(): ?string
    {
        return $this->optional(EnvVar::RESIDENCY_FIELD, function (string $raw): ?string {
            $field = trim($raw);
            return $this->rules->isValidFieldId($field) ? $field : null;
        }, self::DEFAULT_RESIDENCY_FIELD);
    }

    /**
     * The kill switch only seeds an absent flag. A truthy value keeps the check off (the inverse of the settings
     * page label); otherwise the check starts on only when the URL, id and key are all stored.
     *
     * @param array<string, string> $stored
     */
    private function enabledValue(array $stored): ?string
    {
        $switch = $this->env->get(EnvVar::KILL_SWITCH);
        if ($switch !== null && in_array(strtolower(trim($switch)), self::TRUTHY, true)) {
            return '0';
        }
        foreach ([SettingsRepository::KEY_BASE_URL, SettingsRepository::KEY_INTEGRATION_ID, SettingsRepository::KEY_INTEGRATION_KEY] as $key) {
            if (($stored[$key] ?? '') === '') {
                return null;
            }
        }
        return '1';
    }

    /**
     * @return array<string, string> raw stored values by key
     */
    private function storedValues(): array
    {
        $out = [];
        foreach ($this->store->readAll() as $row) {
            $out[$row['key']] = $row['value'];
        }
        return $out;
    }

    /**
     * @param \Closure(string): ?string $convert
     */
    private function optional(EnvVar $name, \Closure $convert, ?string $default): ?string
    {
        $raw = $this->env->get($name);
        return $raw === null ? $default : $convert($raw);
    }

    private function baseUrl(): ?string
    {
        $raw = $this->env->get(EnvVar::BASE_URL);
        if ($raw === null) {
            return null;
        }
        $url = trim($raw);
        return $this->rules->isValidBaseUrl($url) ? rtrim($url, '/') : null;
    }

    private function integrationId(): ?string
    {
        $raw = $this->env->get(EnvVar::INTEGRATION_ID);
        $id = $raw === null ? '' : trim($raw);
        return $id === '' ? null : $id;
    }

    private function integrationKey(): ?string
    {
        $raw = $this->env->get(EnvVar::INTEGRATION_KEY);
        $key = $raw === null ? '' : rtrim($raw, "\r\n");
        return $key === '' ? null : $key;
    }

    private function tospCodeTypes(): ?string
    {
        return $this->optional(EnvVar::TOSP_CODE_TYPE, function (string $raw): ?string {
            $types = trim($raw);
            return $this->rules->isValidCodeTypes($types) ? $types : null;
        }, self::DEFAULT_TOSP_CODE_TYPES);
    }

    private function roleMap(): ?string
    {
        $raw = $this->env->get(EnvVar::ROLE_MAP);
        if ($raw === null) {
            return null;
        }
        $groups = ($this->knownGroups)();
        $map = [];
        foreach ($this->entries($raw) as $entry) {
            $split = strrpos($entry, '=');
            if ($split === false) {
                return null;
            }
            $group = trim(substr($entry, 0, $split));
            $role = trim(substr($entry, $split + 1));
            if (!in_array($group, $groups, true) || !$this->rules->isAllowedRole($role)) {
                return null;
            }
            $map[$group] = $role;
        }
        return $map === [] ? null : json_encode($map, self::JSON_FLAGS);
    }

    private function residencyMap(): ?string
    {
        return $this->optional(EnvVar::RESIDENCY_MAP, fn(string $raw): ?string => $this->mapFromLines($raw, $this->rules->residencyLine(...)), json_encode(self::DEFAULT_RESIDENCY_MAP, self::JSON_FLAGS));
    }

    private function tokenOverrides(): ?string
    {
        $raw = $this->env->get(EnvVar::PATIENT_TOKEN_OVERRIDES);
        return $raw === null ? null : $this->mapFromLines($raw, $this->rules->overrideLine(...));
    }

    /**
     * @param \Closure(string): ?array{string, string} $parse
     */
    private function mapFromLines(string $raw, \Closure $parse): ?string
    {
        $map = [];
        foreach ($this->entries($raw) as $entry) {
            $pair = $parse($entry);
            if ($pair === null) {
                return null;
            }
            $map[$pair[0]] = $pair[1];
        }
        return $map === [] ? null : json_encode($map, self::JSON_FLAGS);
    }

    /**
     * Entries are separated by a newline, a literal backslash and n (as a shell variable often holds one), or a
     * semicolon. Blank entries are dropped.
     *
     * @return list<string>
     */
    private function entries(string $raw): array
    {
        $entries = [];
        foreach (preg_split('/\R|;|\\\\n/', $raw) ?: [] as $entry) {
            $entry = trim($entry);
            if ($entry !== '') {
                $entries[] = $entry;
            }
        }
        return $entries;
    }
}
