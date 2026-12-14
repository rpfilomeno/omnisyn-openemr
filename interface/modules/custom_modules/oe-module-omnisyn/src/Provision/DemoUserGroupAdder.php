<?php

/**
 * Membership boundary that adds ACL groups to a user without removing any.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

interface DemoUserGroupAdder
{
    /**
     * @return list<string> the ACL group titles the user belongs to now
     */
    public function groupTitlesOf(string $username): array;

    /**
     * Sets the user's groups to the union of the current ones and the given titles. Never removes a group.
     *
     * @param list<string> $titles
     */
    public function addGroups(DemoUser $user, array $titles): void;
}
