<?php

/**
 * Plan omnisyn-reset-demo-button, criteria 14 to 17 and 8: the user side of the reset against a real database.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\OmniSyn;

use OpenEMR\Common\Auth\AuthHash;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Modules\OmniSyn\Provision\AuthHashPasswordHasher;
use OpenEMR\Modules\OmniSyn\Provision\DemoFacility;
use OpenEMR\Modules\OmniSyn\Provision\DemoPatients;
use OpenEMR\Modules\OmniSyn\Provision\DemoResetStatus;
use OpenEMR\Modules\OmniSyn\Provision\DemoUser;
use OpenEMR\Modules\OmniSyn\Provision\DemoUserRestoreStore;
use OpenEMR\Modules\OmniSyn\Provision\DemoUsers;
use OpenEMR\Modules\OmniSyn\Provision\DemoUserState;
use OpenEMR\Modules\OmniSyn\Provision\QueryUtilsDemoUserStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

#[Group('omnisyn')]
#[Group('omnisyn-db')]
#[Group('omnisyn-acceptance')]
final class DemoResetUsersDbTest extends DemoResetDbTestCase
{
    private const MARKER = 'OmniSyn demo user';

    /**
     * @return array<string, array{array<string, string>, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function passwordProvider(): array
    {
        return ['the default password' => [[], 'demo'], 'an override' => [['DEMO_PASSWORD' => self::OVERRIDE], self::OVERRIDE]];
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

    // ---- 14 ------------------------------------------------------------------------------------------------

    #[Test]
    public function aRealUserAndAnUnmarkedUserWithADemoNameAreNeverTouched(): void
    {
        $this->provisionDemo();
        $this->insertUser('realdoc', 'my own info', 1, 'RealPassword1!', ['Physicians', 'Administrators']);
        $this->insertUser('demo_clerk', null, 0, 'NotTheDemoPassword', ['Accounting'], 3);
        $realBefore = self::userRows('realdoc');
        $foreignBefore = self::userRows('demo_clerk');

        $outcome = $this->resetDemo(['DEMO_PASSWORD' => self::OVERRIDE]);

        $this->assertSame(DemoResetStatus::Done, $outcome->status);
        $this->assertSame($realBefore, self::userRows('realdoc'), 'realdoc: users, users_secure, groups and gacl rows are identical');
        $this->assertSame($foreignBefore, self::userRows('demo_clerk'), 'the unmarked demo_clerk is identical in every table');
        $this->assertSame(['Accounting'], self::groupTitles('demo_clerk'));
        $this->assertSame(1, $this->resultOf($outcome)->usersSkipped);
        $this->assertSame(2, $this->resultOf($outcome)->usersReset + $this->resultOf($outcome)->usersCreated, 'the other two demo users are processed');
        $this->assertSame('OmniSyn demo user', self::userRow('demo_doctor')['info']);
        $this->assertTrue(self::passwordMatches(self::OVERRIDE, self::asString(self::secureRow('demo_doctor')['password'])));
        $this->assertFalse(self::passwordMatches(self::OVERRIDE, self::asString(self::secureRow('demo_clerk')['password'])), 'the foreign hash is not the demo hash');
    }

    // ---- 15 ------------------------------------------------------------------------------------------------

    /**
     * @param array<string, string> $env
     */
    #[Test]
    #[DataProvider('passwordProvider')]
    public function brokenDemoUsersComeBackWithTheCatalogueStateAndAValidHash(array $env, string $effective): void
    {
        $this->provisionDemo();
        $facility = self::fetchRows('SELECT id, name FROM facility WHERE inactive = 0 ORDER BY id LIMIT 1');
        $this->assertNotSame([], $facility);
        $this->removeUser('demo_clerk');
        QueryUtils::sqlStatementThrowException("UPDATE users SET active = 0, facility_id = 0, fname = 'Changed' WHERE username = 'demo_doctor'");
        QueryUtils::sqlStatementThrowException("UPDATE users_secure SET password = ?, login_fail_counter = 7, total_login_fail_counter = 7 WHERE username = 'demo_billing'", [(new AuthHashPasswordHasher())->hash('another-password')]);
        QueryUtils::sqlStatementThrowException("DELETE FROM gacl_groups_aro_map WHERE aro_id IN (SELECT id FROM gacl_aro WHERE section_value = 'users' AND value IN ('demo_doctor', 'demo_billing'))");

        $outcome = $this->resetDemo($env);

        $this->assertSame(DemoResetStatus::Done, $outcome->status);
        $this->assertSame(1, $this->resultOf($outcome)->usersCreated);
        $this->assertSame(2, $this->resultOf($outcome)->usersReset);
        $this->assertSame(0, $this->resultOf($outcome)->usersSkipped);
        $this->assertSame(0, $this->resultOf($outcome)->groupsFailed);
        foreach (DemoUsers::all() as $user) {
            $name = $user->username;
            $row = self::userRow($name);
            $secure = self::secureRow($name);
            $this->assertSame(1, self::asInt($row['active']), $name . ' is active');
            $this->assertSame(self::MARKER, $row['info'], $name);
            $this->assertSame($user->firstName, $row['fname'], $name);
            $this->assertSame($user->lastName, $row['lname'], $name);
            $this->assertSame($user->authorized, self::asInt($row['authorized']), $name);
            $this->assertSame(1, self::asInt($row['see_auth']), $name);
            $this->assertSame(self::asInt($facility[0]['id']), self::asInt($row['facility_id']), $name);
            $this->assertIsString($row['uuid']);
            $this->assertSame(16, strlen($row['uuid']), $name . ' uuid is 16 bytes');
            $expectedGroups = self::withAccessGrants($name, $user->groupTitles);
            $this->assertSame($expectedGroups, self::groupTitles($name), $name . ' has the catalogue groups plus its access grants only');
            if (!isset(DemoUsers::ACCESS_GRANTS[$name])) {
                $this->assertNotContains(DemoUsers::ACCESS_GROUP, self::groupTitles($name), $name . ' gains nothing extra');
            }
            $hash = self::asString($secure['password']);
            $this->assertTrue(self::passwordMatches($effective, $hash), $name . ' accepts the effective password');
            $this->assertFalse(self::passwordMatches('wrong', $hash), $name . ' refuses a wrong password');
            $this->assertTrue(AuthHash::hashValid($hash), $name);
            $this->assertNotNull($secure['last_update_password'], $name);
            $this->assertSame(0, self::asInt($secure['login_fail_counter']), $name . ' failure counter is zero');
            $this->assertSame(0, self::asInt($secure['total_login_fail_counter'] ?? 0), $name);
            $this->assertSame(1, self::asInt(QueryUtils::fetchSingleValue('SELECT COUNT(*) AS n FROM `groups` WHERE `user` = ?', 'n', [$name])), $name . ' has its groups row');
        }
        if ($effective !== 'demo') {
            $this->assertFalse(self::passwordMatches('demo', self::asString(self::secureRow('demo_doctor')['password'])), 'the default no longer works with an override');
        }
    }

    // ---- 16 ------------------------------------------------------------------------------------------------

    #[Test]
    public function theRoleMapGetsMissingDemoTitlesAndKeepsWhatAnAdminSet(): void
    {
        $this->provisionDemo();
        self::writeSetting('role_map', '{"Physicians":"CLINIC_CLERK","Custom Group":"CLINIC_DOCTOR"}');

        $outcome = $this->resetDemo();

        $this->assertSame(DemoResetStatus::Done, $outcome->status);
        $this->assertSame(2, $this->resultOf($outcome)->roleMapAdded, 'Front Office and Accounting were missing');
        $decoded = self::decodeMap(self::setting('role_map'));
        $this->assertSame('CLINIC_CLERK', $decoded['Physicians'] ?? null, 'an entry an admin set is not overwritten');
        $this->assertSame('CLINIC_DOCTOR', $decoded['Custom Group'] ?? null);
        $this->assertSame('CLINIC_CLERK', $decoded['Front Office'] ?? null);
        $this->assertSame('CLINIC_CLERK', $decoded['Accounting'] ?? null);
        $this->assertArrayNotHasKey('Administrators', $decoded, 'a non fresh map never gets the Administrators entry');
    }

    #[Test]
    public function aMapWithAllDemoTitlesIsNotRewritten(): void
    {
        $this->provisionDemo();
        self::writeSetting('role_map', '{"Front Office":"CLINIC_DOCTOR","Physicians":"CLINIC_CLERK","Accounting":"CLINIC_DOCTOR"}');
        $before = self::fetchRows("SELECT * FROM omnisyn_settings WHERE setting_key = 'role_map'");

        $outcome = $this->resetDemo();

        $this->assertSame(DemoResetStatus::Done, $outcome->status);
        $this->assertSame(0, $this->resultOf($outcome)->roleMapAdded);
        $this->assertSame($before, self::fetchRows("SELECT * FROM omnisyn_settings WHERE setting_key = 'role_map'"));
    }

    // ---- 17, second scenario ---------------------------------------------------------------------------------

    #[Test]
    public function aFailureInsideTheUserRestoreRollsEverythingBack(): void
    {
        $this->provisionDemo();
        QueryUtils::sqlStatementThrowException("UPDATE users SET active = 0 WHERE username = 'demo_doctor'");
        $this->addChartRows(self::demoPidsByPubpid()['SYN-P01']);
        $before = self::snapshot();
        $real = new QueryUtilsDemoUserStore();
        $failing = new class ($real) implements DemoUserRestoreStore {
            public function __construct(private readonly DemoUserRestoreStore $inner)
            {
            }

            public function stateOf(string $username): DemoUserState
            {
                return $this->inner->stateOf($username);
            }

            public function defaultFacility(): ?DemoFacility
            {
                return $this->inner->defaultFacility();
            }

            public function insertUser(DemoUser $user, DemoFacility $facility, string $passwordHash, string $label): int
            {
                return $this->inner->insertUser($user, $facility, $passwordHash, $label);
            }

            public function restoreUser(DemoUser $user, DemoFacility $facility, string $passwordHash, string $label): void
            {
                $this->inner->restoreUser($user, $facility, $passwordHash, $label);
                if ($user->username === 'demo_billing') {
                    throw new \RuntimeException('forced failure after the restore of demo_billing');
                }
            }
        };

        $outcome = $this->resetDemo(service: $this->serviceWith(restore: $failing));

        $this->assertSame(DemoResetStatus::Failed, $outcome->status);
        $this->assertSame($before, self::snapshot(), 'patients, users, credentials, groups and settings are as before');
        $this->assertSame(0, $this->demoResetEvents());
        $this->assertSame(0, self::asInt(self::userRow('demo_doctor')['active']), 'the inactive demo user is still inactive after the rollback');
    }

    // ---- 8, live part ----------------------------------------------------------------------------------------

    #[Test]
    public function noHashAndNoPasswordReachesTheLogTableOrTheAuditEvent(): void
    {
        $this->provisionDemo();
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
        // Rows other tests left in the shared log table (a portal-unblock test logs a password hash) are not this run's.
        $mark = self::asInt(QueryUtils::fetchSingleValue('SELECT COALESCE(MAX(id), 0) AS n FROM log', 'n'));
        try {
            $outcome = $this->resetDemo(['DEMO_PASSWORD' => self::OVERRIDE]);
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

        $this->assertSame(DemoResetStatus::Done, $outcome->status);
        $this->assertSame(1, $this->demoResetEvents(), 'exactly one demo-reset event');
        $hashes = [];
        foreach (self::USERS as $name) {
            $hashes[] = self::asString(self::secureRow($name)['password']);
        }
        $event = self::fetchRows("SELECT * FROM log WHERE event = 'demo-reset' AND id > ?", [$mark]);
        $this->assertCount(1, $event);
        $comment = self::decodedComment($event[0]['comments']);
        $this->assertStringContainsString('actor=' . self::ADMIN, $comment);
        $this->assertStringContainsString('patients_deleted=' . count(DemoPatients::all()), $comment);
        $produced = self::fetchRows('SELECT * FROM log WHERE id > ?', [$mark]);
        $this->assertNotSame([], $produced, 'the reset run wrote log rows, so the scan below examines something');
        foreach ($produced as $row) {
            foreach ($row as $column => $value) {
                $raw = is_scalar($value) ? (string) $value : '';
                $decoded = base64_decode($raw, true);
                foreach (array_filter([$raw, $decoded === false ? '' : $decoded]) as $text) {
                    $this->assertStringNotContainsString('$2y$', $text, 'log.' . $column);
                    $this->assertStringNotContainsString(self::OVERRIDE, $text, 'log.' . $column);
                    foreach ($hashes as $hash) {
                        $this->assertStringNotContainsString($hash, $text, 'log.' . $column);
                    }
                }
            }
        }
        $this->assertStringNotContainsString('Synthetic', $comment, 'the event names no patient');
        $this->assertStringNotContainsString('SYN-', $comment, 'the event names no patient');
    }
}
