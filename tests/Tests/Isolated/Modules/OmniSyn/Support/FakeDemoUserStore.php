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

    public function isUnfinishedDemoUser(string $username): bool
    {
        $user = $this->users[$username] ?? null;
        return $user !== null && $user['info'] === self::MARKER && $user['groups'] === [];
    }

    public function defaultFacility(): ?DemoFacility
    {
        return $this->facility;
    }

    public function create(DemoUser $user, DemoFacility $facility, string $passwordHash, string $marker): void
    {
        if ($this->failCreateFor === $user->username) {
            throw $this->failure ?? new \RuntimeException('create failed');
        }
        $this->users[$user->username] = ['info' => $marker, 'groups' => [], 'hash' => $passwordHash];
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
                'marker' => $marker,
            ],
        ];
    }

    /**
     * @param list<string> $titles
     */
    public function assignGroups(DemoUser $user, array $titles): void
    {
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
