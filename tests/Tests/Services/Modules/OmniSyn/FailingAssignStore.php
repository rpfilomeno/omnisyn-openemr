<?php

/**
 * DemoUserStore test double: delegates to the real store; assignGroups() throws for one user, optionally after the
 * real assignment ran.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\OmniSyn;

use OpenEMR\Modules\OmniSyn\Provision\DemoFacility;
use OpenEMR\Modules\OmniSyn\Provision\DemoUser;
use OpenEMR\Modules\OmniSyn\Provision\DemoUserStore;

final readonly class FailingAssignStore implements DemoUserStore
{
    public function __construct(
        private DemoUserStore $inner,
        private string $failFor,
        private bool $assignFirst,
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
        if ($user->username !== $this->failFor) {
            $this->inner->assignGroups($user, $titles);
            return;
        }
        if ($this->assignFirst) {
            $this->inner->assignGroups($user, $titles);
        }
        throw new \RuntimeException('injected assignment failure');
    }
}
