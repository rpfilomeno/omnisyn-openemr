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
            $existed = $this->group->groupExists();
            $this->group->ensureGroup();
            return $report->with(Step::DemoUsers, 'access_group', $existed ? Outcome::AlreadyPresent : Outcome::Applied);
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
                $report = $report->with(Step::DemoUsers, $name, $this->repair($user, $grants));
            } catch (CryptoGenException | DbalException | \RuntimeException | \Random\RandomException $e) {
                $report = $report->withFailure(Step::DemoUsers, $name, $e::class);
            }
        }
        return $report;
    }

    /**
     * @param list<string> $grants
     */
    private function repair(DemoUser $user, array $grants): Outcome
    {
        if ($this->users->stateOf($user->username) !== DemoUserState::Demo) {
            return Outcome::Skipped;
        }
        $missing = array_values(array_diff($grants, $this->members->groupTitlesOf($user->username)));
        if ($missing === []) {
            return Outcome::AlreadyPresent;
        }
        $this->members->addGroups($user, $missing);
        return Outcome::Applied;
    }

    private function enabled(): bool
    {
        $seed = $this->env->get(EnvVar::SEED_DEMO);
        return $seed !== null && trim($seed) === '1';
    }
}
