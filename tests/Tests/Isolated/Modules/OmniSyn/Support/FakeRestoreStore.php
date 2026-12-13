<?php

/**
 * Test double: the user restore store over an in-memory table of users, recording every write.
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
use OpenEMR\Modules\OmniSyn\Provision\DemoUserRestoreStore;
use OpenEMR\Modules\OmniSyn\Provision\DemoUserState;

final class FakeRestoreStore implements DemoUserRestoreStore
{
    /** @var array<string, DemoUserState> */
    public array $states = [];

    public ?DemoFacility $facility;

    /** @var list<array{op: string, username: string, hash: string, label: string}> */
    public array $writes = [];

    public ?string $failFor = null;

    public ?ResetEventLog $log = null;

    public function __construct()
    {
        $this->facility = new DemoFacility(1, 'Synthetic Clinic');
    }

    public function stateOf(string $username): DemoUserState
    {
        return $this->states[$username] ?? DemoUserState::Absent;
    }

    public function defaultFacility(): ?DemoFacility
    {
        return $this->facility;
    }

    public function insertUser(DemoUser $user, DemoFacility $facility, string $passwordHash, string $label): int
    {
        $this->maybeFail($user->username);
        $this->log?->add('users.insert:' . $user->username);
        $this->writes[] = ['op' => 'insert', 'username' => $user->username, 'hash' => $passwordHash, 'label' => $label];
        $this->states[$user->username] = DemoUserState::Demo;
        return 500 + count($this->writes);
    }

    public function restoreUser(DemoUser $user, DemoFacility $facility, string $passwordHash, string $label): void
    {
        $this->maybeFail($user->username);
        $this->log?->add('users.restore:' . $user->username);
        $this->writes[] = ['op' => 'restore', 'username' => $user->username, 'hash' => $passwordHash, 'label' => $label];
    }

    private function maybeFail(string $username): void
    {
        if ($this->failFor === $username) {
            throw new \RuntimeException('write failed');
        }
    }

    /**
     * @return list<string>
     */
    public function written(): array
    {
        return array_map(static fn (array $w): string => $w['username'], $this->writes);
    }
}
