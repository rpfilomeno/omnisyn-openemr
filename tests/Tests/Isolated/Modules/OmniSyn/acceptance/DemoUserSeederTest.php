<?php

/**
 * Plan omnisyn-demo-users, criteria 1, 2, 5, 7, 15 to 20 on fakes: the demo users are created only behind
 * OMNISYN_SEED_DEMO=1, with the catalogue's groups and flags, never touching an existing user, never leaking the
 * password. Built through the Provisioner so no constructor signature is assumed.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance;

require_once dirname(__DIR__) . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Provision\CodeStore;
use OpenEMR\Modules\OmniSyn\Provision\Outcome;
use OpenEMR\Modules\OmniSyn\Provision\ProvisionReport;
use OpenEMR\Modules\OmniSyn\Provision\Step;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\DemoRig;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeDemoUserStore;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakePasswordHasher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class DemoUserSeederTest extends TestCase
{
    private const USERS = ['demo_clerk', 'demo_doctor', 'demo_billing'];
    private const OVERRIDE = 'Other1!pw';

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
            'blank' => [['SEED_DEMO' => '', 'DEMO_PASSWORD' => self::OVERRIDE]],
            'two' => [['SEED_DEMO' => '2', 'DEMO_PASSWORD' => self::OVERRIDE]],
        ];
    }

    /**
     * @param array<string, string> $env
     */
    #[Test]
    #[DataProvider('demoOffProvider')]
    public function withoutTheExactOptInNoUserNoPasswordHashAndNoRoleMapEntryIsWritten(array $env): void
    {
        $demo = new DemoRig($this, $env);

        $report = $demo->rig->provisioner()->run();

        $this->assertSame([], $demo->users->writes);
        $this->assertSame([], $demo->users->users);
        $this->assertSame([], $demo->hasher->received, 'the password is not even hashed');
        $this->assertSame([], $demo->storedRoleMap());
        $this->assertFalse($demo->rig->has('role_map'));
        foreach ($report->entries() as $entry) {
            $this->assertNotSame(Step::DemoUsers, $entry->step);
        }
    }

    #[Test]
    public function theSettingsOnlyEntryNeverCreatesDemoUsers(): void
    {
        $demo = new DemoRig($this, ['SEED_DEMO' => '1']);

        $demo->rig->runSettings();

        $this->assertSame([], $demo->users->writes);
        $this->assertFalse($demo->rig->has('role_map'));
    }

    #[Test]
    public function withTheOptInAndNoPasswordTheThreeUsersAreCreatedWithThePasswordDemo(): void
    {
        $demo = new DemoRig($this, ['SEED_DEMO' => '1']);

        $report = $demo->rig->provisioner()->run();

        $this->assertSame(self::USERS, $demo->users->created(), 'catalogue order');
        $this->assertSame(['demo'], $demo->hasher->received, 'hashed once per run');
        foreach (self::USERS as $username) {
            $this->assertSame(Outcome::Applied, $report->outcome(Step::DemoUsers, 'user.' . $username), $username);
        }
        $this->assertFalse($report->hasFailed());
    }

    #[Test]
    public function theCatalogueGroupsFlagsFacilityAndMarkerAreExactlyThePlans(): void
    {
        $demo = new DemoRig($this, ['SEED_DEMO' => '1']);

        $demo->rig->provisioner()->run();

        $byName = [];
        foreach ($demo->users->writes as $write) {
            if ($write['op'] === 'create') {
                $byName[$write['username']] = $write['detail'];
            }
        }
        $expected = [
            'demo_clerk' => ['Demo', 'Clerk', ['Clinicians', 'Front Office'], 0, 0],
            'demo_doctor' => ['Demo', 'Doctor', ['Physicians'], 1, 1],
            'demo_billing' => ['Demo', 'Billing', ['Accounting', 'Clinicians'], 0, 0],
        ];
        $this->assertSame(array_keys($expected), array_keys($byName));
        foreach ($expected as $username => [$first, $last, $groups, $authorized, $calendar]) {
            $detail = $byName[$username];
            $this->assertSame($first, $detail['firstName'], $username);
            $this->assertSame($last, $detail['lastName'], $username);
            $sorted = $detail['groupTitles'];
            $this->assertIsArray($sorted);
            sort($sorted);
            $this->assertSame($groups, $sorted, $username);
            $this->assertSame($authorized, $detail['authorized'], $username);
            $this->assertSame($calendar, $detail['calendar'], $username);
            $this->assertSame($demo->users->facility, $detail['facility'], $username . ': the default facility from the store, never hard-coded');
            $this->assertSame(FakeDemoUserStore::MARKER, $detail['marker'], $username);
        }
        $this->assertSame(['demo_clerk', 'demo_doctor', 'demo_billing'], $demo->users->assigned(), 'groups assigned after create, per user');
        $this->assertNotContains('admin', array_keys($demo->users->users), 'admin is neither created nor touched');
    }

    #[Test]
    public function theOverridePasswordIsHashedExactlyAsGivenAndOnlyDemoIsReplaced(): void
    {
        $demo = new DemoRig($this, ['SEED_DEMO' => '1', 'DEMO_PASSWORD' => self::OVERRIDE]);

        $demo->rig->provisioner()->run();

        $this->assertSame([self::OVERRIDE], $demo->hasher->received);
        foreach ($demo->users->users as $row) {
            $this->assertSame(FakePasswordHasher::HASH_PREFIX . sha1('fake-salt' . self::OVERRIDE), $row['hash']);
        }
    }

    #[Test]
    public function aPasswordWithSurroundingSpacesIsUsedAsReturnedByTheEnvReader(): void
    {
        $demo = new DemoRig($this, ['SEED_DEMO' => '1', 'DEMO_PASSWORD' => ' Sp ace1 ']);

        $demo->rig->provisioner()->run();

        $this->assertSame([' Sp ace1 '], $demo->hasher->received);
    }

    #[Test]
    public function aBlankPasswordFallsBackToDemo(): void
    {
        $demo = new DemoRig($this, ['SEED_DEMO' => '1', 'DEMO_PASSWORD' => '   ']);

        $demo->rig->provisioner()->run();

        $this->assertSame(['demo'], $demo->hasher->received);
    }

    #[Test]
    public function theSecondRunWritesNothingAndDoesNotHashAgain(): void
    {
        $demo = new DemoRig($this, ['SEED_DEMO' => '1', 'DEMO_PASSWORD' => self::OVERRIDE]);
        $provisioner = $demo->rig->provisioner();
        $provisioner->run();
        $writes = $demo->users->writes;
        $users = $demo->users->users;
        $settings = $demo->rig->store->rows;
        $settingCalls = count($demo->rig->store->calls);

        $second = $provisioner->run();

        $this->assertSame($writes, $demo->users->writes, 'no create and no group assignment');
        $this->assertSame($users, $demo->users->users);
        $this->assertSame($settings, $demo->rig->store->rows, 'role_map and every other setting unchanged');
        $this->assertSame([self::OVERRIDE], $demo->hasher->received, 'lazy hash: nothing to create, nothing hashed');
        foreach (self::USERS as $username) {
            $this->assertSame(Outcome::AlreadyPresent, $second->outcome(Step::DemoUsers, 'user.' . $username), $username);
        }
        $this->assertCount($settingCalls, $demo->rig->store->calls, 'not even a settings write on the second run');
    }

    #[Test]
    public function aChangedPasswordLaterDoesNotTouchExistingUsers(): void
    {
        $demo = new DemoRig($this, ['SEED_DEMO' => '1']);
        $demo->rig->provisioner()->run();
        $before = $demo->users->users;
        $demo->rig->setEnv(['BASE_URL' => 'https://omnisyn.example.test', 'SEED_DEMO' => '1', 'DEMO_PASSWORD' => self::OVERRIDE]);

        $demo->rig->provisioner()->run();

        $this->assertSame($before, $demo->users->users);
    }

    #[Test]
    public function anExistingUserIsLeftExactlyAsItIsAndTheOthersAreStillCreated(): void
    {
        $demo = new DemoRig($this, ['SEED_DEMO' => '1']);
        $demo->users->preload('demo_clerk', 'hand made', ['Accounting'], 'HAND-HASH');
        $before = $demo->users->users['demo_clerk'];

        $report = $demo->rig->provisioner()->run();

        $this->assertSame($before, $demo->users->users['demo_clerk']);
        $this->assertSame(Outcome::AlreadyPresent, $report->outcome(Step::DemoUsers, 'user.demo_clerk'));
        $this->assertSame(['demo_doctor', 'demo_billing'], $demo->users->created());
        $this->assertSame(['demo_doctor', 'demo_billing'], $demo->users->assigned());
    }

    /**
     * @return array<string, array{?string, list<string>}> info, groups
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function existingUserProvider(): array
    {
        return [
            'marked, with a group' => ['OmniSyn demo user', ['Accounting']],
            'unmarked, with a group' => ['somebody else', ['Accounting']],
            'no info, with a group' => [null, ['Accounting']],
        ];
    }

    /**
     * @param list<string> $groups
     */
    #[Test]
    #[DataProvider('existingUserProvider')]
    public function anExistingUserIsNeverTouchedWhateverItsMarkerOrGroups(?string $info, array $groups): void
    {
        $demo = new DemoRig($this, ['SEED_DEMO' => '1']);
        $demo->users->preload('demo_clerk', $info, $groups, 'EXISTING-HASH');
        $before = $demo->users->users['demo_clerk'];

        $report = $demo->rig->provisioner()->run();

        $this->assertSame(Outcome::AlreadyPresent, $report->outcome(Step::DemoUsers, 'user.demo_clerk'));
        $this->assertNull($report->outcome(Step::DemoUsers, 'user.demo_clerk.no_groups'));
        $this->assertSame($before, $demo->users->users['demo_clerk']);
        foreach ($demo->users->writes as $write) {
            $this->assertNotSame('demo_clerk', $write['username'], 'no create, assign or delete for an existing user');
        }
        $this->assertSame(['demo_doctor', 'demo_billing'], $demo->users->created());
    }

    /**
     * @return array<string, array{?string}> info
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function groupLessUserProvider(): array
    {
        return [
            'marked' => ['OmniSyn demo user'],
            'unmarked' => ['somebody else'],
            'no info' => [null],
        ];
    }

    #[Test]
    #[DataProvider('groupLessUserProvider')]
    public function anExistingUserWithNoAclGroupIsReportedSkippedAndNothingIsWrittenForIt(?string $info): void
    {
        $demo = new DemoRig($this, ['SEED_DEMO' => '1']);
        $demo->users->preload('demo_clerk', $info, [], 'EXISTING-HASH');
        $before = $demo->users->users['demo_clerk'];

        $report = $demo->rig->provisioner()->run();

        $this->assertSame(Outcome::Skipped, $report->outcome(Step::DemoUsers, 'user.demo_clerk.no_groups'));
        $this->assertNotSame(Outcome::AlreadyPresent, $report->outcome(Step::DemoUsers, 'user.demo_clerk'), 'not reported healthy');
        $this->assertSame($before, $demo->users->users['demo_clerk'], 'no group granted, hash and info untouched');
        $this->assertSame([], $demo->users->users['demo_clerk']['groups']);
        foreach ($demo->users->writes as $write) {
            $this->assertNotSame('demo_clerk', $write['username'], 'no create, assign or delete for the group-less user');
        }
        $this->assertSame(['demo_doctor', 'demo_billing'], $demo->users->created());
        $this->assertFalse($report->hasFailed());
    }

    #[Test]
    public function aFailedGroupAssignmentRemovesWhatThisRunCreatedAndTheNextUserIsStillAttempted(): void
    {
        $demo = new DemoRig($this, ['SEED_DEMO' => '1', 'DEMO_PASSWORD' => self::OVERRIDE]);
        $demo->users->failAssignFor = 'demo_clerk';
        $demo->users->assignFailure = new \RuntimeException('assign-secret-message ' . self::OVERRIDE);

        $report = $demo->rig->provisioner()->run();

        $this->assertSame(Outcome::Failed, $report->outcome(Step::DemoUsers, 'user.demo_clerk'));
        $this->assertSame(['demo_clerk'], $demo->users->deleted(), 'the rows this run created are removed again');
        $this->assertArrayNotHasKey('demo_clerk', $demo->users->users);
        $this->assertSame(Outcome::Applied, $report->outcome(Step::DemoUsers, 'user.demo_doctor'));
        $this->assertSame(Outcome::Applied, $report->outcome(Step::DemoUsers, 'user.demo_billing'));
        $this->assertSame(['Physicians'], $demo->users->users['demo_doctor']['groups']);
        $this->assertTrue($report->hasFailed());
        $causes = [];
        foreach ($report->entries() as $entry) {
            if ($entry->label() === 'demo_users.user.demo_clerk') {
                $causes[] = $entry->cause;
            }
        }
        $this->assertSame([\RuntimeException::class], $causes);
        $dump = $demo->rig->logger->dump();
        $this->assertStringNotContainsString('assign-secret-message', $dump);
        $this->assertStringNotContainsString(self::OVERRIDE, $dump);
        $this->assertCount(1, $demo->rig->logger->records);
    }

    #[Test]
    public function aFailedAssignmentOfAnExistingUsersNeighbourNeverDeletesTheExistingUser(): void
    {
        $demo = new DemoRig($this, ['SEED_DEMO' => '1']);
        $demo->users->preload('demo_clerk', FakeDemoUserStore::MARKER, ['Accounting'], 'EXISTING-HASH');
        $demo->users->failAssignFor = 'demo_doctor';

        $demo->rig->provisioner()->run();

        $this->assertSame(['demo_doctor'], $demo->users->deleted());
        $this->assertArrayHasKey('demo_clerk', $demo->users->users);
        $this->assertSame('EXISTING-HASH', $demo->users->users['demo_clerk']['hash']);
    }

    /**
     * @return array<string, array{list<string>, list<string>}> known groups, then usernames that must be skipped
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function missingGroupProvider(): array
    {
        return [
            'no Front Office' => [['Administrators', 'Clinicians', 'Physicians', 'Accounting'], ['demo_clerk']],
            'no Clinicians' => [['Administrators', 'Physicians', 'Front Office', 'Accounting'], ['demo_clerk', 'demo_billing']],
            'no Physicians' => [['Administrators', 'Clinicians', 'Front Office', 'Accounting'], ['demo_doctor']],
        ];
    }

    /**
     * @param list<string> $groups
     * @param list<string> $skipped
     */
    #[Test]
    #[DataProvider('missingGroupProvider')]
    public function aUserWhoseGroupIsMissingIsSkippedAndNothingIsWrittenForIt(array $groups, array $skipped): void
    {
        $demo = new DemoRig($this, ['SEED_DEMO' => '1'], $groups);

        $report = $demo->rig->provisioner()->run();

        foreach (self::USERS as $username) {
            if (in_array($username, $skipped, true)) {
                $this->assertSame(Outcome::Skipped, $report->outcome(Step::DemoUsers, 'user.' . $username), $username);
                $this->assertArrayNotHasKey($username, $demo->users->users, 'never a user without its groups');
            } else {
                $this->assertSame(Outcome::Applied, $report->outcome(Step::DemoUsers, 'user.' . $username), $username);
            }
        }
        $this->assertFalse($report->hasFailed(), 'a skip is not a failure');
        $logged = $demo->rig->logger->records[0]['context']['skipped'] ?? [];
        $this->assertIsArray($logged);
        $this->assertContains('demo_users.user.' . $skipped[0], $logged, 'the skip is in the single log record');
    }

    #[Test]
    public function withNoFacilityAllThreeAreSkippedAndNothingIsWritten(): void
    {
        $demo = new DemoRig($this, ['SEED_DEMO' => '1']);
        $demo->users->facility = null;

        $report = $demo->rig->provisioner()->run();

        foreach (self::USERS as $username) {
            $this->assertSame(Outcome::Skipped, $report->outcome(Step::DemoUsers, 'user.' . $username), $username);
        }
        $this->assertSame([], $demo->users->writes);
        $this->assertSame([], $demo->hasher->received);
        $this->assertFalse($report->hasFailed());
    }

    #[Test]
    public function aFailingCreateIsReportedByClassNameOnlyAndTheNextUserIsStillAttempted(): void
    {
        $demo = new DemoRig($this, ['SEED_DEMO' => '1', 'DEMO_PASSWORD' => self::OVERRIDE]);
        $demo->users->failCreateFor = 'demo_clerk';
        $demo->users->failure = new \RuntimeException('store-secret-message ' . self::OVERRIDE);

        $report = $demo->rig->provisioner()->run();

        $this->assertSame(Outcome::Failed, $report->outcome(Step::DemoUsers, 'user.demo_clerk'));
        $causes = [];
        foreach ($report->entries() as $entry) {
            if ($entry->label() === 'demo_users.user.demo_clerk') {
                $causes[] = $entry->cause;
            }
        }
        $this->assertSame([\RuntimeException::class], $causes);
        $this->assertArrayNotHasKey('demo_clerk', $demo->users->users, 'nothing stays behind for the failed user');
        $this->assertSame(['demo_doctor', 'demo_billing'], $demo->users->created());
        $this->assertTrue($report->hasFailed(), 'the CLI exits 1 on any failure');
        $records = $demo->rig->logger->records;
        $this->assertCount(1, $records);
        $this->assertSame('warning', $records[0]['level']);
        $dump = $demo->rig->logger->dump();
        $this->assertStringNotContainsString('store-secret-message', $dump);
        $this->assertStringNotContainsString(self::OVERRIDE, $dump);
        $this->assertStringContainsString('RuntimeException', $dump);
    }

    #[Test]
    public function aFailingHasherCreatesNoUserAndLeaksNothing(): void
    {
        $demo = new DemoRig($this, ['SEED_DEMO' => '1', 'DEMO_PASSWORD' => self::OVERRIDE]);
        $demo->hasher->failure = new \RuntimeException('hash-secret-message ' . self::OVERRIDE);

        $report = $demo->rig->provisioner()->run();

        $this->assertTrue($report->hasFailed());
        $this->assertSame([], $demo->users->users);
        $this->assertSame([], $demo->users->writes);
        $dump = $demo->rig->logger->dump();
        $this->assertStringNotContainsString('hash-secret-message', $dump);
        $this->assertStringNotContainsString(self::OVERRIDE, $dump);
        $this->assertCount(1, $demo->rig->logger->records);
    }

    #[Test]
    public function theDemoUsersStepStillRunsWhenTheDemoDataStepFails(): void
    {
        $demo = new DemoRig($this, ['SEED_DEMO' => '1']);
        $codes = $this->createStub(CodeStore::class);
        $codes->method('typeId')->willThrowException(new \RuntimeException('codes down'));
        $demo->rig->wire->with($codes);

        $report = $demo->rig->provisioner()->run();

        $this->assertTrue($report->hasFailed());
        $this->assertSame(self::USERS, $demo->users->created());
        $demoIndex = null;
        $usersIndex = null;
        foreach ($report->entries() as $i => $entry) {
            if ($entry->step === Step::Demo) {
                $demoIndex = $i;
            }
            if ($entry->step === Step::DemoUsers && $usersIndex === null) {
                $usersIndex = $i;
            }
        }
        $this->assertNotNull($demoIndex);
        $this->assertNotNull($usersIndex);
        $this->assertGreaterThan($demoIndex, $usersIndex, 'runs after the existing demo-data step');
    }

    #[Test]
    public function exactlyOneLogRecordNamesTheItemsAndNeverThePasswordOrHash(): void
    {
        $demo = new DemoRig($this, ['SEED_DEMO' => '1', 'DEMO_PASSWORD' => self::OVERRIDE]);

        $report = $demo->rig->provisioner()->run();

        $records = $demo->rig->logger->records;
        $this->assertCount(1, $records);
        $this->assertSame('info', $records[0]['level']);
        $applied = $records[0]['context']['applied'] ?? [];
        $this->assertIsArray($applied);
        foreach (self::USERS as $username) {
            $this->assertContains('demo_users.user.' . $username, $applied);
        }
        $this->assertContains('demo_users.role_map', $applied);
        $dump = $demo->rig->logger->dump();
        $this->assertStringNotContainsString(self::OVERRIDE, $dump);
        $this->assertStringNotContainsString(FakePasswordHasher::HASH_PREFIX, $dump);
        $this->assertStringNotContainsString(self::OVERRIDE, $this->reportText($report));
        $this->assertStringNotContainsString(FakePasswordHasher::HASH_PREFIX, $this->reportText($report));
        $this->assertStringNotContainsString(self::OVERRIDE, (string) json_encode($demo->users->writes));
        $this->assertStringNotContainsString(self::OVERRIDE, (string) json_encode($demo->rig->store->rows));
    }

    private function reportText(ProvisionReport $report): string
    {
        $out = '';
        foreach ($report->entries() as $entry) {
            $out .= $entry->label() . '|' . $entry->outcome->value . '|' . ($entry->cause ?? '') . "\n";
        }
        return $out;
    }
}
