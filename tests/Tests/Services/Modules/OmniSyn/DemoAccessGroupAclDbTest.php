<?php

/**
 * Plan omnisyn-deploy-fixes, criteria 16 and 17 against the real ACL: the adapter creates one ARO group with one ACL
 * whose only ACO is acct/bill, is idempotent, and a member passes acct/bill and nothing wider.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\OmniSyn;

use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Gacl\GaclApi;
use OpenEMR\Modules\OmniSyn\Provision\AclDemoAccessGroupStore;
use OpenEMR\Modules\OmniSyn\Provision\DemoUser;
use OpenEMR\Modules\OmniSyn\Provision\DemoUsers;
use OpenEMR\Modules\OmniSyn\Provision\QueryUtilsDemoUserStore;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

#[Group('omnisyn')]
#[Group('omnisyn-db')]
final class DemoAccessGroupAclDbTest extends OmniSynDbTestCase
{
    use OmniSynUserFixtures;

    /** @var list<string> every table the ACL layer and the fixtures write */
    private const TOUCHED = [
        'gacl_acl', 'gacl_acl_seq', 'gacl_aco_map', 'gacl_aro', 'gacl_aro_seq', 'gacl_aro_map', 'gacl_aro_groups',
        'gacl_aro_groups_id_seq', 'gacl_aro_groups_map', 'gacl_axo_groups_map', 'gacl_axo_map',
        'gacl_groups_aro_map',
    ];

    /** @var array<string, list<array<string, mixed>>> */
    private array $aclBackup = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::TOUCHED as $table) {
            $this->aclBackup[$table] = self::backupTable($table);
        }
        $this->removeAccessGroup();
    }

    protected function tearDown(): void
    {
        try {
            try {
                // users and groups are not snapshotted: a failed restore of those would truncate shared tables.
                QueryUtils::sqlStatementThrowException(
                    'DELETE FROM `groups` WHERE `user` IN (SELECT username FROM users WHERE lname = ?)',
                    [self::FIXTURE_LNAME]
                );
                $this->removeFixtureUsers();
            } finally {
                // Only restore from a complete snapshot: a setUp that failed part-way has nothing safe to restore.
                if (count($this->aclBackup) === count(self::TOUCHED)) {
                    QueryUtils::inTransaction(function (): void {
                        foreach (self::TOUCHED as $table) {
                            if (!self::sameRows(self::backupTable($table), $this->aclBackup[$table])) {
                                self::restoreTable($table, $this->aclBackup[$table]);
                            }
                        }
                    });
                }
                $this->aclBackup = [];
            }
        } finally {
            parent::tearDown();
        }
    }

    /**
     * Starts every test from "the group does not exist", whatever provisioning did on this database.
     */
    private function removeAccessGroup(): void
    {
        $gacl = new GaclApi();
        $aclIds = QueryUtils::fetchTableColumn(
            <<<'SQL'
            SELECT m.acl_id AS id
            FROM gacl_aro_groups_map AS m
            INNER JOIN gacl_aro_groups AS g ON g.id = m.group_id
            WHERE g.name = ?
            SQL,
            'id',
            [DemoUsers::ACCESS_GROUP]
        );
        foreach ($aclIds as $aclId) {
            $gacl->del_acl(self::asInt($aclId));
        }
        foreach (QueryUtils::fetchTableColumn('SELECT id FROM gacl_aro_groups WHERE name = ?', 'id', [DemoUsers::ACCESS_GROUP]) as $groupId) {
            $gacl->del_group(self::asInt($groupId), true, 'ARO');
        }
        $this->assertSame(0, $this->groupCount(), 'precondition: the access group is gone');
    }

    private function groupCount(): int
    {
        return self::asInt(QueryUtils::fetchSingleValue(
            'SELECT COUNT(*) AS n FROM gacl_aro_groups WHERE name = ?',
            'n',
            [DemoUsers::ACCESS_GROUP]
        ));
    }

    /**
     * @return list<int> ids of the ACLs attached to the access group
     */
    private function aclIds(): array
    {
        $ids = [];
        foreach (QueryUtils::fetchTableColumn(
            <<<'SQL'
            SELECT m.acl_id AS id
            FROM gacl_aro_groups_map AS m
            INNER JOIN gacl_aro_groups AS g ON g.id = m.group_id
            WHERE g.name = ?
            ORDER BY m.acl_id
            SQL,
            'id',
            [DemoUsers::ACCESS_GROUP]
        ) as $id) {
            $ids[] = self::asInt($id);
        }
        return $ids;
    }

    /**
     * @return list<string> "section/value" of every ACO of the ACL
     */
    private function acos(int $aclId): array
    {
        $out = [];
        foreach (self::fetchRows('SELECT section_value, value FROM gacl_aco_map WHERE acl_id = ? ORDER BY section_value, value', [$aclId]) as $row) {
            $section = $row['section_value'];
            $value = $row['value'];
            $this->assertIsString($section);
            $this->assertIsString($value);
            $out[] = $section . '/' . $value;
        }
        return $out;
    }

    #[Test]
    public function ensureGroupCreatesOneGroupWithOneAclGrantingExactlyAcctBillAndTheSecondCallAddsNothing(): void
    {
        $store = new AclDemoAccessGroupStore();
        $this->assertFalse($store->groupExists());

        $first = $store->ensureGroup();

        $this->assertTrue($first, 'the first call wrote the group and its ACL');
        $this->assertTrue($store->groupExists());
        $this->assertSame(1, $this->groupCount());
        $acls = $this->aclIds();
        $this->assertCount(1, $acls);
        $this->assertSame(['acct/bill'], $this->acos($acls[0]));
        $acl = self::fetchRows('SELECT allow, enabled FROM gacl_acl WHERE id = ?', [$acls[0]]);
        $this->assertCount(1, $acl);
        $this->assertSame(1, self::asInt($acl[0]['allow']), 'allow');
        $this->assertSame(1, self::asInt($acl[0]['enabled']), 'enabled');
        $tables = ['gacl_aro_groups', 'gacl_acl', 'gacl_aco_map', 'gacl_aro_groups_map'];
        $before = [];
        foreach ($tables as $table) {
            $before[$table] = self::backupTable($table);
        }

        $second = $store->ensureGroup();

        $this->assertFalse($second, 'both already existed, nothing was written');
        $this->assertSame(1, $this->groupCount(), 'no second group');
        $this->assertSame($acls, $this->aclIds(), 'no second ACL');
        foreach ($tables as $table) {
            $this->assertTrue(self::sameRows($before[$table], self::backupTable($table)), 'the second call changed no row of ' . $table);
        }
    }

    #[Test]
    public function aGroupThatLostItsAclGetsTheAclBackAndIsReportedAsWritten(): void
    {
        $store = new AclDemoAccessGroupStore();
        $store->ensureGroup();
        $gacl = new GaclApi();
        foreach ($this->aclIds() as $aclId) {
            $gacl->del_acl($aclId);
        }
        $this->assertSame([], $this->aclIds());

        $this->assertTrue($store->ensureGroup());

        $this->assertSame(1, $this->groupCount());
        $acls = $this->aclIds();
        $this->assertCount(1, $acls);
        $this->assertSame(['acct/bill'], $this->acos($acls[0]));
    }

    #[Test]
    public function aMemberAddedThroughTheRealPathPassesAcctBillAndNothingWider(): void
    {
        $fixture = $this->createUser('fee-sheet-member', 1, []);
        $username = $fixture['username'];
        $store = new AclDemoAccessGroupStore();
        $store->ensureGroup();
        $this->assertFalse(AclMain::aclCheckCore('acct', 'bill', $username), 'before joining the group the user has no acct/bill');

        $adder = new QueryUtilsDemoUserStore();
        $adder->addGroups(new DemoUser($username, 'Fixture', self::FIXTURE_LNAME, [], 0, 0), [DemoUsers::ACCESS_GROUP]);

        $this->assertSame([DemoUsers::ACCESS_GROUP], $adder->groupTitlesOf($username));
        $this->assertTrue(AclMain::aclCheckCore('acct', 'bill', $username));
        $this->assertFalse(AclMain::aclCheckCore('acct', 'bill', $username, 'write'), 'the group grants view, not write');
        $this->assertFalse(AclMain::aclCheckCore('acct', 'eob', $username));
        $this->assertFalse(AclMain::aclCheckCore('acct', 'rep_a', $username));
        $this->assertFalse(AclMain::aclCheckCore('admin', 'super', $username));
    }

    #[Test]
    public function addingTheGroupKeepsTheStockGroupsTheUserAlreadyHad(): void
    {
        $stock = $this->groupTitle('front');
        $fixture = $this->createUser('keeps-groups', 1, [$stock]);
        $store = new AclDemoAccessGroupStore();
        $store->ensureGroup();
        $adder = new QueryUtilsDemoUserStore();

        $adder->addGroups(new DemoUser($fixture['username'], 'Fixture', self::FIXTURE_LNAME, [], 0, 0), [DemoUsers::ACCESS_GROUP]);

        $titles = $adder->groupTitlesOf($fixture['username']);
        sort($titles);
        $expected = [$stock, DemoUsers::ACCESS_GROUP];
        sort($expected);
        $this->assertSame($expected, $titles);
    }
}
