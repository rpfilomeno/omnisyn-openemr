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

    public function create(DemoUser $user, DemoFacility $facility, string $passwordHash, string $label): int
    {
        $groupName = $this->defaultGroupName();
        $id = QueryUtils::inTransaction(function () use ($user, $facility, $passwordHash, $label, $groupName): int {
            // UuidRegistry::createUuid opens no transaction of its own, so the registry row rolls back with the rest.
            $uuid = UuidRegistry::getRegistryForTable('users')->createUuid();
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
                    $uuid, $user->username, self::PASSWORD_PLACEHOLDER, $user->authorized, $label,
                    $user->firstName, $user->lastName, $facility->name, $facility->id, $user->calendar,
                    $facility->name, $facility->id,
                ]
            );
            // The no-log path: the audit log must never receive the bound hash. Core does the same for credentials.
            QueryUtils::sqlStatementThrowException(
                <<<'SQL'
                INSERT INTO users_secure (id, username, password, last_update_password)
                VALUES (?, ?, ?, NOW())
                SQL,
                [$id, $user->username, $passwordHash],
                true
            );
            QueryUtils::sqlInsert(
                <<<'SQL'
                INSERT INTO `groups` (name, user)
                VALUES (?, ?)
                SQL,
                [$groupName, $user->username]
            );
            return (int) $id;
        });
        return $id;
    }

    public function deleteCreated(int $id, string $username): void
    {
        QueryUtils::inTransaction(static function () use ($id, $username): void {
            // The uuid and the ARO are looked up before the user row goes; only rows that belong to this exact user
            // id and username are removed.
            $uuid = QueryUtils::fetchSingleValue(
                <<<'SQL'
                SELECT uuid FROM users
                WHERE id = ? AND username = ?
                SQL,
                'uuid',
                [$id, $username]
            );
            $aroId = QueryUtils::fetchSingleValue(
                <<<'SQL'
                SELECT id FROM gacl_aro
                WHERE section_value = 'users' AND value = ?
                SQL,
                'id',
                [$username]
            );
            if (is_numeric($aroId)) {
                // A partly failed AclExtended::setUserAro can leave the ARO and some group links behind.
                QueryUtils::sqlStatementThrowException(
                    <<<'SQL'
                    DELETE FROM gacl_groups_aro_map
                    WHERE aro_id = ?
                    SQL,
                    [(int) $aroId]
                );
                QueryUtils::sqlStatementThrowException(
                    <<<'SQL'
                    DELETE FROM gacl_aro
                    WHERE id = ?
                    SQL,
                    [(int) $aroId]
                );
            }
            QueryUtils::sqlStatementThrowException(
                <<<'SQL'
                DELETE FROM users_secure
                WHERE id = ? AND username = ?
                SQL,
                [$id, $username],
                true
            );
            QueryUtils::sqlStatementThrowException(
                <<<'SQL'
                DELETE FROM `groups`
                WHERE user = ?
                SQL,
                [$username]
            );
            QueryUtils::sqlStatementThrowException(
                <<<'SQL'
                DELETE FROM users
                WHERE id = ? AND username = ?
                SQL,
                [$id, $username]
            );
            if (is_string($uuid) && $uuid !== '') {
                QueryUtils::sqlStatementThrowException(
                    <<<'SQL'
                    DELETE FROM uuid_registry
                    WHERE table_name = 'users' AND uuid = ?
                    SQL,
                    [$uuid]
                );
            }
        });
    }

    public function hasAclGroups(string $username): bool
    {
        $titles = AclExtended::aclGetGroupTitles($username);
        return is_array($titles) && $titles !== [];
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
