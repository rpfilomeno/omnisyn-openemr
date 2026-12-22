<?php

/**
 * Plan omnisyn-saved-sheet-toolbar, criterion 16 (service level): Reset demo removes the remembered panel values of the
 * demo patients through the module row store, inside the reset transaction, by the demo pids. The assumed method name on
 * DemoModuleRowStore is removeEncounterPanels(list<int> $pids): int. The DB-backed counterpart is
 * tests/Tests/Services/Modules/OmniSyn/EncounterPanelDbTest.php.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance;

require_once dirname(__DIR__) . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Mapping\EncounterRefFactory;
use OpenEMR\Modules\OmniSyn\Provision\DemoOverrideCleaner;
use OpenEMR\Modules\OmniSyn\Provision\DemoPatients;
use OpenEMR\Modules\OmniSyn\Provision\DemoResetService;
use OpenEMR\Modules\OmniSyn\Provision\DemoResetStatus;
use OpenEMR\Modules\OmniSyn\Provision\DemoRoleMapMerger;
use OpenEMR\Modules\OmniSyn\Provision\DemoSeeder;
use OpenEMR\Modules\OmniSyn\Provision\DemoUserResetter;
use OpenEMR\Modules\OmniSyn\Provision\DemoUserState;
use OpenEMR\Modules\OmniSyn\Settings\SettingsRules;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakePasswordHasher;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakePatientPurger;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeRestoreStore;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\LoggingGroupStore;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ProvisionRig;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ResetEventLog;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ResetWorld;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class EncounterPanelResetTest extends TestCase
{
    private const OVERRIDE_PASSWORD = 'Other1!pw';

    private ResetEventLog $log;
    private ResetWorld $world;
    private FakePatientPurger $purger;
    private FakeRestoreStore $restore;
    private LoggingGroupStore $groups;
    private FakePasswordHasher $hasher;
    private ProvisionRig $rig;

    protected function setUp(): void
    {
        $this->log = new ResetEventLog();
        $this->world = new ResetWorld($this->log);
        $this->purger = new FakePatientPurger(
            demoPids: [11, 12, 13],
            presentPids: [11, 12, 13],
            encounters: [['pid' => 11, 'encounter' => 501], ['pid' => 12, 'encounter' => 502]],
            purgeCounts: ['patient_data' => 3, 'forms' => 2],
            log: $this->log,
        );
        $this->restore = new FakeRestoreStore();
        $this->restore->log = $this->log;
        $this->groups = new LoggingGroupStore($this->log);
        $this->hasher = new FakePasswordHasher();
        $this->rig = new ProvisionRig($this, ['SEED_DEMO' => '1', 'DEMO_PASSWORD' => self::OVERRIDE_PASSWORD]);
        $this->rig->preloadSalt();
        $this->world->patients = array_combine(DemoPatients::pubpids(), range(11, 10 + count(DemoPatients::all())));
        $this->world->existingCodes = ['1B'];
        $this->restore->states = ['demo_clerk' => DemoUserState::Demo];
    }

    /**
     * The seeder looks a patient up by pubpid: the purge removes them, so the world forgets them then.
     */
    private function service(?string $residencyField = 'residency'): DemoResetService
    {
        $titles = static fn (): array => ['Front Office', 'Physicians', 'Accounting', 'Clinicians', 'Administrators'];
        $world = $this->world;
        $purger = $this->purger;
        // After the purge the seeded patients are gone from the world.
        $purger->log = $this->log;
        $overrides = new DemoOverrideCleaner($this->rig->repository, $purger);
        return new DemoResetService(
            $world,
            $world,
            new class ($purger, $world) implements \OpenEMR\Modules\OmniSyn\Provision\DemoPatientPurger {
                public function __construct(private readonly FakePatientPurger $inner, private readonly ResetWorld $world)
                {
                }

                public function demoPatientPids(): array
                {
                    return $this->inner->demoPatientPids();
                }

                public function hasPubpidConflict(): bool
                {
                    return $this->inner->hasPubpidConflict();
                }

                public function hasUnsupportedForms(array $pids): bool
                {
                    return $this->inner->hasUnsupportedForms($pids);
                }

                public function encounters(array $pids): array
                {
                    return $this->inner->encounters($pids);
                }

                public function pidsPresent(array $pids): array
                {
                    return $this->inner->pidsPresent($pids);
                }

                public function purge(array $pids): array
                {
                    $counts = $this->inner->purge($pids);
                    $this->world->patients = [];
                    return $counts;
                }
            },
            $world,
            $overrides,
            new DemoSeeder($world, $world, $this->rig->repository, new SettingsRules(), $this->rig->clock),
            $world,
            $world,
            new EncounterRefFactory('salt-for-tests', 'default'),
            new DemoUserResetter($this->restore, $this->groups, $this->hasher, $this->rig->env, $titles),
            new DemoRoleMapMerger($this->rig->env, $this->rig->store, $this->rig->repository, $titles),
            $world,
            $this->rig->logger,
            $residencyField,
        );
    }

    #[Test]
    public function theResetRemovesThePanelRowsOfTheDemoPidsInsideTheTransactionBeforeTheDemoIsSeededAgain(): void
    {
        $outcome = $this->service()->reset('admin');

        $this->assertSame(DemoResetStatus::Done, $outcome->status);
        $this->assertSame([[11, 12, 13]], $this->world->panelPids, 'called once, with exactly the demo patient ids');
        $order = ['tx.begin', 'purger.purge', 'panels.remove', 'patients.create:SYN-P01', 'tx.commit'];
        $previous = -1;
        foreach ($order as $event) {
            $index = $this->log->indexOf($event);
            $this->assertNotNull($index, $event . ' never happened: ' . implode(',', $this->log->events));
            $this->assertGreaterThan($previous, $index, $event . ' is out of order');
            $previous = $index;
        }
        $this->assertSame(1, $this->log->count('panels.remove'));
    }

    #[Test]
    public function aRefusedResetRemovesNoPanelRows(): void
    {
        $this->world->lockFree = false;

        $outcome = $this->service()->reset('admin');

        $this->assertSame(DemoResetStatus::AlreadyRunning, $outcome->status);
        $this->assertSame([], $this->world->panelPids);
        $this->assertSame(0, $this->log->count('panels.remove'));
    }

    #[Test]
    public function aRollbackStillHappensWhenTheDemoCannotBeCreatedAgain(): void
    {
        $this->world->failCreateFor = DemoPatients::pubpids()[0];

        $this->service()->reset('admin');

        $this->assertSame(1, $this->log->count('tx.rollback'));
        $this->assertSame(0, $this->log->count('tx.commit'));
        $this->assertGreaterThan((int) $this->log->indexOf('tx.begin'), (int) $this->log->indexOf('panels.remove'), 'the removal ran inside the transaction, which was then rolled back');
    }
}
