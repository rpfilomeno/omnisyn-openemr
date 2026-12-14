<?php

/**
 * Test double: users table plus group membership behind the restore store and the group adder. Derives the state
 * the way the real store does (exactly one row carrying the marker is Demo) and records every read and write.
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
use OpenEMR\Modules\OmniSyn\Provision\DemoUserGroupAdder;
use OpenEMR\Modules\OmniSyn\Provision\DemoUserRestoreStore;
use OpenEMR\Modules\OmniSyn\Provision\DemoUsers;
use OpenEMR\Modules\OmniSyn\Provision\DemoUserState;

final class FakeGroupAdderStore implements DemoUserRestoreStore, DemoUserGroupAdder
{
    /** @var array<string, list<?string>> username => the users.info value of each row with that name */
    public array $rows = [];

    /** @var array<string, list<string>> */
    public array $groups = [];

    /** @var list<string> usernames passed to stateOf() or groupTitlesOf(), in order */
    public array $queried = [];

    /** @var list<array{op: string, username: string, titles: list<string>}> */
    public array $writes = [];

    public ?\Throwable $addFailure = null;

    /** When set, users this store does not hold itself are read from (and group writes mirrored into) this store. */
    public ?FakeDemoUserStore $source = null;

    /**
     * @param list<string> $groups
     * @param list<?string> $infos one entry per users row with this name
     */
    public function preload(string $username, array $infos, array $groups): void
    {
        $this->rows[$username] = $infos;
        $this->groups[$username] = $groups;
    }

    public function stateOf(string $username): DemoUserState
    {
        $this->queried[] = $username;
        $infos = $this->rows[$username] ?? [];
        if ($infos === [] && $this->source !== null && isset($this->source->users[$username])) {
            $infos = [$this->source->users[$username]['info']];
        }
        if ($infos === []) {
            return DemoUserState::Absent;
        }
        return count($infos) === 1 && $infos[0] === DemoUsers::LABEL ? DemoUserState::Demo : DemoUserState::Foreign;
    }

    public function defaultFacility(): DemoFacility
    {
        return new DemoFacility(1, 'Synthetic Clinic');
    }

    public function insertUser(DemoUser $user, DemoFacility $facility, string $passwordHash, string $label): int
    {
        $this->writes[] = ['op' => 'insert', 'username' => $user->username, 'titles' => []];
        return 1;
    }

    public function restoreUser(DemoUser $user, DemoFacility $facility, string $passwordHash, string $label): void
    {
        $this->writes[] = ['op' => 'restore', 'username' => $user->username, 'titles' => []];
    }

    public function groupTitlesOf(string $username): array
    {
        $this->queried[] = $username;
        if (!isset($this->groups[$username]) && $this->source !== null && isset($this->source->users[$username])) {
            return $this->source->users[$username]['groups'];
        }
        return $this->groups[$username] ?? [];
    }

    public function addGroups(DemoUser $user, array $titles): void
    {
        if ($this->addFailure !== null) {
            throw $this->addFailure;
        }
        $this->writes[] = ['op' => 'addGroups', 'username' => $user->username, 'titles' => $titles];
        $current = $this->groupTitlesOf($user->username);
        array_pop($this->queried);
        $this->groups[$user->username] = array_values(array_unique([...$current, ...$titles]));
    }

    /**
     * @return list<string> usernames written, in order
     */
    public function written(): array
    {
        return array_map(static fn (array $w): string => $w['username'], $this->writes);
    }
}
