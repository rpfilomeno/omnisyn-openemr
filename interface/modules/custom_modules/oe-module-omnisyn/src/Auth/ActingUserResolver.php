<?php

/**
 * Builds the acting user for the session user, or none when the role is not mapped.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Auth;

use OpenEMR\Modules\OmniSyn\Mapping\FacilityTokenFactory;
use OpenEMR\Modules\OmniSyn\Web\SessionUser;

final readonly class ActingUserResolver
{
    /**
     * @param array<string, string> $roleMap ACL group title => role value
     */
    public function __construct(
        private RoleResolver $roles,
        private FacilityTokenFactory $facilities,
        private array $roleMap,
    ) {
    }

    /**
     * Null means the user has no mapped role: no call is made and no event is queued.
     */
    public function resolve(SessionUser $user, int $facilityId): ?ActingUser
    {
        $role = $this->roles->resolve($user->username, $this->roleMap);
        if ($role === null) {
            return null;
        }
        return new ActingUser((string) $user->id, $role, $this->facilities->forFacility($facilityId));
    }
}
