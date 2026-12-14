<?php

/**
 * Plan omnisyn-demo-users, DB-backed criteria 1 to 13 and 15 to 19: the real store, the real core AuthHash, the
 * real AclExtended and the module's real RoleResolver. Everything the tests touch is restored afterwards.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\OmniSyn;

use OpenEMR\Common\Acl\AclExtended;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Auth\AuthHash;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Modules\OmniSyn\Auth\AclGroupTitleProvider;
use OpenEMR\Modules\OmniSyn\Auth\ActingRole;
use OpenEMR\Modules\OmniSyn\Auth\ActingUserResolver;
use OpenEMR\Modules\OmniSyn\Auth\ActorRoleLookup;
use OpenEMR\Modules\OmniSyn\Auth\RoleResolver;
use OpenEMR\Modules\OmniSyn\Mapping\FacilityTokenFactory;
use OpenEMR\Modules\OmniSyn\Provision\AuthHashPasswordHasher;
use OpenEMR\Modules\OmniSyn\Provision\DemoUsers;
use OpenEMR\Modules\OmniSyn\Provision\DemoUserSeeder;
use OpenEMR\Modules\OmniSyn\Provision\EnvVar;
use OpenEMR\Modules\OmniSyn\Provision\Outcome;
use OpenEMR\Modules\OmniSyn\Provision\ProcessEnvReader;
use OpenEMR\Modules\OmniSyn\Provision\ProvisionReport;
use OpenEMR\Modules\OmniSyn\Provision\QueryUtilsDemoUserStore;
use OpenEMR\Modules\OmniSyn\Provision\Step;
use OpenEMR\Modules\OmniSyn\ServiceFactory;
use OpenEMR\Modules\OmniSyn\Web\SessionUser;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeClock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;

#[Group('omnisyn')]
#[Group('omnisyn-db')]
#[Group('omnisyn-acceptance')]
final class DemoUsersDbTest extends ProvisionDbTestCase
{
    private const USERS = ['demo_clerk', 'demo_doctor', 'demo_billing'];
    private const BLOCKER = 'demo_blocker';
    private const MARKER = 'OmniSyn demo user';
    private const OVERRIDE = 'Other1!pw';
    private const GROUPS = [
        'demo_clerk' => ['Clinicians', 'Front Office'],
        'demo_doctor' => ['Physicians'],
        'demo_billing' => ['Accounting', 'Clinicians'],
    ];
    private const ROLE_MAP = [
        'Front Office' => 'CLINIC_CLERK',
        'Physicians' => 'CLINIC_DOCTOR',
        'Accounting' => 'CLINIC_CLERK',
        'Administrators' => 'CLINIC_DOCTOR',
    ];
    private const PASSWORD_GLOBALS = ['secure_password', 'gbl_minimum_password_length', 'password_history', 'password_expiration_days'];
    /** @var list<string> */
    private const USER_TABLES = ['users', 'users_secure', 'groups', 'uuid_registry', 'gacl_aro', 'gacl_groups_aro_map'];

    /** @var array<string, list<array<string, mixed>>> */
    private array $userBackup = [];

    /** @var list<array<string, mixed>> */
    private array $facilityBackup = [];

    private int $logMark = 0;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::USER_TABLES as $table) {
            $this->userBackup[$table] = self::backupTable($table);
        }
        $this->facilityBackup = self::fetchRows('SELECT id, inactive FROM facility');
        $this->logMark = self::asInt(QueryUtils::fetchSingleValue('SELECT COALESCE(MAX(id), 0) AS n FROM log', 'n'));
        $this->removeDemoRows();
        QueryUtils::sqlStatementThrowException("DELETE FROM omnisyn_settings WHERE setting_key = 'role_map'");
    }

    protected function tearDown(): void
    {
        foreach ($this->facilityBackup as $row) {
            QueryUtils::sqlStatementThrowException('UPDATE facility SET inactive = ? WHERE id = ?', [$row['inactive'], $row['id']]);
        }
        $this->restoreGroupTitles();
        $this->removeDemoRows();
        foreach (self::USER_TABLES as $table) {
            if (self::backupTable($table) !== $this->userBackup[$table]) {
                self::restoreTable($table, $this->userBackup[$table]);
            }
        }
        QueryUtils::sqlStatementThrowException('DELETE FROM log WHERE id > ?', [$this->logMark]);
        $this->userBackup = [];
        parent::tearDown();
    }

    // ---- helpers ---------------------------------------------------------------------------------------------

    private function removeDemoRows(): void
    {
        $this->removeRowsFor([...self::USERS, self::BLOCKER]);
    }

    /**
     * @param list<string> $names
     */
    private function removeRowsFor(array $names): void
    {
        foreach ($names as $name) {
            foreach (QueryUtils::fetchTableColumn('SELECT uuid FROM users WHERE username = ?', 'uuid', [$name]) as $uuid) {
                QueryUtils::sqlStatementThrowException("DELETE FROM uuid_registry WHERE table_name = 'users' AND uuid = ?", [$uuid]);
            }
            foreach (QueryUtils::fetchTableColumn("SELECT id FROM gacl_aro WHERE section_value = 'users' AND value = ?", 'id', [$name]) as $aroId) {
                QueryUtils::sqlStatementThrowException('DELETE FROM gacl_groups_aro_map WHERE aro_id = ?', [$aroId]);
                QueryUtils::sqlStatementThrowException('DELETE FROM gacl_aro WHERE id = ?', [$aroId]);
            }
            QueryUtils::sqlStatementThrowException('DELETE FROM users_secure WHERE username = ?', [$name]);
            QueryUtils::sqlStatementThrowException('DELETE FROM `groups` WHERE `user` = ?', [$name]);
            QueryUtils::sqlStatementThrowException('DELETE FROM users WHERE username = ?', [$name]);
        }
    }

    /**
     * @param array<string, string> $extra by EnvVar case name
     */
    private function seed(array $extra = []): ProvisionReport
    {
        $this->setEnv(self::trio(['SEED_DEMO' => '1'] + $extra));
        return self::provisioner()->run();
    }

    /**
     * @return array<string, mixed>
     */
    private static function userRow(string $username): array
    {
        $rows = self::fetchRows('SELECT * FROM users WHERE username = ?', [$username]);
        self::assertCount(1, $rows, 'exactly one users row for ' . $username);
        return $rows[0];
    }

    /**
     * @return array<string, mixed>
     */
    private static function secureRow(string $username): array
    {
        $rows = self::fetchRows('SELECT * FROM users_secure WHERE username = ?', [$username]);
        self::assertCount(1, $rows, 'exactly one users_secure row for ' . $username);
        return $rows[0];
    }

    /**
     * @return list<string>|null
     */
    private static function titles(string $username): ?array
    {
        $titles = AclExtended::aclGetGroupTitles($username);
        return is_array($titles) ? array_values(array_map(static fn (mixed $t): string => is_string($t) ? $t : '', $titles)) : null;
    }

    private static function userCount(): int
    {
        return self::asInt(QueryUtils::fetchSingleValue(
            'SELECT COUNT(*) AS n FROM users WHERE username IN (?, ?, ?)',
            'n',
            self::USERS
        ));
    }

    private static function aroCount(): int
    {
        return self::asInt(QueryUtils::fetchSingleValue(
            "SELECT COUNT(*) AS n FROM gacl_aro WHERE section_value = 'users' AND value IN (?, ?, ?)",
            'n',
            self::USERS
        ));
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function defaultFacilityRow(): ?array
    {
        return self::fetchRows('SELECT id, name FROM facility WHERE inactive = 0 ORDER BY id LIMIT 1')[0] ?? null;
    }

    /**
     * @return array<string, string> the stored role map
     */
    private static function storedRoleMap(): array
    {
        $raw = self::setting('role_map');
        if ($raw === null) {
            return [];
        }
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        $out = [];
        foreach ($decoded as $key => $value) {
            self::assertIsString($value);
            $out[(string) $key] = $value;
        }
        return $out;
    }

    /**
     * @param array<string, string> $map
     * @return array<string, string>
     */
    private static function sortedMap(array $map): array
    {
        ksort($map);
        return $map;
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private static function snapshot(): array
    {
        $out = [];
        foreach (['users', 'users_secure', 'groups', 'gacl_aro', 'gacl_groups_aro_map', 'uuid_registry', 'omnisyn_settings'] as $table) {
            $out[$table] = self::fetchRows('SELECT * FROM `' . $table . '` ORDER BY 1, 2');
        }
        return $out;
    }

    private function restoreGroupTitles(): void
    {
        QueryUtils::sqlStatementThrowException("UPDATE gacl_aro_groups SET name = 'Accounting' WHERE name = 'Accounting-renamed-by-test'");
    }

    private function roleLookup(): ActorRoleLookup
    {
        return new ActorRoleLookup(new RoleResolver(new AclGroupTitleProvider()), (new ServiceFactory(clock: new FakeClock()))->settings()->roleMap);
    }

    // ---- gating ----------------------------------------------------------------------------------------------

    /**
     * @return array<string, array{array<string, string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function demoOffProvider(): array
    {
        return [
            'unset' => [['DEMO_PASSWORD' => self::OVERRIDE]],
            'zero' => [['SEED_DEMO' => '0', 'DEMO_PASSWORD' => self::OVERRIDE]],
            'true word' => [['SEED_DEMO' => 'true', 'DEMO_PASSWORD' => self::OVERRIDE]],
            'blank' => [['SEED_DEMO' => ' ', 'DEMO_PASSWORD' => self::OVERRIDE]],
        ];
    }

    /**
     * @param array<string, string> $env
     */
    #[Test]
    #[DataProvider('demoOffProvider')]
    public function withoutTheExactOptInNothingDemoExists(array $env): void
    {
        $this->setEnv(self::trio($env));

        self::provisioner()->run();

        $this->assertSame(0, self::userCount());
        $this->assertSame(0, self::aroCount());
        $this->assertSame(0, self::asInt(QueryUtils::fetchSingleValue('SELECT COUNT(*) AS n FROM users_secure WHERE username IN (?, ?, ?)', 'n', self::USERS)));
        $this->assertNull(self::setting('role_map'), 'no demo role-map entry');
    }

    #[Test]
    public function theSettingsOnlyEntryNeverCreatesDemoUsers(): void
    {
        $this->setEnv(self::trio(['SEED_DEMO' => '1']));

        self::provisioner()->runSettings();

        $this->assertSame(0, self::userCount());
        $this->assertNull(self::setting('role_map'));
    }

    // ---- users, password, groups ---------------------------------------------------------------------------

    #[Test]
    public function withTheOptInAndNoPasswordEachUserRowHasTheCatalogueValues(): void
    {
        $facility = self::defaultFacilityRow();
        $this->assertNotNull($facility, 'the test database has an active facility');

        $report = $this->seed();

        $this->assertFalse($report->hasFailed());
        foreach (self::USERS as $username) {
            $this->assertSame(Outcome::Applied, $report->outcome(Step::DemoUsers, 'user.' . $username), $username);
            $row = self::userRow($username);
            $this->assertSame(1, self::asInt($row['active']), $username);
            $this->assertSame(1, self::asInt($row['see_auth']), $username);
            $this->assertSame(self::asInt($facility['id']), self::asInt($row['facility_id']), $username);
            $this->assertSame($facility['name'], $row['facility'], $username);
            $this->assertSame(self::MARKER, $row['info'], $username);
            $this->assertIsString($row['uuid']);
            $this->assertSame(16, strlen($row['uuid']), $username);
            $this->assertNotSame('demo', $row['password'], $username . ': no plaintext in users.password');
            $this->assertSame($username === 'demo_doctor' ? 1 : 0, self::asInt($row['authorized']), $username);
        }
    }

    #[Test]
    public function theStoredHashVerifiesAgainstDemoAndNotAgainstAWrongPassword(): void
    {
        $this->seed();

        foreach (self::USERS as $username) {
            $user = self::userRow($username);
            $secure = self::secureRow($username);
            $this->assertSame(self::asInt($user['id']), self::asInt($secure['id']), $username);
            $this->assertNotNull($secure['last_update_password'], $username);
            $hash = $secure['password'];
            $this->assertIsString($hash);
            $this->assertNotSame('', $hash);
            $this->assertNotSame('demo', $hash);
            $good = 'demo';
            $bad = 'wrong';
            $this->assertTrue(AuthHash::passwordVerify($good, $hash), $username);
            $this->assertFalse(AuthHash::passwordVerify($bad, $hash), $username);
            $this->assertTrue(AuthHash::hashValid($hash), $username . ': a hash the core accepts');
        }
    }

    #[Test]
    public function theOverridePasswordWorksAndDemoDoesNot(): void
    {
        $this->seed(['DEMO_PASSWORD' => self::OVERRIDE]);

        foreach (self::USERS as $username) {
            $hash = self::secureRow($username)['password'];
            $this->assertIsString($hash);
            $override = self::OVERRIDE;
            $demo = 'demo';
            $this->assertTrue(AuthHash::passwordVerify($override, $hash), $username);
            $this->assertFalse(AuthHash::passwordVerify($demo, $hash), $username);
        }
    }

    #[Test]
    public function aBlankOverrideGivesDemo(): void
    {
        $this->seed(['DEMO_PASSWORD' => '   ']);

        $hash = self::secureRow('demo_clerk')['password'];
        $this->assertIsString($hash);
        $demo = 'demo';
        $this->assertTrue(AuthHash::passwordVerify($demo, $hash));
    }

    #[Test]
    public function thePasswordAppearsInNoColumnLogRowOrReport(): void
    {
        $report = $this->seed(['DEMO_PASSWORD' => self::OVERRIDE]);

        $text = '';
        foreach (['users', 'users_secure', 'groups', 'omnisyn_settings'] as $table) {
            foreach (self::fetchRows('SELECT * FROM `' . $table . '`') as $row) {
                foreach ($row as $value) {
                    $text .= is_scalar($value) ? (string) $value . "\n" : '';
                }
            }
        }
        foreach (self::fetchRows('SELECT * FROM log WHERE id > ?', [$this->logMark]) as $row) {
            foreach ($row as $value) {
                $text .= is_scalar($value) ? (string) $value . "\n" : '';
            }
        }
        foreach ($report->entries() as $entry) {
            $text .= $entry->label() . ($entry->cause ?? '') . "\n";
        }
        $this->assertStringNotContainsString(self::OVERRIDE, $text);
    }

    #[Test]
    public function theAclGroupTitlesAreExactlyTheCatalogues(): void
    {
        $this->seed();

        foreach (self::GROUPS as $username => $titles) {
            $this->assertSame(self::withAccessGrants($username, $titles), self::titles($username), $username);
            if (!isset(DemoUsers::ACCESS_GRANTS[$username])) {
                $this->assertSame($titles, self::titles($username), $username . ' gains nothing beyond the catalogue');
            }
        }
        $this->assertSame(['Administrators'], self::titles('admin'), 'admin untouched');
    }

    #[Test]
    public function thePasswordGlobalsAreNotChanged(): void
    {
        $placeholders = implode(', ', array_fill(0, count(self::PASSWORD_GLOBALS), '?'));
        $before = self::fetchRows('SELECT * FROM globals WHERE gl_name IN (' . $placeholders . ') ORDER BY gl_name, gl_index', self::PASSWORD_GLOBALS);

        $this->seed();

        $this->assertSame($before, self::fetchRows('SELECT * FROM globals WHERE gl_name IN (' . $placeholders . ') ORDER BY gl_name, gl_index', self::PASSWORD_GLOBALS));
    }

    // ---- role mapping ----------------------------------------------------------------------------------------

    #[Test]
    public function theStoredRoleMapIsTheFourDemoMappings(): void
    {
        $this->seed();

        $this->assertSame(self::sortedMap(self::ROLE_MAP), self::sortedMap(self::storedRoleMap()));
        $this->assertArrayNotHasKey('Clinicians', self::storedRoleMap());
    }

    #[Test]
    public function theRealResolverGivesEachUserTheirRole(): void
    {
        $this->seed();
        $lookup = $this->roleLookup();
        $expected = [
            'demo_clerk' => ActingRole::ClinicClerk,
            'demo_doctor' => ActingRole::ClinicDoctor,
            'demo_billing' => ActingRole::ClinicClerk,
            'admin' => ActingRole::ClinicDoctor,
        ];
        $settings = (new ServiceFactory(clock: new FakeClock()))->settings();
        $resolver = new ActingUserResolver(new RoleResolver(new AclGroupTitleProvider()), new FacilityTokenFactory($settings->salt, $settings->siteId), $settings->roleMap);

        foreach ($expected as $username => $role) {
            $id = self::asInt(self::userRow($username)['id']);
            $this->assertSame($role, $lookup->currentRole((string) $id), $username);
            $acting = $resolver->resolve(new SessionUser($id, $username), 1);
            $this->assertNotNull($acting, $username . ': not refused for a missing role');
            $this->assertSame($role, $acting->role, $username);
            $this->assertSame((string) $id, $acting->userId, $username);
        }
        foreach (self::USERS as $username) {
            $id = self::asInt(self::userRow($username)['id']);
            QueryUtils::sqlStatementThrowException('UPDATE users SET active = 0 WHERE id = ?', [$id]);
            $this->assertNull($lookup->currentRole((string) $id), $username . ' deactivated');
        }
    }

    #[Test]
    public function aStoredRoleMapIsMergedAndNeverOverwritten(): void
    {
        self::writeSetting('role_map', '{"Physicians":"CLINIC_CLERK","Custom":"CLINIC_DOCTOR"}');

        $this->seed();

        $this->assertSame(
            self::sortedMap(['Physicians' => 'CLINIC_CLERK', 'Custom' => 'CLINIC_DOCTOR', 'Front Office' => 'CLINIC_CLERK', 'Accounting' => 'CLINIC_CLERK']),
            self::sortedMap(self::storedRoleMap())
        );
    }

    #[Test]
    public function aStoredNonEmptyMapWithoutAdministratorsNeverGainsIt(): void
    {
        self::writeSetting('role_map', '{"Custom":"CLINIC_DOCTOR"}');

        $this->seed();

        $this->assertSame(
            self::sortedMap(['Custom' => 'CLINIC_DOCTOR', 'Front Office' => 'CLINIC_CLERK', 'Physicians' => 'CLINIC_DOCTOR', 'Accounting' => 'CLINIC_CLERK']),
            self::sortedMap(self::storedRoleMap())
        );
    }

    #[Test]
    public function aMapWithAllFourDemoTitlesIsNotWrittenAgain(): void
    {
        $json = '{"Front Office":"CLINIC_CLERK","Physicians":"CLINIC_DOCTOR","Accounting":"CLINIC_CLERK","Administrators":"CLINIC_DOCTOR"}';
        self::writeSetting('role_map', $json);
        $before = self::fetchRows("SELECT * FROM omnisyn_settings WHERE setting_key = 'role_map'");

        $this->seed();

        $this->assertSame($before, self::fetchRows("SELECT * FROM omnisyn_settings WHERE setting_key = 'role_map'"), 'row, including last_update, unchanged');
    }

    #[Test]
    public function aMissingAclGroupSkipsItsUserAndItsRoleMapEntry(): void
    {
        QueryUtils::sqlStatementThrowException("UPDATE gacl_aro_groups SET name = 'Accounting-renamed-by-test' WHERE name = 'Accounting'");
        self::writeSetting('role_map', '{"Ghost Group":"CLINIC_CLERK"}');

        $report = $this->seed();

        $this->restoreGroupTitles();
        $this->assertSame(Outcome::Skipped, $report->outcome(Step::DemoUsers, 'user.demo_billing'));
        $this->assertSame(0, self::asInt(QueryUtils::fetchSingleValue('SELECT COUNT(*) AS n FROM users WHERE username = ?', 'n', ['demo_billing'])));
        $this->assertSame(0, self::asInt(QueryUtils::fetchSingleValue('SELECT COUNT(*) AS n FROM users_secure WHERE username = ?', 'n', ['demo_billing'])));
        $this->assertSame(Outcome::Applied, $report->outcome(Step::DemoUsers, 'user.demo_clerk'));
        $this->assertSame(Outcome::Applied, $report->outcome(Step::DemoUsers, 'user.demo_doctor'));
        $map = self::storedRoleMap();
        $this->assertSame('CLINIC_CLERK', $map['Ghost Group'] ?? null, 'a mapping for a missing group is left untouched');
        $this->assertArrayNotHasKey('Accounting', $map);
        $this->assertFalse($report->hasFailed());
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function unreadableMapProvider(): array
    {
        return [
            'garbage string' => ['not json {'],
            'json list' => ['["CLINIC_CLERK"]'],
            'json scalar string' => ['"CLINIC_CLERK"'],
            'non-string entry' => ['{"Custom":["x"]}'],
            'valid and non-string entries' => ['{"Custom":"CLINIC_DOCTOR","Bad":["x"],"Num":5}'],
        ];
    }

    #[Test]
    #[DataProvider('unreadableMapProvider')]
    public function aStoredRoleMapThatIsNotAnObjectOfStringsIsSkippedAndLeftByteIdentical(string $stored): void
    {
        self::writeSetting('role_map', $stored);
        $before = self::fetchRows("SELECT * FROM omnisyn_settings WHERE setting_key = 'role_map'");

        $report = $this->seed();

        $this->assertSame(Outcome::Skipped, $report->outcome(Step::DemoUsers, 'role_map'));
        $this->assertSame($stored, self::setting('role_map'), 'byte identical');
        $this->assertSame($before, self::fetchRows("SELECT * FROM omnisyn_settings WHERE setting_key = 'role_map'"), 'row, including last_update, unchanged');
        $this->assertFalse($report->hasFailed());
    }

    #[Test]
    public function anEmptyStringOrEmptyObjectOrMissingRowIsTreatedAsEmptyAndMerged(): void
    {
        foreach ([null, '', '{}'] as $stored) {
            QueryUtils::sqlStatementThrowException("DELETE FROM omnisyn_settings WHERE setting_key = 'role_map'");
            if ($stored !== null) {
                self::writeSetting('role_map', $stored);
            }

            $report = $this->seed();

            $label = $stored === null ? 'missing row' : 'stored ' . var_export($stored, true);
            $this->assertSame(Outcome::Applied, $report->outcome(Step::DemoUsers, 'role_map'), $label);
            $this->assertSame(self::sortedMap(self::ROLE_MAP), self::sortedMap(self::storedRoleMap()), $label);
            $this->removeDemoRows();
        }
    }

    #[Test]
    public function anAdminSetEntryForADemoTitleIsKeptAsStored(): void
    {
        self::writeSetting('role_map', '{"Custom":"CLINIC_DOCTOR","Accounting":"CLINIC_DOCTOR"}');

        $this->seed();

        $this->assertSame(
            self::sortedMap(['Custom' => 'CLINIC_DOCTOR', 'Accounting' => 'CLINIC_DOCTOR', 'Front Office' => 'CLINIC_CLERK', 'Physicians' => 'CLINIC_DOCTOR']),
            self::sortedMap(self::storedRoleMap())
        );
    }

    // ---- ACL -------------------------------------------------------------------------------------------------

    #[Test]
    public function everyDemoUserMayOpenTheFeeSheetAndNoneMayManageModules(): void
    {
        $this->seed();

        foreach (self::USERS as $username) {
            $this->assertTrue((bool) AclMain::aclCheckForm('fee_sheet', $username), $username . ' reaches the fee sheet');
            $this->assertFalse(AclMain::aclCheckCore('admin', 'manage_modules', $username), $username . ' must not manage modules');
        }
        $this->assertTrue(AclMain::aclCheckCore('admin', 'manage_modules', 'admin'));
    }

    #[Test]
    public function theClerkAndBillingUsersHoldClinicianWriteAccessAndNoModuleAdministration(): void
    {
        $this->seed();

        foreach (['demo_clerk', 'demo_billing'] as $username) {
            $this->assertContains('Clinicians', self::titles($username) ?? [], $username . ' is in Clinicians');
            foreach ([['patients', 'med'], ['encounters', 'coding'], ['encounters', 'notes'], ['encounters', 'auth']] as [$section, $value]) {
                $this->assertTrue(AclMain::aclCheckCore($section, $value, $username, 'write'), $username . ' may write ' . $section . '/' . $value);
            }
            $this->assertFalse(AclMain::aclCheckCore('admin', 'manage_modules', $username), $username . ' must not manage modules');
        }
    }

    // ---- idempotency -----------------------------------------------------------------------------------------

    #[Test]
    public function aSecondRunChangesNoRowAndCreatesNoDuplicate(): void
    {
        $this->seed();
        $first = self::snapshot();

        $second = $this->seed();

        $this->assertSame($first, self::snapshot());
        $this->assertSame(3, self::userCount());
        foreach (self::USERS as $username) {
            $this->assertSame(Outcome::AlreadyPresent, $second->outcome(Step::DemoUsers, 'user.' . $username), $username);
        }
    }

    #[Test]
    public function anExistingUserIsLeftByteForByteAndTheOthersAreCreated(): void
    {
        QueryUtils::sqlInsert(
            'INSERT INTO users (username, password, fname, lname, active, authorized, info) VALUES (?, ?, ?, ?, 0, 0, ?)',
            ['demo_clerk', 'NoLongerUsed', 'Hand', 'Made', 'hand made']
        );
        $id = self::asInt(self::userRow('demo_clerk')['id']);
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO users_secure (id, username, password, last_update_password) VALUES (?, ?, ?, NOW())',
            [$id, 'demo_clerk', password_hash('hand-made-secret', PASSWORD_DEFAULT)]
        );
        AclExtended::setUserAro(['Accounting'], 'demo_clerk', 'Hand', '', 'Made');
        $admin = self::userRow('admin');
        $before = [self::userRow('demo_clerk'), self::secureRow('demo_clerk'), self::titles('demo_clerk')];

        $report = $this->seed();

        $this->assertSame($before, [self::userRow('demo_clerk'), self::secureRow('demo_clerk'), self::titles('demo_clerk')]);
        $this->assertSame(Outcome::AlreadyPresent, $report->outcome(Step::DemoUsers, 'user.demo_clerk'));
        $this->assertSame(Outcome::Applied, $report->outcome(Step::DemoUsers, 'user.demo_doctor'));
        $this->assertSame(Outcome::Applied, $report->outcome(Step::DemoUsers, 'user.demo_billing'));
        $this->assertSame($admin, self::userRow('admin'));
        $this->assertNull($report->outcome(Step::DemoUsers, 'user.admin'));
    }

    /**
     * @return array<string, array{?string, ?list<string>}> info, groups before
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function existingUserProvider(): array
    {
        return [
            'marked, with a group' => [self::MARKER, ['Accounting']],
            'unmarked, with a group' => ['somebody else', ['Accounting']],
            'no info, with a group' => [null, ['Accounting']],
        ];
    }

    /**
     * @return array<string, array{?string}> info
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function groupLessUserProvider(): array
    {
        return [
            'marked' => [self::MARKER],
            'unmarked' => ['somebody else'],
            'no info' => [null],
        ];
    }

    #[Test]
    #[DataProvider('groupLessUserProvider')]
    public function anExistingUserWithNoAclGroupIsReportedSkippedAndNothingIsWritten(?string $info): void
    {
        QueryUtils::sqlInsert(
            'INSERT INTO users (username, password, fname, lname, active, authorized, info) VALUES (?, ?, ?, ?, 1, 0, ?)',
            ['demo_clerk', 'NoLongerUsed', 'Demo', 'Clerk', $info]
        );
        $before = [
            self::fetchRows('SELECT * FROM users WHERE username = ?', ['demo_clerk']),
            self::fetchRows('SELECT * FROM users_secure WHERE username = ?', ['demo_clerk']),
            self::fetchRows('SELECT * FROM `groups` WHERE `user` = ?', ['demo_clerk']),
            self::fetchRows("SELECT * FROM gacl_aro WHERE section_value = 'users' AND value = ?", ['demo_clerk']),
        ];
        $this->assertNotContains('Clinicians', self::titles('demo_clerk') ?? []);

        $report = $this->seed();

        $this->assertSame(Outcome::Skipped, $report->outcome(Step::DemoUsers, 'user.demo_clerk.no_groups'));
        $this->assertNotSame(Outcome::AlreadyPresent, $report->outcome(Step::DemoUsers, 'user.demo_clerk'));
        $after = [
            self::fetchRows('SELECT * FROM users WHERE username = ?', ['demo_clerk']),
            self::fetchRows('SELECT * FROM users_secure WHERE username = ?', ['demo_clerk']),
            self::fetchRows('SELECT * FROM `groups` WHERE `user` = ?', ['demo_clerk']),
            self::fetchRows("SELECT * FROM gacl_aro WHERE section_value = 'users' AND value = ?", ['demo_clerk']),
        ];
        $this->assertSame($before, $after, 'nothing written, no group granted');
        $this->assertSame([], self::titles('demo_clerk') ?? []);
        $this->assertSame(Outcome::Applied, $report->outcome(Step::DemoUsers, 'user.demo_doctor'));
        $this->assertSame(Outcome::Applied, $report->outcome(Step::DemoUsers, 'user.demo_billing'));
        $this->assertFalse($report->hasFailed());
    }

    /**
     * @return array<string, array{bool}> whether the real assignment runs (and leaves an ARO) before it throws
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function failingAssignmentProvider(): array
    {
        return [
            'fails before any ACL write' => [false],
            'fails after the real ARO was written' => [true],
        ];
    }

    #[Test]
    #[DataProvider('failingAssignmentProvider')]
    public function aFailedGroupAssignmentLeavesEveryTableAsItWasForThatUserAndTheOthersAreCreated(bool $assignFirst): void
    {
        $this->setEnv(self::trio(['SEED_DEMO' => '1']));
        $before = self::demoTablesSnapshot();
        $seeder = new DemoUserSeeder(
            new ProcessEnvReader(),
            new FailingAssignStore(new QueryUtilsDemoUserStore(), 'demo_clerk', $assignFirst),
            new AuthHashPasswordHasher(),
            static fn (): array => array_values(array_filter(AclExtended::aclGetGroupTitleList(), is_string(...))),
        );

        $report = $seeder->seed();

        $this->assertSame(Outcome::Failed, $report->outcome(Step::DemoUsers, 'user.demo_clerk'));
        $this->assertSame(0, self::asInt(QueryUtils::fetchSingleValue('SELECT COUNT(*) AS n FROM users WHERE username = ?', 'n', ['demo_clerk'])));
        $this->assertSame(0, self::asInt(QueryUtils::fetchSingleValue('SELECT COUNT(*) AS n FROM users_secure WHERE username = ?', 'n', ['demo_clerk'])));
        $this->assertSame(0, self::asInt(QueryUtils::fetchSingleValue('SELECT COUNT(*) AS n FROM `groups` WHERE `user` = ?', 'n', ['demo_clerk'])));
        $this->assertSame(0, self::asInt(QueryUtils::fetchSingleValue("SELECT COUNT(*) AS n FROM gacl_aro WHERE section_value = 'users' AND value = ?", 'n', ['demo_clerk'])));
        $this->assertSame(Outcome::Applied, $report->outcome(Step::DemoUsers, 'user.demo_doctor'));
        $this->assertSame(Outcome::Applied, $report->outcome(Step::DemoUsers, 'user.demo_billing'));
        $this->assertSame(2, self::userCount());
        $this->assertSame(['Physicians'], self::titles('demo_doctor'));
        // Drop the two users that were meant to succeed; what remains must equal the pre-run state exactly,
        // uuid_registry included.
        $this->removeRowsFor(['demo_doctor', 'demo_billing']);
        $this->assertSame($before, self::demoTablesSnapshot(), 'users, users_secure, groups, uuid_registry and gacl_aro identical to pre-run');
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private static function demoTablesSnapshot(): array
    {
        return [
            'users' => self::fetchRows('SELECT * FROM users ORDER BY id'),
            'users_secure' => self::fetchRows('SELECT * FROM users_secure ORDER BY id'),
            'groups' => self::fetchRows('SELECT * FROM `groups` ORDER BY id'),
            'uuid_registry' => self::fetchRows("SELECT * FROM uuid_registry WHERE table_name = 'users' ORDER BY HEX(uuid)"),
            'gacl_aro' => self::fetchRows("SELECT * FROM gacl_aro WHERE section_value = 'users' ORDER BY id"),
            'gacl_groups_aro_map' => self::fetchRows('SELECT * FROM gacl_groups_aro_map ORDER BY group_id, aro_id'),
        ];
    }

    /**
     * @param list<string>|null $groups
     */
    #[Test]
    #[DataProvider('existingUserProvider')]
    public function anExistingUserIsNeverTouchedWhateverItsMarkerOrGroups(?string $info, ?array $groups): void
    {
        QueryUtils::sqlInsert(
            'INSERT INTO users (username, password, fname, lname, active, authorized, info) VALUES (?, ?, ?, ?, 1, 0, ?)',
            ['demo_clerk', 'NoLongerUsed', 'Demo', 'Clerk', $info]
        );
        if ($groups !== null) {
            AclExtended::setUserAro($groups, 'demo_clerk', 'Demo', '', 'Clerk');
        }
        $before = [
            self::fetchRows('SELECT * FROM users WHERE username = ?', ['demo_clerk']),
            self::fetchRows('SELECT * FROM users_secure WHERE username = ?', ['demo_clerk']),
            self::fetchRows('SELECT * FROM `groups` WHERE `user` = ?', ['demo_clerk']),
            self::titles('demo_clerk'),
            self::fetchRows("SELECT * FROM gacl_aro WHERE section_value = 'users' AND value = ?", ['demo_clerk']),
        ];

        $report = $this->seed();

        $after = [
            self::fetchRows('SELECT * FROM users WHERE username = ?', ['demo_clerk']),
            self::fetchRows('SELECT * FROM users_secure WHERE username = ?', ['demo_clerk']),
            self::fetchRows('SELECT * FROM `groups` WHERE `user` = ?', ['demo_clerk']),
            self::titles('demo_clerk'),
            self::fetchRows("SELECT * FROM gacl_aro WHERE section_value = 'users' AND value = ?", ['demo_clerk']),
        ];
        if ($info === self::MARKER && $groups !== null) {
            // A marked demo user that already has groups gets the additive access group, and nothing else changes.
            $this->assertSame(self::withAccessGrants('demo_clerk', $groups), $after[3], 'previous groups plus only the access group');
            unset($before[3], $after[3]);
        }
        $this->assertSame($before, $after, 'users, users_secure, groups and ACL membership are byte-identical');
        $this->assertSame(Outcome::AlreadyPresent, $report->outcome(Step::DemoUsers, 'user.demo_clerk'));
        $this->assertSame(Outcome::Applied, $report->outcome(Step::DemoUsers, 'user.demo_doctor'));
        $this->assertSame(Outcome::Applied, $report->outcome(Step::DemoUsers, 'user.demo_billing'));
    }

    #[Test]
    public function withNoActiveFacilityAllThreeAreSkippedAndNothingIsWritten(): void
    {
        QueryUtils::sqlStatementThrowException('UPDATE facility SET inactive = 1');

        $report = $this->seed();

        foreach (self::USERS as $username) {
            $this->assertSame(Outcome::Skipped, $report->outcome(Step::DemoUsers, 'user.' . $username), $username);
        }
        $this->assertSame(0, self::userCount());
        $this->assertSame(0, self::aroCount());
        $this->assertFalse($report->hasFailed());
    }

    #[Test]
    public function aFailingPasswordRowRollsTheUserBackAndTheNextUserIsStillCreated(): void
    {
        $nextId = self::asInt(QueryUtils::fetchSingleValue(
            'SELECT AUTO_INCREMENT AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            'n',
            ['users']
        ));
        // A users_secure row that already owns the id the next users row will get: its insert must fail.
        QueryUtils::sqlStatementThrowException('INSERT INTO users_secure (id, username, password) VALUES (?, ?, ?)', [$nextId, self::BLOCKER, 'unused']);

        $report = $this->seed(['DEMO_PASSWORD' => self::OVERRIDE]);

        $this->assertSame(Outcome::Failed, $report->outcome(Step::DemoUsers, 'user.demo_clerk'));
        $this->assertSame(0, self::asInt(QueryUtils::fetchSingleValue('SELECT COUNT(*) AS n FROM users WHERE username = ?', 'n', ['demo_clerk'])), 'the transaction rolled back');
        $this->assertNull(self::titles('demo_clerk'), 'no group for the failed user');
        $this->assertTrue($report->hasFailed());
        $this->assertSame(Outcome::Applied, $report->outcome(Step::DemoUsers, 'user.demo_doctor'));
        $this->assertSame(Outcome::Applied, $report->outcome(Step::DemoUsers, 'user.demo_billing'));
        foreach ($report->entries() as $entry) {
            if ($entry->outcome === Outcome::Failed) {
                $this->assertIsString($entry->cause);
                $this->assertStringNotContainsString(self::OVERRIDE, $entry->cause);
            }
        }
    }

    #[Test]
    public function thePasswordHashNeverReachesTheAuditLog(): void
    {
        $bag = OEGlobalsBag::getInstance();
        $names = ['enable_auditlog', 'audit_events_query', 'audit_events_other', 'audit_events_security-administration', 'audit_events_patient-record'];
        $previous = [];
        foreach ($names as $name) {
            $previous[$name] = $bag->has($name) ? $bag->get($name) : null;
            $bag->set($name, true);
        }
        $instances = new \ReflectionProperty(EventAuditLogger::class, 'instances');
        $saved = $instances->getValue();
        $instances->setValue(null, []);
        try {
            $report = $this->seed(['DEMO_PASSWORD' => self::OVERRIDE]);
        } finally {
            $instances->setValue(null, $saved);
            foreach ($previous as $name => $value) {
                if ($value === null) {
                    $bag->remove($name);
                } else {
                    $bag->set($name, $value);
                }
            }
        }

        $this->assertFalse($report->hasFailed());
        $hashes = [];
        foreach (self::USERS as $username) {
            $hash = self::secureRow($username)['password'];
            $this->assertIsString($hash);
            $hashes[] = $hash;
        }
        $rows = self::fetchRows('SELECT * FROM log WHERE id > ?', [$this->logMark]);
        $this->assertNotSame([], $rows, 'query auditing was active: the run produced log rows');
        foreach ($rows as $row) {
            foreach ($row as $column => $value) {
                $text = is_scalar($value) ? (string) $value : '';
                $this->assertStringNotContainsString('$2y$', $text, 'log.' . $column);
                $this->assertStringNotContainsString(self::OVERRIDE, $text, 'log.' . $column);
                foreach ($hashes as $hash) {
                    $this->assertStringNotContainsString($hash, $text, 'log.' . $column);
                }
            }
        }
    }

    #[Test]
    public function theCliCreatesTheUsersExitsZeroAndPrintsNoPasswordOrHash(): void
    {
        $script = self::moduleDir() . '/bin/provision.php';
        $this->assertFileExists($script);
        $command = [PHP_BINARY, $script];
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $command = ['su-exec', 'apache', ...$command];
        }
        $env = [];
        foreach (EnvVar::cases() as $case) {
            $env[$case->value] = false;
        }
        foreach (self::trio(['SEED_DEMO' => '1', 'DEMO_PASSWORD' => self::OVERRIDE]) as $case => $value) {
            $env[self::envName($case)] = $value;
        }
        $process = new Process($command, null, $env);
        $process->run();

        $this->assertSame(0, $process->getExitCode(), 'stderr: ' . $process->getErrorOutput());
        $this->assertSame(3, self::userCount());
        foreach ([$process->getOutput(), $process->getErrorOutput()] as $stream) {
            $this->assertStringNotContainsString(self::OVERRIDE, $stream);
            $this->assertStringNotContainsString('$2y$', $stream);
            $this->assertStringNotContainsString('$argon2', $stream);
        }
    }
}
