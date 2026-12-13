<?php

/**
 * Persistence boundary for demo users.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

interface DemoUserStore
{
    public function exists(string $username): bool;

    public function defaultFacility(): ?DemoFacility;

    /**
     * Writes the uuid, the user, the credentials and the group row together or not at all. Does not assign ACL
     * groups.
     *
     * @return int the new user's id
     */
    public function create(DemoUser $user, DemoFacility $facility, string $passwordHash, string $label): int;

    /**
     * Removes the rows create() wrote for this user id and username (user, credentials, group row, uuid registry row)
     * and any ARO a partly failed group assignment left, after a failed group assignment.
     */
    public function deleteCreated(int $id, string $username): void;

    /**
     * Whether the user belongs to at least one ACL group.
     */
    public function hasAclGroups(string $username): bool;

    /**
     * @param list<string> $titles
     */
    public function assignGroups(DemoUser $user, array $titles): void;
}
