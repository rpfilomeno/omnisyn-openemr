<?php

/**
 * In-memory DemoUserStore. Records every write so a test can prove what was (not) written.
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

final class FakeDemoUserStore implements DemoUserStore
{
    /** The marker text the plan fixes for users.info. */
    public const MARKER = 'OmniSyn demo user';

    /** @var array<string, array{info: ?string, groups: list<string>, hash: string}> */
    public array $users = [];

    public ?DemoFacility $facility;

    /** @var list<array{op: string, username: string, detail: array<string, mixed>}> writes only (create, assign) */
    public array $writes = [];

    /** Username whose create() throws, after "writing" nothing (the real store rolls back). */
    public ?string $failCreateFor = null;

    public ?\Throwable $failure = null;

    /** Username whose assignGroups() throws. */
    public ?string $failAssignFor = null;

    public ?\Throwable $assignFailure = null;

    private int $nextId = 100;

    /** @var array<string, int> */
    private array $ids = [];

    public function __construct()
    {
        $this->facility = new DemoFacility(1, 'Synthetic Clinic');
    }

    /**
     * @param list<string> $groups
     */
    public function preload(string $username, ?string $info, array $groups, string $hash = 'PRELOADED-HASH'): void
    {
        $this->users[$username] = ['info' => $info, 'groups' => $groups, 'hash' => $hash];
    }

    public function exists(string $username): bool
    {
        return isset($this->users[$username]);
    }

    public function defaultFacility(): ?DemoFacility
    {
        return $this->facility;
    }

    public function create(DemoUser $user, DemoFacility $facility, string $passwordHash, string $label): int
    {
        if ($this->failCreateFor === $user->username) {
            throw $this->failure ?? new \RuntimeException('create failed');
        }
        $id = $this->nextId++;
        $this->users[$user->username] = ['info' => $label, 'groups' => [], 'hash' => $passwordHash];
        $this->ids[$user->username] = $id;
        $this->writes[] = [
            'op' => 'create',
            'username' => $user->username,
            'detail' => [
                'firstName' => $user->firstName,
                'lastName' => $user->lastName,
                'groupTitles' => $user->groupTitles,
                'authorized' => $user->authorized,
                'calendar' => $user->calendar,
                'facility' => $facility,
                'hash' => $passwordHash,
                'marker' => $label,
            ],
        ];
        return $id;
    }

    public function deleteCreated(int $id, string $username): void
    {
        $this->writes[] = ['op' => 'delete', 'username' => $username, 'detail' => ['id' => $id]];
        unset($this->users[$username], $this->ids[$username]);
    }

    public function hasAclGroups(string $username): bool
    {
        return ($this->users[$username]['groups'] ?? []) !== [];
    }

    /**
     * @param list<string> $titles
     */
    public function assignGroups(DemoUser $user, array $titles): void
    {
        if ($this->failAssignFor === $user->username) {
            throw $this->assignFailure ?? new \RuntimeException('assign failed');
        }
        $this->writes[] = ['op' => 'assign', 'username' => $user->username, 'detail' => ['titles' => $titles]];
        $current = $this->users[$user->username] ?? ['info' => null, 'groups' => [], 'hash' => ''];
        $current['groups'] = $titles;
        $this->users[$user->username] = $current;
    }

    /**
     * @return list<string> usernames passed to create(), in order
     */
    public function created(): array
    {
        return array_values(array_map(
            static fn (array $w): string => $w['username'],
            array_filter($this->writes, static fn (array $w): bool => $w['op'] === 'create')
        ));
    }

    /**
     * @return list<string> usernames passed to deleteCreated(), in order
     */
    public function deleted(): array
    {
        return array_values(array_map(
            static fn (array $w): string => $w['username'],
            array_filter($this->writes, static fn (array $w): bool => $w['op'] === 'delete')
        ));
    }

    /**
     * @return list<string> usernames passed to assignGroups(), in order
     */
    public function assigned(): array
    {
        return array_values(array_map(
            static fn (array $w): string => $w['username'],
            array_filter($this->writes, static fn (array $w): bool => $w['op'] === 'assign')
        ));
    }
}
