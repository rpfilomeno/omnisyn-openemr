<?php

/**
 * Group assignment store that only records, for the post-commit ordering check.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use OpenEMR\Modules\OmniSyn\Provision\DemoFacility;
use OpenEMR\Modules\OmniSyn\Provision\DemoUser;
use OpenEMR\Modules\OmniSyn\Provision\DemoUserStore;

final class LoggingGroupStore implements DemoUserStore
{
    /** @var array<string, list<string>> */
    public array $assigned = [];

    public ?string $failFor = null;

    public function __construct(private readonly ResetEventLog $log)
    {
    }

    public function exists(string $username): bool
    {
        throw new \LogicException('the reset must not call exists on the creation store');
    }

    public function defaultFacility(): DemoFacility
    {
        return new DemoFacility(1, 'Synthetic Clinic');
    }

    public function create(DemoUser $user, DemoFacility $facility, string $passwordHash, string $label): int
    {
        throw new \LogicException('the reset must not call create on the creation store');
    }

    public function deleteCreated(int $id, string $username): never
    {
        throw new \LogicException('the reset must not call deleteCreated');
    }

    public function hasAclGroups(string $username): bool
    {
        return false;
    }

    public function assignGroups(DemoUser $user, array $titles): void
    {
        if ($this->failFor === $user->username) {
            throw new \RuntimeException('acl failed');
        }
        $this->log->add('acl:' . $user->username);
        $this->assigned[$user->username] = $titles;
    }
}
