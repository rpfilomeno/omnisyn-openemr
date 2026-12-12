<?php

/**
 * Maps a user's ACL groups to an OmniSyn acting role, or to none.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Auth;

final readonly class RoleResolver
{
    public function __construct(private GroupTitleProviderInterface $groups)
    {
    }

    /**
     * Superuser status is not a role. A user mapped to both roles gets the
     * least-privileged one. No mapped group means null and no call.
     *
     * @param array<string, string> $roleMap ACL group title => role value
     */
    public function resolve(string $username, array $roleMap): ?ActingRole
    {
        $found = [];
        foreach ($this->groups->titlesFor($username) as $title) {
            $role = ActingRole::tryFrom($roleMap[$title] ?? '');
            if ($role !== null) {
                $found[$role->value] = $role;
            }
        }
        if ($found === []) {
            return null;
        }
        return isset($found[ActingRole::ClinicClerk->value]) ? ActingRole::ClinicClerk : ActingRole::ClinicDoctor;
    }
}
