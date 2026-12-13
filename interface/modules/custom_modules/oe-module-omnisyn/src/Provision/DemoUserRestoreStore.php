<?php

/**
 * User table operations of the demo reset, kept apart from DemoUserStore so the provisioning contract is unchanged.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

interface DemoUserRestoreStore
{
    public function stateOf(string $username): DemoUserState;

    public function defaultFacility(): ?DemoFacility;

    /**
     * Writes the uuid, the user, the credentials and the group row, like DemoUserStore::create but WITHOUT a
     * transaction of its own, so it can run inside the reset's transaction. Does not assign ACL groups.
     *
     * @return int the new user's id
     */
    public function insertUser(DemoUser $user, DemoFacility $facility, string $passwordHash, string $label): int;

    /**
     * Puts an existing marked demo user back to the catalogue: active, profile, facility, the given password hash
     * (credentials row created when missing), password history and login and MFA failure counters cleared, the group
     * row present. Only a row that carries the label is written. Opens no transaction.
     */
    public function restoreUser(DemoUser $user, DemoFacility $facility, string $passwordHash, string $label): void;
}
