<?php

/**
 * Provisioning step 6 (demo opt-in only): creates the synthetic login users. Never touches an existing user.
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

final readonly class DemoUserSeeder
{
    /** Publicly known credential; it exists only on a stack seeded with the demo opt-in. */
    public const DEFAULT_PASSWORD = 'demo';

    /**
     * @param \Closure(): list<string> $knownGroups ACL group titles that exist
     */
    public function __construct(
        private EnvReader $env,
        private DemoUserStore $store,
        private PasswordHasher $hasher,
        private \Closure $knownGroups,
    ) {
    }

    public function seed(): ProvisionReport
    {
        $report = new ProvisionReport();
        $seed = $this->env->get(EnvVar::SEED_DEMO);
        if ($seed === null || trim($seed) !== '1') {
            return $report;
        }
        $groups = ($this->knownGroups)();
        $facility = null;
        $facilityLoaded = false;
        $hash = null;
        foreach (DemoUsers::all() as $user) {
            $name = 'user.' . $user->username;
            try {
                if ($this->store->exists($user->username)) {
                    // An existing user is never touched, whoever created it. One with no ACL group at all is the
                    // leftover of a crash between the users commit and the group assignment: reported, not repaired.
                    $report = $this->store->hasAclGroups($user->username)
                        ? $report->with(Step::DemoUsers, $name, Outcome::AlreadyPresent)
                        : $report->with(Step::DemoUsers, $name . '.no_groups', Outcome::Skipped);
                    continue;
                }
                if (array_diff($user->groupTitles, $groups) !== []) {
                    $report = $report->with(Step::DemoUsers, $name, Outcome::Skipped);
                    continue;
                }
                if (!$facilityLoaded) {
                    $facility = $this->store->defaultFacility();
                    $facilityLoaded = true;
                }
                if ($facility === null) {
                    $report = $report->with(Step::DemoUsers, $name, Outcome::Skipped);
                    continue;
                }
                $hash ??= $this->hasher->hash($this->password());
                $id = $this->store->create($user, $facility, $hash, DemoUsers::LABEL);
                try {
                    $this->store->assignGroups($user, $user->groupTitles);
                } catch (CryptoGenException | DbalException | \RuntimeException | \Random\RandomException $e) {
                    // Never leave a login without its groups: remove what this run just created, then report it.
                    $this->store->deleteCreated($id, $user->username);
                    throw $e;
                }
                $report = $report->with(Step::DemoUsers, $name, Outcome::Applied);
            } catch (CryptoGenException | DbalException | \RuntimeException | \Random\RandomException $e) {
                $report = $report->withFailure(Step::DemoUsers, $name, $e::class);
            }
        }
        return $report;
    }

    /**
     * Read only while seeding. Unset or blank gives the default; any other value is used exactly as given.
     */
    private function password(): string
    {
        return $this->env->get(EnvVar::DEMO_PASSWORD) ?? self::DEFAULT_PASSWORD;
    }
}
