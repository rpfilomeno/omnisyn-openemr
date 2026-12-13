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

final readonly class DemoRoleMapMerger
{
    private const JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT;

    /**
     * @param \Closure(): list<string> $knownGroups ACL group titles that exist
     */
    public function __construct(
        private EnvReader $env,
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
        $map = $this->repository->load()->roleMap;
        $groups = ($this->knownGroups)();
        $added = false;
        foreach (DemoUsers::ROLE_MAP as $title => $role) {
            $name = 'role_map.' . $title;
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
}
