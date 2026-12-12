<?php

/**
 * Throwaway login users and ACL group memberships for the OmniSyn DB tests.
 *
 * Every user carries the marker last name, so the cleanup removes only what the tests created.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\OmniSyn;

use OpenEMR\Common\Acl\AclExtended;
use OpenEMR\Common\Database\QueryUtils;

trait OmniSynUserFixtures
{
    private const FIXTURE_LNAME = 'omnisyn-db-test';
    private const FIXTURE_USER_PREFIX = 'omnisyn-test-';

    /**
     * @param list<string> $groupTitles
     * @return array{id: int, username: string}
     */
    private function createUser(string $suffix, int $active, array $groupTitles): array
    {
        $username = self::FIXTURE_USER_PREFIX . $suffix;
        $id = QueryUtils::sqlInsert(
            'INSERT INTO `users` (`username`, `password`, `fname`, `lname`, `active`, `authorized`) VALUES (?, ?, ?, ?, ?, 0)',
            [$username, 'NoLogin', 'Fixture', self::FIXTURE_LNAME, $active]
        );
        if ($groupTitles !== []) {
            AclExtended::setUserAro($groupTitles, $username, 'Fixture', '', self::FIXTURE_LNAME);
        }
        return ['id' => $id, 'username' => $username];
    }

    private function groupTitle(string $groupValue): string
    {
        $title = QueryUtils::fetchSingleValue(
            'SELECT name FROM gacl_aro_groups WHERE value = ?',
            'name',
            [$groupValue]
        );
        $this->assertIsString($title, 'the stock ACL group ' . $groupValue . ' exists');
        return $title;
    }

    private function removeFixtureUsers(): void
    {
        $names = QueryUtils::fetchTableColumn(
            'SELECT username FROM users WHERE lname = ?',
            'username',
            [self::FIXTURE_LNAME]
        );
        foreach ($names as $name) {
            $aroIds = QueryUtils::fetchTableColumn(
                "SELECT id FROM gacl_aro WHERE section_value = 'users' AND value = ?",
                'id',
                [$name]
            );
            foreach ($aroIds as $aroId) {
                QueryUtils::sqlStatementThrowException('DELETE FROM gacl_groups_aro_map WHERE aro_id = ?', [$aroId]);
                QueryUtils::sqlStatementThrowException('DELETE FROM gacl_aro WHERE id = ?', [$aroId]);
            }
        }
        QueryUtils::sqlStatementThrowException('DELETE FROM users WHERE lname = ?', [self::FIXTURE_LNAME]);
    }
}
