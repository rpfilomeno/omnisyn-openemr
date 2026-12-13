<?php

/**
 * DemoUserStore over users, users_secure, groups and the core ACL.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

use OpenEMR\Common\Acl\AclExtended;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Uuid\UuidRegistry;

final readonly class QueryUtilsDemoUserStore implements DemoUserStore
{
    /** Same placeholder core writes into users.password; the real hash lives in users_secure. */
    private const PASSWORD_PLACEHOLDER = 'NoLongerUsed';
    private const FALLBACK_GROUP = 'Default';

    public function exists(string $username): bool
    {
        $count = QueryUtils::fetchSingleValue(
            <<<'SQL'
            SELECT COUNT(*) AS present FROM users
            WHERE username = ?
            SQL,
            'present',
            [$username]
        );
        return is_numeric($count) && (int) $count > 0;
    }

    public function isUnfinishedDemoUser(string $username): bool
    {
        $info = QueryUtils::fetchSingleValue(
            <<<'SQL'
            SELECT info FROM users
            WHERE username = ?
            SQL,
            'info',
            [$username]
        );
        if ($info !== DemoUsers::MARKER) {
            return false;
        }
        $titles = AclExtended::aclGetGroupTitles($username);
        return !is_array($titles) || $titles === [];
    }

    public function defaultFacility(): ?DemoFacility
    {
        $rows = QueryUtils::fetchRecords(
            <<<'SQL'
            SELECT
                id,
                name
            FROM facility
            WHERE inactive = 0
            ORDER BY id
            LIMIT 1
            SQL
        );
        $row = $rows[0] ?? null;
        if ($row === null || !is_numeric($row['id'] ?? null) || !is_string($row['name'] ?? null)) {
            return null;
        }
        return new DemoFacility((int) $row['id'], $row['name']);
    }

    public function create(DemoUser $user, DemoFacility $facility, string $passwordHash, string $marker): void
    {
        $uuid = UuidRegistry::getRegistryForTable('users')->createUuid();
        $groupName = $this->defaultGroupName();
        QueryUtils::inTransaction(function () use ($user, $facility, $passwordHash, $marker, $uuid, $groupName): void {
            $id = QueryUtils::sqlInsert(
                <<<'SQL'
                INSERT INTO users
                (
                    uuid,
                    username,
                    password,
                    authorized,
                    info,
                    fname,
                    lname,
                    facility,
                    facility_id,
                    see_auth,
                    active, calendar, billing_facility, billing_facility_id
                )
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, 1, ?, ?, ?)
                SQL,
                [
                    $uuid, $user->username, self::PASSWORD_PLACEHOLDER, $user->authorized, $marker,
                    $user->firstName, $user->lastName, $facility->name, $facility->id, $user->calendar,
                    $facility->name, $facility->id,
                ]
            );
            QueryUtils::sqlInsert(
                <<<'SQL'
                INSERT INTO users_secure (id, username, password, last_update_password)
                VALUES (?, ?, ?, NOW())
                SQL,
                [$id, $user->username, $passwordHash]
            );
            QueryUtils::sqlInsert(
                <<<'SQL'
                INSERT INTO `groups` (name, user)
                VALUES (?, ?)
                SQL,
                [$groupName, $user->username]
            );
        });
    }

    public function assignGroups(DemoUser $user, array $titles): void
    {
        if (!AclExtended::setUserAro($titles, $user->username, $user->firstName, '', $user->lastName)) {
            throw new \RuntimeException('The ACL groups could not be assigned.');
        }
    }

    private function defaultGroupName(): string
    {
        $name = QueryUtils::fetchSingleValue(
            <<<'SQL'
            SELECT name FROM `groups`
            WHERE user = 'admin'
            ORDER BY id
            LIMIT 1
            SQL,
            'name'
        );
        return is_string($name) && $name !== '' ? $name : self::FALLBACK_GROUP;
    }
}
