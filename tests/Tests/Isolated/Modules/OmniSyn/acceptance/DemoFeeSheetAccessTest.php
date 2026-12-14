<?php

/**
 * Plan omnisyn-deploy-fixes, criteria 7 to 15: demo_clerk gets the narrow fee-sheet group additively, on new users,
 * on already seeded users and through "Reset demo", and never touches a user that is not a marked demo user.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance;

require_once dirname(__DIR__) . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Provision\AccessGrantingGroupStore;
use OpenEMR\Modules\OmniSyn\Provision\DemoAccessGrant;
use OpenEMR\Modules\OmniSyn\Provision\DemoUser;
use OpenEMR\Modules\OmniSyn\Provision\DemoUserResetter;
use OpenEMR\Modules\OmniSyn\Provision\DemoUsers;
use OpenEMR\Modules\OmniSyn\Provision\DemoUserSeeder;
use OpenEMR\Modules\OmniSyn\Provision\Outcome;
use OpenEMR\Modules\OmniSyn\Provision\ProvisionReport;
use OpenEMR\Modules\OmniSyn\Provision\ReportEntry;
use OpenEMR\Modules\OmniSyn\Provision\Step;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\DemoRig;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeAccessGroupStore;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeDemoUserStore;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeEnvReader;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeGroupAdderStore;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakePasswordHasher;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeRestoreStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class DemoFeeSheetAccessTest extends TestCase
{
    private const GROUP = DemoUsers::ACCESS_GROUP;
    private const KNOWN = ['Front Office', 'Physicians', 'Accounting', 'Clinicians', 'Administrators'];

    /**
     * @return array<string, array{array<string, string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function demoOffProvider(): array
    {
        return [
            'unset' => [[]],
            'blank' => [['SEED_DEMO' => '']],
            'zero' => [['SEED_DEMO' => '0']],
            'true word' => [['SEED_DEMO' => 'true']],
            'two' => [['SEED_DEMO' => '2']],
        ];
    }

    /**
     * @return array<string, array{list<?string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function notAMarkedDemoUserProvider(): array
    {
        return [
            'absent' => [[]],
            'info null' => [[null]],
            'info other text' => [['created by an admin']],
            'duplicate rows' => [[DemoUsers::LABEL, DemoUsers::LABEL]],
            'marker plus foreign row' => [[DemoUsers::LABEL, null]],
        ];
    }

    private function grant(FakeGroupAdderStore $users, FakeAccessGroupStore $group, string $seed = '1'): DemoAccessGrant
    {
        return new DemoAccessGrant(new FakeEnvReader(['SEED_DEMO' => $seed]), $group, $users, $users);
    }

    private function user(string $username): DemoUser
    {
        foreach (DemoUsers::all() as $user) {
            if ($user->username === $username) {
                return $user;
            }
        }
        $this->fail('not a catalogue user: ' . $username);
    }

    /**
     * @return list<ReportEntry>
     */
    private function entriesFor(ProvisionReport $report, string $username): array
    {
        return array_values(array_filter(
            $report->entries(),
            static fn (ReportEntry $entry): bool => str_contains($entry->name, $username)
        ));
    }

    private function markedWorld(): FakeGroupAdderStore
    {
        $users = new FakeGroupAdderStore();
        $users->preload('demo_clerk', [DemoUsers::LABEL], ['Front Office', 'Clinicians']);
        $users->preload('demo_doctor', [DemoUsers::LABEL], ['Physicians']);
        $users->preload('demo_billing', [DemoUsers::LABEL], ['Accounting', 'Clinicians']);
        return $users;
    }

    // Criterion 7

    #[Test]
    public function theCatalogueIsUnchangedAndOnlyTheClerkIsGrantedTheNewGroup(): void
    {
        $shape = array_map(
            static fn (DemoUser $u): array => [$u->username, $u->firstName, $u->lastName, $u->groupTitles, $u->authorized, $u->calendar],
            DemoUsers::all()
        );

        $this->assertSame([
            ['demo_clerk', 'Demo', 'Clerk', ['Front Office', 'Clinicians'], 0, 0],
            ['demo_doctor', 'Demo', 'Doctor', ['Physicians'], 1, 1],
            ['demo_billing', 'Demo', 'Billing', ['Accounting', 'Clinicians'], 0, 0],
        ], $shape);
        $constants = (new \ReflectionClass(DemoUsers::class))->getConstants();
        $this->assertSame(['demo_clerk' => [$constants['ACCESS_GROUP']]], $constants['ACCESS_GRANTS']);
        $this->assertIsArray($constants['ROLE_MAP']);
        $this->assertArrayNotHasKey($constants['ACCESS_GROUP'], $constants['ROLE_MAP'], 'the new group never maps to an OmniSyn role');
        $this->assertNotContains($constants['ACCESS_GROUP'], $constants['ROLE_MAP']);
        foreach (DemoUsers::all() as $user) {
            $this->assertNotContains(DemoUsers::ACCESS_GROUP, $user->groupTitles);
        }
    }

    // Criterion 8

    #[Test]
    public function theDecoratorAppendsTheGroupForTheClerkOnlyAndOnlyOnce(): void
    {
        $inner = new FakeDemoUserStore();
        $decorator = new AccessGrantingGroupStore($inner, new FakeAccessGroupStore(true));
        $clerk = $this->user('demo_clerk');

        $decorator->assignGroups($clerk, ['Front Office', 'Clinicians']);
        $decorator->assignGroups($clerk, ['Front Office', self::GROUP, 'Clinicians']);
        $decorator->assignGroups($clerk, [self::GROUP, 'Front Office']);

        $this->assertSame(['Front Office', 'Clinicians', self::GROUP], $inner->writes[0]['detail']['titles']);
        $this->assertSame(['Front Office', self::GROUP, 'Clinicians'], $inner->writes[1]['detail']['titles']);
        $second = $inner->writes[2]['detail']['titles'];
        $this->assertIsArray($second);
        $this->assertCount(1, array_keys($second, self::GROUP, true), 'once, also when it was already in the list');
        $this->assertEqualsCanonicalizing(['Front Office', self::GROUP], $second);
    }

    #[Test]
    public function otherUsersReceiveExactlyTheTitlesTheyWereGiven(): void
    {
        $inner = new FakeDemoUserStore();
        $decorator = new AccessGrantingGroupStore($inner, new FakeAccessGroupStore(true));

        $decorator->assignGroups($this->user('demo_doctor'), ['Physicians']);
        $decorator->assignGroups($this->user('demo_billing'), ['Accounting', 'Clinicians']);
        $decorator->assignGroups(new DemoUser('realdoc', 'Real', 'Doc', ['Physicians'], 1, 1), ['Physicians', 'Clinicians']);

        $this->assertSame(['Physicians'], $inner->writes[0]['detail']['titles']);
        $this->assertSame(['Accounting', 'Clinicians'], $inner->writes[1]['detail']['titles']);
        $this->assertSame(['Physicians', 'Clinicians'], $inner->writes[2]['detail']['titles']);
        $this->assertSame(['demo_doctor', 'demo_billing', 'realdoc'], $inner->assigned());
    }

    #[Test]
    public function withoutTheGroupNothingIsAppended(): void
    {
        $inner = new FakeDemoUserStore();
        $decorator = new AccessGrantingGroupStore($inner, new FakeAccessGroupStore(false));

        $decorator->assignGroups($this->user('demo_clerk'), ['Front Office', 'Clinicians']);

        $this->assertSame(['Front Office', 'Clinicians'], $inner->writes[0]['detail']['titles']);
    }

    #[Test]
    public function everyOtherDecoratorMethodDelegatesUnchanged(): void
    {
        $inner = new FakeDemoUserStore();
        $inner->preload('someone', null, ['Physicians']);
        $decorator = new AccessGrantingGroupStore($inner, new FakeAccessGroupStore(true));
        $clerk = $this->user('demo_clerk');

        $this->assertTrue($decorator->exists('someone'));
        $this->assertFalse($decorator->exists('nobody'));
        $this->assertSame($inner->facility, $decorator->defaultFacility());
        $this->assertTrue($decorator->hasAclGroups('someone'));
        $this->assertFalse($decorator->hasAclGroups('nobody'));
        $id = $decorator->create($clerk, $inner->facility ?? $this->fail('facility'), 'HASH-1', 'label-1');
        $this->assertSame(100, $id);
        $decorator->deleteCreated($id, 'demo_clerk');

        $this->assertSame(['demo_clerk'], $inner->created());
        $this->assertSame(['demo_clerk'], $inner->deleted());
        $this->assertSame('HASH-1', $inner->writes[0]['detail']['hash']);
        $this->assertSame('label-1', $inner->writes[0]['detail']['marker']);
        $this->assertSame(['Front Office', 'Clinicians'], $inner->writes[0]['detail']['groupTitles'], 'create() is not given the extra group');
    }

    // Criterion 9

    #[Test]
    public function seedingThroughTheDecoratorLeavesTheClerkWithTheNewGroupAndTheOthersAsTheCatalogueSays(): void
    {
        $inner = new FakeDemoUserStore();
        $seeder = new DemoUserSeeder(
            new FakeEnvReader(['SEED_DEMO' => '1']),
            new AccessGrantingGroupStore($inner, new FakeAccessGroupStore(true)),
            new FakePasswordHasher(),
            static fn (): array => self::KNOWN,
        );

        $report = $seeder->seed();

        $this->assertFalse($report->hasFailed());
        $this->assertSame(['Front Office', 'Clinicians', self::GROUP], $inner->users['demo_clerk']['groups']);
        $this->assertSame(['Physicians'], $inner->users['demo_doctor']['groups']);
        $this->assertSame(['Accounting', 'Clinicians'], $inner->users['demo_billing']['groups']);
    }

    #[Test]
    public function resetDemoKeepsTheNewGroupOnTheClerk(): void
    {
        $inner = new FakeDemoUserStore();
        $resetter = new DemoUserResetter(
            new FakeRestoreStore(),
            new AccessGrantingGroupStore($inner, new FakeAccessGroupStore(true)),
            new FakePasswordHasher(),
            new FakeEnvReader([]),
            static fn (): array => self::KNOWN,
        );

        $restored = $resetter->restoreRows();
        $failed = $resetter->assignGroups($restored);

        $this->assertSame(0, $failed);
        $this->assertSame(['Front Office', 'Clinicians', self::GROUP], $inner->users['demo_clerk']['groups']);
        $this->assertSame(['Physicians'], $inner->users['demo_doctor']['groups']);
        $this->assertSame(['Accounting', 'Clinicians'], $inner->users['demo_billing']['groups']);
    }

    // Criterion 10

    #[Test]
    public function repairAddsTheGroupToTheMarkedClerkOnlyAndRemovesNothing(): void
    {
        $users = $this->markedWorld();
        $grant = $this->grant($users, new FakeAccessGroupStore(true));

        $report = $grant->repairMembers();

        $this->assertSame([['op' => 'addGroups', 'username' => 'demo_clerk', 'titles' => [self::GROUP]]], $users->writes);
        $this->assertSame(['Front Office', 'Clinicians', self::GROUP], $users->groups['demo_clerk']);
        $this->assertSame(['Physicians'], $users->groups['demo_doctor']);
        $this->assertSame(['Accounting', 'Clinicians'], $users->groups['demo_billing']);
        $entries = $this->entriesFor($report, 'demo_clerk');
        $this->assertNotSame([], $entries);
        foreach ($entries as $entry) {
            $this->assertSame(Outcome::Applied, $entry->outcome);
        }
        $this->assertFalse($report->hasFailed());
    }

    #[Test]
    public function aSecondRepairWritesNothingAndReportsAlreadyPresent(): void
    {
        $users = $this->markedWorld();
        $grant = $this->grant($users, new FakeAccessGroupStore(true));
        $grant->repairMembers();

        $report = $grant->repairMembers();

        $this->assertCount(1, $users->writes, 'still only the first run wrote');
        $entries = $this->entriesFor($report, 'demo_clerk');
        $this->assertNotSame([], $entries);
        foreach ($entries as $entry) {
            $this->assertSame(Outcome::AlreadyPresent, $entry->outcome);
        }
    }

    // Criterion 11

    /**
     * @param list<?string> $infos
     */
    #[Test]
    #[DataProvider('notAMarkedDemoUserProvider')]
    public function aClerkThatIsNotExactlyOneMarkedRowIsNeitherWrittenNorRepaired(array $infos): void
    {
        $users = new FakeGroupAdderStore();
        $users->preload('demo_clerk', $infos, ['Physicians']);
        $users->preload('realdoc', [null], ['Physicians']);
        $grant = $this->grant($users, new FakeAccessGroupStore(true));

        $report = $grant->repairMembers();

        $this->assertSame([], $users->writes);
        $this->assertSame(['Physicians'], $users->groups['demo_clerk']);
        $this->assertSame(['Physicians'], $users->groups['realdoc']);
        $this->assertNotContains('realdoc', $users->queried, 'a user outside the catalogue is never even read');
        $this->assertSame([], array_values(array_diff($users->queried, array_keys(DemoUsers::ACCESS_GRANTS))), 'only the granted catalogue usernames are queried');
        $entries = $this->entriesFor($report, 'demo_clerk');
        $this->assertNotSame([], $entries);
        foreach ($entries as $entry) {
            $this->assertSame(Outcome::Skipped, $entry->outcome);
        }
    }

    #[Test]
    public function aMarkedUserWithNoAclGroupIsSkippedAndNeverWritten(): void
    {
        $users = new FakeGroupAdderStore();
        $users->preload('demo_clerk', [DemoUsers::LABEL], []);
        $grant = $this->grant($users, new FakeAccessGroupStore(true));

        $report = $grant->repairMembers();

        $this->assertSame([], $users->writes, 'addGroups() is never called');
        $this->assertSame([], $users->groups['demo_clerk']);
        $this->assertSame(Outcome::Skipped, $report->outcome(Step::DemoUsers, 'access.demo_clerk.no_groups'));
        $this->assertFalse($report->hasFailed());
    }

    #[Test]
    public function theDecoratorAppendsNothingWhenTheClerkIsGivenNoTitles(): void
    {
        $inner = new FakeDemoUserStore();
        $decorator = new AccessGrantingGroupStore($inner, new FakeAccessGroupStore(true));

        $decorator->assignGroups($this->user('demo_clerk'), []);

        $this->assertSame([], $inner->writes[0]['detail']['titles']);
    }

    // Criterion 12

    /**
     * @param array<string, string> $env
     */
    #[Test]
    #[DataProvider('demoOffProvider')]
    public function withoutTheExactOptInNeitherStepCallsAnyStore(array $env): void
    {
        $users = $this->markedWorld();
        $group = new FakeAccessGroupStore(false);
        $grant = new DemoAccessGrant(new FakeEnvReader($env), $group, $users, $users);

        $grant->ensureGroup();
        $grant->repairMembers();

        $this->assertSame([], $group->calls);
        $this->assertSame([], $users->queried);
        $this->assertSame([], $users->writes);
    }

    #[Test]
    public function aPaddedOneIsTheOptInLikeTheOtherDemoSteps(): void
    {
        $users = $this->markedWorld();
        $group = new FakeAccessGroupStore(false);
        $grant = $this->grant($users, $group, ' 1 ');

        $grant->ensureGroup();
        $grant->repairMembers();

        $this->assertContains('ensureGroup', $group->calls);
        $this->assertSame([['op' => 'addGroups', 'username' => 'demo_clerk', 'titles' => [self::GROUP]]], $users->writes);
    }

    #[Test]
    public function ensureGroupReportsAppliedWhenOnlyTheAclWasMissingAndAlreadyPresentWhenBothExisted(): void
    {
        $users = $this->markedWorld();
        $groupOnly = new FakeAccessGroupStore(true, false);
        $bothMissing = new FakeAccessGroupStore(false);
        $both = new FakeAccessGroupStore(true, true);

        $a = $this->grant($users, $groupOnly)->ensureGroup();
        $b = $this->grant($users, $bothMissing)->ensureGroup();
        $c = $this->grant($users, $both)->ensureGroup();

        $this->assertSame(Outcome::Applied, $a->outcome(Step::DemoUsers, 'access_group'), 'group present, ACL written');
        $this->assertSame(Outcome::Applied, $b->outcome(Step::DemoUsers, 'access_group'));
        $this->assertSame(Outcome::AlreadyPresent, $c->outcome(Step::DemoUsers, 'access_group'), 'nothing written');
        $this->assertTrue($groupOnly->hasAcl);

        $again = $this->grant($users, $groupOnly)->ensureGroup();
        $this->assertSame(Outcome::AlreadyPresent, $again->outcome(Step::DemoUsers, 'access_group'), 'a second run writes nothing');
    }

    // Criterion 13

    #[Test]
    public function repairWritesNothingWhileTheGroupIsAbsent(): void
    {
        $users = $this->markedWorld();
        $grant = $this->grant($users, new FakeAccessGroupStore(false));

        $grant->repairMembers();

        $this->assertSame([], $users->writes);
        $this->assertSame(['Front Office', 'Clinicians'], $users->groups['demo_clerk']);
    }

    #[Test]
    public function aFailedGroupCreationIsReportedByClassNameOnlyAndTheOtherStepsStillRun(): void
    {
        $demo = new DemoRig($this, ['SEED_DEMO' => '1']);
        $group = new FakeAccessGroupStore(false);
        $group->ensureFailure = new \RuntimeException('secret-message-0042');
        $members = new FakeGroupAdderStore();
        $members->source = $demo->users;
        $demo->rig->wire->with(new DemoAccessGrant(new FakeEnvReader(['SEED_DEMO' => '1']), $group, $members, $members));

        $report = $demo->rig->provisioner()->run();

        $failed = array_values(array_filter(
            $report->entries(),
            static fn (ReportEntry $e): bool => $e->step === Step::DemoUsers && $e->name === 'access_group'
        ));
        $this->assertCount(1, $failed);
        $this->assertSame(Outcome::Failed, $failed[0]->outcome);
        $this->assertSame(\RuntimeException::class, $failed[0]->cause);
        $this->assertStringNotContainsString('secret-message-0042', $demo->rig->logger->dump());
        $this->assertStringNotContainsString('secret-message-0042', print_r($report, true));
        $this->assertSame(['demo_clerk', 'demo_doctor', 'demo_billing'], $demo->users->created(), 'the users step still ran');
        $this->assertSame([], $members->writes, 'no membership is written while the group is absent');
    }

    #[Test]
    public function anErrorFromTheGroupStorePropagates(): void
    {
        $demo = new DemoRig($this, ['SEED_DEMO' => '1']);
        $group = new FakeAccessGroupStore(false);
        $group->ensureFailure = new \Error('defect');
        $members = new FakeGroupAdderStore();
        $demo->rig->wire->with(new DemoAccessGrant(new FakeEnvReader(['SEED_DEMO' => '1']), $group, $members, $members));

        $this->expectException(\Error::class);
        $this->expectExceptionMessage('defect');

        $demo->rig->provisioner()->run();
    }

    // Criterion 14

    #[Test]
    public function theProvisionerEnsuresTheGroupBeforeTheUsersStepAndRepairsMembersAfterIt(): void
    {
        $demo = new DemoRig($this, ['SEED_DEMO' => '1']);
        $group = new FakeAccessGroupStore(false);
        $clerkExistedWhenGroupWasEnsured = null;
        $group->onEnsure = static function () use ($demo, &$clerkExistedWhenGroupWasEnsured): void {
            $clerkExistedWhenGroupWasEnsured = isset($demo->users->users['demo_clerk']);
        };
        $members = new FakeGroupAdderStore();
        $members->source = $demo->users;
        $demo->rig->wire->with(new DemoAccessGrant(new FakeEnvReader(['SEED_DEMO' => '1']), $group, $members, $members));

        $demo->rig->provisioner()->run();

        $this->assertFalse($clerkExistedWhenGroupWasEnsured, 'the group is ensured before the users are seeded');
        $this->assertSame(['demo_clerk', 'demo_doctor', 'demo_billing'], $demo->users->created());
        $this->assertSame(
            [['op' => 'addGroups', 'username' => 'demo_clerk', 'titles' => [self::GROUP]]],
            $members->writes,
            'members are repaired after the users exist: the freshly created clerk is found as a marked demo user'
        );
    }

    #[Test]
    public function withoutTheDependencyTheProvisionerReportsNoAccessStep(): void
    {
        $demo = new DemoRig($this, ['SEED_DEMO' => '1']);

        $report = $demo->rig->provisioner()->run();

        foreach ($report->entries() as $entry) {
            $this->assertStringNotContainsString('access', $entry->name);
        }
        $this->assertSame(['demo_clerk', 'demo_doctor', 'demo_billing'], $demo->users->created());
        $this->assertSame(['demo_clerk', 'demo_doctor', 'demo_billing'], $demo->users->assigned());
    }
}
