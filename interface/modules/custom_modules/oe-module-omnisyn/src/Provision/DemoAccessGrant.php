<?php

/**
 * Provisioning: the dedicated demo fee-sheet ACL group and its additive membership for existing demo users.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

use Doctrine\DBAL\Exception as DbalException;
use OpenEMR\Common\Crypto\CryptoGenException;

final readonly class DemoAccessGrant
{
    public function __construct(
        private EnvReader $env,
        private DemoAccessGroupStore $group,
        private DemoUserRestoreStore $users,
        private DemoUserGroupAdder $members,
    ) {
    }

    /**
     * Creates the group and its ACL when missing. Runs only with the demo opt-in.
     */
    public function ensureGroup(): ProvisionReport
    {
        $report = new ProvisionReport();
        if (!$this->enabled()) {
            return $report;
        }
        try {
            $wrote = $this->group->ensureGroup();
            return $report->with(Step::DemoUsers, 'access_group', $wrote ? Outcome::Applied : Outcome::AlreadyPresent);
        } catch (CryptoGenException | DbalException | \RuntimeException | \Random\RandomException $e) {
            return $report->withFailure(Step::DemoUsers, 'access_group', $e::class);
        }
    }

    /**
     * Adds the missing access group to each catalogue user that is still a marked demo user. Only catalogue usernames
     * are read; a foreign, ambiguous or absent user is skipped without a write; no group is ever removed.
     */
    public function repairMembers(): ProvisionReport
    {
        $report = new ProvisionReport();
        if (!$this->enabled()) {
            return $report;
        }
        try {
            $groupExists = $this->group->groupExists();
        } catch (CryptoGenException | DbalException | \RuntimeException | \Random\RandomException $e) {
            return $report->withFailure(Step::DemoUsers, 'access_members', $e::class);
        }
        foreach (DemoUsers::all() as $user) {
            $grants = DemoUsers::ACCESS_GRANTS[$user->username] ?? [];
            if ($grants === []) {
                continue;
            }
            $name = 'access.' . $user->username;
            if (!$groupExists) {
                $report = $report->with(Step::DemoUsers, $name, Outcome::Skipped);
                continue;
            }
            try {
                $report = $this->repair($report, $user, $name, $grants);
            } catch (CryptoGenException | DbalException | \RuntimeException | \Random\RandomException $e) {
                $report = $report->withFailure(Step::DemoUsers, $name, $e::class);
            }
        }
        return $report;
    }

    /**
     * A marked demo user with no ACL group at all is left alone, as the seeder leaves it: reported `.no_groups`,
     * nothing written, so a deliberately group-less user never gains authorization from this step.
     *
     * @param list<string> $grants
     */
    private function repair(ProvisionReport $report, DemoUser $user, string $name, array $grants): ProvisionReport
    {
        if ($this->users->stateOf($user->username) !== DemoUserState::Demo) {
            return $report->with(Step::DemoUsers, $name, Outcome::Skipped);
        }
        $current = $this->members->groupTitlesOf($user->username);
        if ($current === []) {
            return $report->with(Step::DemoUsers, $name . '.no_groups', Outcome::Skipped);
        }
        $missing = array_values(array_diff($grants, $current));
        if ($missing === []) {
            return $report->with(Step::DemoUsers, $name, Outcome::AlreadyPresent);
        }
        $this->members->addGroups($user, $missing);
        return $report->with(Step::DemoUsers, $name, Outcome::Applied);
    }

    private function enabled(): bool
    {
        $seed = $this->env->get(EnvVar::SEED_DEMO);
        return $seed !== null && trim($seed) === '1';
    }
}
