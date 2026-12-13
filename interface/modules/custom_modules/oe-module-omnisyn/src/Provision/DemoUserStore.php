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

    /**
     * A row this feature created (marker in users.info) that has no ACL group at all.
     */
    public function isUnfinishedDemoUser(string $username): bool;

    public function defaultFacility(): ?DemoFacility;

    /**
     * Writes the user, the credentials and the group row together or not at all. Does not assign ACL groups.
     */
    public function create(DemoUser $user, DemoFacility $facility, string $passwordHash, string $marker): void;

    /**
     * @param list<string> $titles
     */
    public function assignGroups(DemoUser $user, array $titles): void;
}
