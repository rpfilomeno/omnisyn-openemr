<?php

/**
 * Plan omnisyn-reset-demo-button, criteria 14, 15 and 8: the user resetter only writes marked demo users and never leaks the hash input.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance;

require_once dirname(__DIR__) . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Provision\DemoUserResetter;
use OpenEMR\Modules\OmniSyn\Provision\DemoUsers;
use OpenEMR\Modules\OmniSyn\Provision\DemoUserState;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeDemoUserStore;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeEnvReader;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakePasswordHasher;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeRestoreStore;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class DemoUserResetterTest extends TestCase
{
    private FakeRestoreStore $store;
    private FakeDemoUserStore $groups;
    private FakePasswordHasher $hasher;

    protected function setUp(): void
    {
        $this->store = new FakeRestoreStore();
        $this->groups = new FakeDemoUserStore();
        $this->hasher = new FakePasswordHasher();
    }

    /**
     * @param array<string, string> $env
     */
    private function resetter(array $env = []): DemoUserResetter
    {
        return new DemoUserResetter(
            $this->store,
            $this->groups,
            $this->hasher,
            new FakeEnvReader($env),
            static fn (): array => ['Front Office', 'Physicians', 'Accounting', 'Clinicians', 'Administrators'],
        );
    }

    #[Test]
    public function absentUsersAreInsertedMarkedUsersAreRestoredAndForeignUsersAreNeverWritten(): void
    {
        $this->store->states = [
            'demo_clerk' => DemoUserState::Foreign,
            'demo_doctor' => DemoUserState::Demo,
        ];

        $result = $this->resetter()->restoreRows();

        $this->assertSame(1, $result->created, 'demo_billing is absent');
        $this->assertSame(1, $result->reset, 'demo_doctor carries the marker');
        $this->assertSame(1, $result->skipped, 'demo_clerk is foreign');
        $this->assertSame(['demo_doctor', 'demo_billing'], $this->store->written());
        $this->assertNotContains('demo_clerk', $this->store->written());
        $this->assertSame(['demo_doctor', 'demo_billing'], array_map(static fn ($u): string => $u->username, $result->needGroups));
        foreach ($this->store->writes as $write) {
            $this->assertSame(DemoUsers::LABEL, $write['label']);
        }
    }

    #[Test]
    public function aStateOfEveryUserIsAskedForAndOnlyTheCatalogueNamesAreTouched(): void
    {
        $this->store->states = array_fill_keys(['demo_clerk', 'demo_doctor', 'demo_billing'], DemoUserState::Demo);
        $this->store->states['realdoc'] = DemoUserState::Demo;

        $result = $this->resetter()->restoreRows();

        $this->assertSame(3, $result->reset);
        $this->assertSame(0, $result->created);
        $this->assertSame(['demo_clerk', 'demo_doctor', 'demo_billing'], $this->store->written());
    }

    #[Test]
    public function theDefaultPasswordIsHashedOnceAndTheSameHashGoesToEveryUser(): void
    {
        $this->resetter()->restoreRows();

        $this->assertSame(['demo'], $this->hasher->received);
        $hashes = array_unique(array_map(static fn (array $w): string => $w['hash'], $this->store->writes));
        $this->assertSame([FakePasswordHasher::HASH_PREFIX . sha1('fake-salt' . 'demo')], array_values($hashes));
    }

    #[Test]
    public function anOverridePasswordIsUsedAsGiven(): void
    {
        $this->resetter(['DEMO_PASSWORD' => 'Other1!pw'])->restoreRows();

        $this->assertSame(['Other1!pw'], $this->hasher->received);
    }

    #[Test]
    public function theResultCarriesNoPasswordOrHash(): void
    {
        $result = $this->resetter(['DEMO_PASSWORD' => 'Other1!pw'])->restoreRows();

        $dump = print_r($result, true);
        $this->assertStringNotContainsString('Other1!pw', $dump);
        $this->assertStringNotContainsString(FakePasswordHasher::HASH_PREFIX, $dump);
    }

    #[Test]
    public function withNoDefaultFacilityNothingIsWrittenAndEveryUserIsSkipped(): void
    {
        $this->store->facility = null;

        $result = $this->resetter()->restoreRows();

        $this->assertSame([], $this->store->writes);
        $this->assertSame(3, $result->skipped);
        $this->assertSame([], $result->needGroups);
    }

    #[Test]
    public function aFailingWritePropagatesSoTheTransactionRollsBack(): void
    {
        $this->store->failFor = 'demo_doctor';

        $this->expectException(\RuntimeException::class);
        $this->resetter()->restoreRows();
    }

    #[Test]
    public function groupsAreAssignedToEveryNeedingUserAndAFailureIsCountedWithoutStoppingTheRest(): void
    {
        $this->store->states = array_fill_keys(['demo_clerk', 'demo_doctor', 'demo_billing'], DemoUserState::Demo);
        $this->groups->failAssignFor = 'demo_clerk';
        $resetter = $this->resetter();
        $restored = $resetter->restoreRows();

        $failed = $resetter->assignGroups($restored);

        $this->assertSame(1, $failed);
        $this->assertSame(['demo_doctor', 'demo_billing'], $this->groups->assigned());
        $this->assertSame(['Physicians'], $this->groups->users['demo_doctor']['groups']);
        $this->assertSame(['Accounting', DemoUsers::FEE_SHEET_GROUP], $this->groups->users['demo_billing']['groups']);
    }

    #[Test]
    public function aForeignUserGetsNoGroupAssignment(): void
    {
        $this->store->states = ['demo_clerk' => DemoUserState::Foreign];
        $resetter = $this->resetter();

        $resetter->assignGroups($resetter->restoreRows());

        $this->assertNotContains('demo_clerk', $this->groups->assigned());
    }
}
