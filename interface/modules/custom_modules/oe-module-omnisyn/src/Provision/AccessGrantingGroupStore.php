<?php

/**
 * DemoUserStore decorator that appends the catalogue's extra access groups when groups are assigned.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

final readonly class AccessGrantingGroupStore implements DemoUserStore
{
    public function __construct(
        private DemoUserStore $inner,
        private DemoAccessGroupStore $accessGroup,
    ) {
    }

    public function exists(string $username): bool
    {
        return $this->inner->exists($username);
    }

    public function defaultFacility(): ?DemoFacility
    {
        return $this->inner->defaultFacility();
    }

    public function create(DemoUser $user, DemoFacility $facility, string $passwordHash, string $label): int
    {
        return $this->inner->create($user, $facility, $passwordHash, $label);
    }

    public function deleteCreated(int $id, string $username): void
    {
        $this->inner->deleteCreated($id, $username);
    }

    public function hasAclGroups(string $username): bool
    {
        return $this->inner->hasAclGroups($username);
    }

    public function assignGroups(DemoUser $user, array $titles): void
    {
        $grants = DemoUsers::ACCESS_GRANTS[$user->username] ?? [];
        // An empty set means "no group at all" and stays that way; a grant must never make such a user group-ful.
        if ($titles === [] || $grants === [] || !$this->accessGroup->groupExists()) {
            $this->inner->assignGroups($user, $titles);
            return;
        }
        $this->inner->assignGroups($user, array_values(array_unique([...$titles, ...$grants])));
    }
}
