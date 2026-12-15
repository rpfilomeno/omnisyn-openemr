<?php

/**
 * Reset demo with the code lists: it re-runs the same seeding step, never deletes or changes a code row, and
 * "Demo codes added" counts every code row the seed added.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance;

require_once dirname(__DIR__) . '/Support/autoload.php';
require_once dirname(__DIR__) . '/Provision/Catalogue/MemoryCodeStore.php';
require_once dirname(__DIR__) . '/Provision/Catalogue/MemoryCatalogueExtras.php';

use OpenEMR\Modules\OmniSyn\Mapping\EncounterRefFactory;
use OpenEMR\Modules\OmniSyn\Provision\Catalogue\CatalogueDataset;
use OpenEMR\Modules\OmniSyn\Provision\Catalogue\CodeEntry;
use OpenEMR\Modules\OmniSyn\Provision\Catalogue\CodeLists;
use OpenEMR\Modules\OmniSyn\Provision\DemoOverrideCleaner;
use OpenEMR\Modules\OmniSyn\Provision\DemoPatients;
use OpenEMR\Modules\OmniSyn\Provision\DemoResetService;
use OpenEMR\Modules\OmniSyn\Provision\DemoResetStatus;
use OpenEMR\Modules\OmniSyn\Provision\DemoRoleMapMerger;
use OpenEMR\Modules\OmniSyn\Provision\DemoSeeder;
use OpenEMR\Modules\OmniSyn\Provision\DemoUserResetter;
use OpenEMR\Modules\OmniSyn\Provision\ImmediateTransaction;
use OpenEMR\Modules\OmniSyn\Settings\SettingsRules;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Provision\Catalogue\MemoryCatalogueExtras;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Provision\Catalogue\MemoryCodeStore;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\CountingCodeStore;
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
final class CodeListResetAcceptanceTest extends TestCase
{
    private ResetEventLog $log;
    private ResetWorld $world;
    private FakePatientPurger $purger;
    private FakeRestoreStore $restore;
    private LoggingGroupStore $groups;
    private FakePasswordHasher $hasher;
    private ProvisionRig $rig;
    private MemoryCodeStore $memory;
    private CountingCodeStore $codes;
    private MemoryCatalogueExtras $extras;

    protected function setUp(): void
    {
        $this->log = new ResetEventLog();
        $this->world = new ResetWorld($this->log);
        $this->purger = new FakePatientPurger(
            demoPids: [11, 12, 13],
            presentPids: [11, 12, 13],
            encounters: [['pid' => 11, 'encounter' => 501]],
            purgeCounts: ['patient_data' => 3],
            log: $this->log,
        );
        $this->restore = new FakeRestoreStore();
        $this->restore->log = $this->log;
        $this->groups = new LoggingGroupStore($this->log);
        $this->hasher = new FakePasswordHasher();
        $this->rig = new ProvisionRig($this, ['SEED_DEMO' => '1', 'DEMO_PASSWORD' => 'Other1!pw']);
        $this->rig->preloadSalt();
        $this->world->patients = array_combine(DemoPatients::pubpids(), range(11, 10 + count(DemoPatients::all())));
        $this->memory = new MemoryCodeStore(['CPT4' => 1, 'HCPCS' => 2, 'ICD10' => 3]);
        $this->codes = new CountingCodeStore($this->memory);
        $this->extras = new MemoryCatalogueExtras();
    }

    private function service(bool $withLists = true): DemoResetService
    {
        $titles = static fn (): array => ['Front Office', 'Physicians', 'Accounting', 'Clinicians', 'Administrators'];
        $world = $this->world;
        $purger = $this->purger;
        $overrides = new DemoOverrideCleaner($this->rig->repository, $purger);
        $dataset = new CatalogueDataset(dirname(__DIR__, 6) . '/interface/modules/custom_modules/oe-module-omnisyn/data/catalogue');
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
            new DemoSeeder(
                $this->codes,
                $world,
                $this->rig->repository,
                new SettingsRules(),
                $this->rig->clock,
                $withLists ? new CodeLists($dataset, $this->extras) : null,
                new ImmediateTransaction(),
            ),
            $world,
            $world,
            new EncounterRefFactory('salt-for-tests', 'default'),
            new DemoUserResetter($this->restore, $this->groups, $this->hasher, $this->rig->env, $titles),
            new DemoRoleMapMerger($this->rig->env, $this->rig->store, $this->rig->repository, $titles),
            $world,
            $this->rig->logger,
            'residency',
        );
    }

    private function codesAdded(?\OpenEMR\Modules\OmniSyn\Provision\DemoResetOutcome $outcome): int
    {
        $this->assertNotNull($outcome);
        $this->assertSame(DemoResetStatus::Done, $outcome->status);
        $this->assertNotNull($outcome->result);
        return $outcome->result->codesAdded;
    }

    /**
     * What the code tables hold, as comparable text.
     */
    private function snapshot(): string
    {
        $codes = array_map(
            static fn(array $rows): array => array_map(static fn(CodeEntry $entry): array => [$entry->code, $entry->text, $entry->shortText, $entry->fee, $entry->superbill], $rows),
            $this->memory->codes,
        );
        return serialize([$codes, $this->extras->prices, $this->extras->diagnoses, $this->extras->superbill]);
    }

    #[Test]
    public function aResetOnASiteWithoutTheListsAddsThemAndCountsEveryCodeRow(): void
    {
        $outcome = $this->service()->reset('admin');

        $this->assertSame(11 + 2120 + 23, $this->codesAdded($outcome));
        $this->assertCount(11 + 2120, $this->memory->codes[1]);
        $this->assertCount(23, $this->memory->codes[2]);
        $this->assertCount(50, $this->extras->diagnoses);
        $this->assertCount(41, $this->extras->prices);
        $this->assertSame(1, $this->log->count('tx.begin'), 'the code step runs inside the reset transaction, not in one of its own');
        $this->assertSame(1, $this->log->count('tx.commit'));
    }

    #[Test]
    public function aSecondResetInsertsNothingDeletesNothingAndAddsZero(): void
    {
        $this->service()->reset('admin');
        $before = $this->snapshot();
        $inserts = $this->codes->inserts;
        $this->world->patients = array_combine(DemoPatients::pubpids(), range(21, 20 + count(DemoPatients::all())));

        $second = $this->service()->reset('admin');

        $this->assertSame(0, $this->codesAdded($second));
        $this->assertSame($inserts, $this->codes->inserts, 'no code insert in the second reset');
        $this->assertSame($before, $this->snapshot(), 'no code, price, diagnosis or category row changed');
    }

    #[Test]
    public function aCatalogueCodeDeletedByHandIsRestoredAndCounted(): void
    {
        $this->service()->reset('admin');
        unset($this->memory->codes[1]['sa701b'], $this->memory->codes[2]['os-wi-cons']);
        $this->world->patients = array_combine(DemoPatients::pubpids(), range(21, 20 + count(DemoPatients::all())));

        $outcome = $this->service()->reset('admin');

        $this->assertSame(2, $this->codesAdded($outcome));
        $this->assertArrayHasKey('sa701b', $this->memory->codes[1]);
        $this->assertArrayHasKey('os-wi-cons', $this->memory->codes[2]);
        $this->assertCount(11 + 2120, $this->memory->codes[1]);
        $this->assertCount(23, $this->memory->codes[2]);
    }

    #[Test]
    public function aRowTheAdminEditedSurvivesTheResetUnchanged(): void
    {
        $this->service()->reset('admin');
        $this->memory->codes[1]['osd-2b-polyp'] = new CodeEntry('CPT4', 'OSD-2B-POLYP', 'Admin text', 'mine', '1.23', 'x');
        $this->memory->codes[1]['1b'] = new CodeEntry('CPT4', '1B', 'Mine', '', null, '');
        $this->extras->superbill['omn_tosp'] = new \OpenEMR\Modules\OmniSyn\Provision\Catalogue\CatalogueSuperbill('omn_tosp', 'Mine', 5);
        $this->world->patients = array_combine(DemoPatients::pubpids(), range(21, 20 + count(DemoPatients::all())));

        $this->service()->reset('admin');

        $this->assertSame('Admin text', $this->memory->codes[1]['osd-2b-polyp']->text);
        $this->assertSame('1.23', $this->memory->codes[1]['osd-2b-polyp']->fee);
        $this->assertSame('Mine', $this->memory->codes[1]['1b']->text);
        $this->assertSame('Mine', $this->extras->superbill['omn_tosp']->title);
    }

    #[Test]
    public function withoutTheListsCodesAddedIsTheElevenBandCodesMinusThosePresent(): void
    {
        $this->memory->codes[1] = [
            '1b' => new CodeEntry('CPT4', '1B', 'x', '', null, ''),
            'msp' => new CodeEntry('CPT4', 'MSP', 'x', '', null, ''),
        ];

        $outcome = $this->service(false)->reset('admin');

        $this->assertSame(9, $this->codesAdded($outcome));
        $this->assertCount(11, $this->memory->existingCodes(1));
        $this->assertArrayNotHasKey(2, $this->memory->codes);
    }

    #[Test]
    public function aFailureInTheCodeStepRollsTheWholeResetBackAndWritesNoAuditEvent(): void
    {
        $this->extras->failOnDiagnosis = true;

        $outcome = $this->service()->reset('admin');

        $this->assertSame(DemoResetStatus::Failed, $outcome->status);
        $this->assertSame(1, $this->log->count('tx.rollback'));
        $this->assertSame(0, $this->log->count('tx.commit'));
        $this->assertSame(0, $this->log->count('audit'));
        $this->assertSame([], $this->world->audits);
    }

    #[Test]
    public function theResetPurgesNothingInTheCodeTablesAndCountsTheirRowsIntoTheAuditLine(): void
    {
        $this->service()->reset('admin');

        $this->assertCount(1, $this->world->auditResults);
        $this->assertSame(2154, $this->world->auditResults[0]->codesAdded);
        $this->assertStringContainsString('codes_added=2154', $this->world->audits[0]);
    }
}
