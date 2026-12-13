<?php

/**
 * Puts the demo accounts back to the catalogue: recreated when missing, restored when marked as demo users.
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

final readonly class DemoUserResetter
{
    /**
     * @param \Closure(): list<string> $knownGroups ACL group titles that exist
     */
    public function __construct(
        private DemoUserRestoreStore $store,
        private DemoUserStore $groups,
        private PasswordHasher $hasher,
        private EnvReader $env,
        private \Closure $knownGroups,
    ) {
    }

    /**
     * The database part, to run inside the reset's transaction. A user that is not a marked demo user is never
     * written. The password is hashed once and never leaves this method.
     */
    public function restoreRows(): DemoUserRestoreResult
    {
        $known = ($this->knownGroups)();
        $facility = $this->store->defaultFacility();
        $hash = null;
        $created = 0;
        $reset = 0;
        $skipped = 0;
        $needGroups = [];
        foreach (DemoUsers::all() as $user) {
            $state = $this->store->stateOf($user->username);
            if ($state === DemoUserState::Foreign || $facility === null || array_diff($user->groupTitles, $known) !== []) {
                $skipped++;
                continue;
            }
            $hash ??= $this->hasher->hash(DemoPassword::resolve($this->env));
            if ($state === DemoUserState::Absent) {
                $this->store->insertUser($user, $facility, $hash, DemoUsers::LABEL);
                $created++;
            } else {
                $this->store->restoreUser($user, $facility, $hash, DemoUsers::LABEL);
                $reset++;
            }
            $needGroups[] = $user;
        }
        return new DemoUserRestoreResult($created, $reset, $skipped, $needGroups);
    }

    /**
     * The ACL part, after the commit: replaces each user's groups with the catalogue titles. Idempotent. A failure is
     * counted and the other users still get theirs.
     *
     * @return int users whose groups could not be assigned
     */
    public function assignGroups(DemoUserRestoreResult $restored): int
    {
        $failed = 0;
        foreach ($restored->needGroups as $user) {
            try {
                $this->groups->assignGroups($user, $user->groupTitles);
            } catch (CryptoGenException | DbalException | \RuntimeException | \Random\RandomException) {
                $failed++;
            }
        }
        return $failed;
    }
}
