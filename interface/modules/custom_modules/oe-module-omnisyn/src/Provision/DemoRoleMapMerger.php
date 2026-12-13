<?php

/**
 * Adds the demo users' ACL group titles to the stored role map, never replacing an entry an admin set.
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
use OpenEMR\Modules\OmniSyn\Settings\SettingsStore;

final readonly class DemoRoleMapMerger
{
    private const JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    /**
     * @param \Closure(): list<string> $knownGroups ACL group titles that exist
     */
    public function __construct(
        private EnvReader $env,
        private SettingsStore $store,
        private SettingsRepositoryInterface $repository,
        private \Closure $knownGroups,
    ) {
    }

    public function merge(): ProvisionReport
    {
        $report = new ProvisionReport();
        $seed = $this->env->get(EnvVar::SEED_DEMO);
        if ($seed === null || trim($seed) !== '1') {
            return $report;
        }
        $map = $this->storedMap();
        if ($map === null) {
            // A stored value that is not a plain object of strings belongs to an admin; it is never rewritten.
            return $report->with(Step::DemoUsers, 'role_map', Outcome::Skipped);
        }
        $groups = ($this->knownGroups)();
        $added = false;
        $freshMap = $map === [];
        foreach (DemoUsers::ROLE_MAP as $title => $role) {
            $name = 'role_map.' . $title;
            if ($title === DemoUsers::ADMIN_GROUP && !$freshMap) {
                // An admin may have left Administrators out on purpose: only a fresh deploy gets that entry.
                continue;
            }
            if (array_key_exists($title, $map)) {
                $report = $report->with(Step::DemoUsers, $name, Outcome::AlreadyPresent);
                continue;
            }
            if (!in_array($title, $groups, true)) {
                $report = $report->with(Step::DemoUsers, $name, Outcome::Skipped);
                continue;
            }
            $map[$title] = $role;
            $added = true;
            $report = $report->with(Step::DemoUsers, $name, Outcome::Applied);
        }
        if ($added) {
            $this->repository->save([SettingsRepository::KEY_ROLE_MAP => json_encode($map, self::JSON_FLAGS)], null);
        }
        $aggregate = match (true) {
            $added => Outcome::Applied,
            $report->labels(Outcome::Skipped) !== [] => Outcome::Skipped,
            default => Outcome::AlreadyPresent,
        };
        return $report->with(Step::DemoUsers, 'role_map', $aggregate);
    }

    /**
     * The raw stored role map, entries exactly as stored. An absent row, a blank value or an empty object gives an
     * empty map. Null when the value is not a JSON object, or holds any entry whose value is not a string.
     *
     * @return array<string, string>|null
     */
    private function storedMap(): ?array
    {
        $raw = '';
        foreach ($this->store->readAll() as $row) {
            if ($row['key'] === SettingsRepository::KEY_ROLE_MAP) {
                $raw = $row['value'];
                break;
            }
        }
        if (trim($raw) === '') {
            return [];
        }
        try {
            $decoded = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!$decoded instanceof \stdClass) {
            return null;
        }
        $map = [];
        foreach (get_object_vars($decoded) as $title => $role) {
            if (!is_string($role)) {
                return null;
            }
            $map[(string) $title] = $role;
        }
        return $map;
    }
}
