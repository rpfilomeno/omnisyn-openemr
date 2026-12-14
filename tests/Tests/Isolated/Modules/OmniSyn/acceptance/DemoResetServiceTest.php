<?php

/**
 * Plan omnisyn-reset-demo-button, criteria 5 to 10: the reset service order, refusals, secrecy, audit and rollback.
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
use OpenEMR\Modules\OmniSyn\Provision\DemoResetRefusal;
use OpenEMR\Modules\OmniSyn\Provision\DemoResetService;
use OpenEMR\Modules\OmniSyn\Provision\DemoResetStatus;
use OpenEMR\Modules\OmniSyn\Provision\DemoRoleMapMerger;
use OpenEMR\Modules\OmniSyn\Provision\DemoSeeder;
use OpenEMR\Modules\OmniSyn\Provision\DemoUserResetter;
use OpenEMR\Modules\OmniSyn\Provision\DemoUsers;
use OpenEMR\Modules\OmniSyn\Provision\DemoUserState;
use OpenEMR\Modules\OmniSyn\Settings\SettingsRepository;
use OpenEMR\Modules\OmniSyn\Settings\SettingsRules;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakePasswordHasher;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakePatientPurger;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeRestoreStore;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\LoggingGroupStore;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ProvisionRig;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ResetEventLog;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ResetWorld;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class DemoResetServiceTest extends TestCase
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

    /**
     * @return array<string, string>
     */
    private static function decodeMap(?string $json): array
    {
        $decoded = json_decode($json ?? '', true, 512, JSON_THROW_ON_ERROR);
        $out = [];
        if (is_array($decoded)) {
            foreach ($decoded as $key => $value) {
                if (is_string($value)) {
                    $out[(string) $key] = $value;
                }
            }
        }
        return $out;
    }

    /**
     * @return array<int, string>
     */
    private function overrides(): array
    {
        return $this->rig->repository->load()->patientTokenOverrides;
    }

    #[Test]
    public function aSuccessfulResetRunsInTheDocumentedOrderAndAuditsExactlyOnce(): void
    {
        $this->restore->states = ['demo_clerk' => DemoUserState::Demo];

        $outcome = $this->service()->reset('admin');

        $this->assertSame(DemoResetStatus::Done, $outcome->status);
        $order = ['lock.acquired', 'tx.begin', 'purger.purge', 'module.removeOutbox', 'module.removeSync', 'patients.create:SYN-P01', 'users.restore:demo_clerk', 'tx.commit', 'acl:demo_clerk', 'audit', 'lock.release'];
        $previous = -1;
        foreach ($order as $event) {
            $index = $this->log->indexOf($event);
            $this->assertNotNull($index, $event . ' never happened: ' . implode(',', $this->log->events));
            $this->assertGreaterThan($previous, $index, $event . ' is out of order');
            $previous = $index;
        }
        $reads = array_slice($this->log->events, 0, (int) $this->log->indexOf('tx.begin'));
        $this->assertNotContains('purger.purge', $reads, 'the preconditions run before anything is written');
        $this->assertSame(1, $this->log->count('audit'));
        $this->assertSame(1, $this->log->count('tx.commit'));
        $this->assertSame(1, $this->log->count('lock.release'));
    }

    #[Test]
    public function theResultCountsComeFromTheCatalogueAndTheStores(): void
    {
        $this->world->outboxRemoved = 4;
        $this->world->syncRemoved = 2;
        $this->restore->states = ['demo_clerk' => DemoUserState::Demo, 'demo_doctor' => DemoUserState::Foreign];

        $result = $this->service()->reset('admin')->result;

        $this->assertNotNull($result);
        $this->assertSame(3, $result->patientsDeleted);
        $this->assertSame(['patient_data' => 3, 'forms' => 2], $result->deletedByTable);
        $this->assertSame(count(DemoPatients::all()), $result->patientsCreated);
        $this->assertSame(count(DemoPatients::CODES) - 1, $result->codesAdded, 'one code existed');
        $this->assertSame(4, $result->outboxRemoved);
        $this->assertSame(2, $result->syncRemoved);
        $this->assertSame(1, $result->usersCreated, 'demo_billing is absent');
        $this->assertSame(1, $result->usersReset);
        $this->assertSame(1, $result->usersSkipped);
        $this->assertSame(0, $result->groupsFailed);
        $this->assertSame(DemoPatients::pubpids(), array_keys($this->world->patients));
    }

    #[Test]
    public function theOutboxRowsAreRemovedByTheRecomputedEncounterRefsOfTheDeletedPairs(): void
    {
        $this->service()->reset('admin');

        $factory = new EncounterRefFactory('salt-for-tests', 'default');
        $this->assertSame([[$factory->forEncounter(11, 501), $factory->forEncounter(12, 502)]], $this->world->outboxRefs);
        $this->assertSame([[11, 12, 13]], $this->world->syncPids);
    }

    #[Test]
    public function reseedingGivesEveryNewPatientItsTokenAndLeavesNoStaleOverride(): void
    {
        $this->rig->seed(SettingsRepository::KEY_TOKEN_OVERRIDES, (string) json_encode([
            11 => 'SYN-P01',
            12 => 'SYN-P03',
            13 => 'SYN-P06',
            14 => 'SYN-P07',
            900 => 'ABC-1',
        ]));
        $this->purger->presentPids = [11, 12, 13, 900];

        $this->service()->reset('admin');

        $expected = [900 => 'ABC-1'];
        foreach (DemoPatients::pubpids() as $pubpid) {
            $expected[$this->world->patients[$pubpid]] = $pubpid;
        }
        $actual = $this->overrides();
        ksort($expected);
        ksort($actual);
        $this->assertSame($expected, $actual);
        foreach ([11, 12, 13, 14] as $stale) {
            $this->assertArrayNotHasKey($stale, $actual, 'old pid ' . $stale);
        }
    }

    /**
     * @return array<string, array{string|null, string, DemoResetRefusal}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function refusalProvider(): array
    {
        return [
            'no residency field' => [null, 'none', DemoResetRefusal::ResidencyFieldUnavailable],
            'reserved column' => ['pid', 'none', DemoResetRefusal::ResidencyFieldUnavailable],
            'reserved column upper case' => ['FNAME', 'none', DemoResetRefusal::ResidencyFieldUnavailable],
            'column missing' => ['residency', 'column', DemoResetRefusal::ResidencyFieldUnavailable],
            'no cpt4 type' => ['residency', 'type', DemoResetRefusal::NoCodeType],
            'pubpid conflict' => ['residency', 'conflict', DemoResetRefusal::PubpidConflict],
            'special case form' => ['residency', 'forms', DemoResetRefusal::UnsupportedForm],
        ];
    }

    #[Test]
    #[DataProvider('refusalProvider')]
    public function eachPreconditionRefusesWithItsOwnReasonAndWritesNothing(?string $field, string $break, DemoResetRefusal $reason): void
    {
        match ($break) {
            'column' => $this->world->hasResidencyColumn = false,
            'type' => $this->world->hasCodeType = false,
            'conflict' => $this->purger->conflict = true,
            'forms' => $this->purger->unsupported = true,
            default => null,
        };
        $this->restore->states = ['demo_clerk' => DemoUserState::Demo];

        $outcome = $this->service($field)->reset('admin');

        $this->assertSame(DemoResetStatus::Refused, $outcome->status);
        $this->assertSame($reason, $outcome->refusal);
        $this->assertNull($outcome->result);
        $this->assertSame([], $this->purger->writes());
        $this->assertSame([], $this->restore->writes);
        $this->assertSame([], $this->world->insertedCodes);
        $this->assertSame([], $this->world->audits);
        $this->assertSame([], $this->groups->assigned);
        $this->assertSame(0, $this->log->count('tx.begin'));
        $this->assertSame(0, $this->log->count('audit'));
        $this->assertSame([], $this->rig->store->calls === [] ? [] : array_filter($this->rig->store->calls, static fn (array $c): bool => $c['key'] === SettingsRepository::KEY_TOKEN_OVERRIDES && $c['op'] !== 'read'));
        $this->assertSame(1, $this->log->count('lock.release'), 'the lock is released after a refusal');
    }

    #[Test]
    public function anUnsupportedFormThatAppearsAfterThePrecheckRefusesInsideTheTransactionAndRollsBack(): void
    {
        $this->purger->unsupportedSequence = [false, true];
        $this->restore->states = ['demo_clerk' => DemoUserState::Demo];

        $outcome = $this->service()->reset('admin');

        $this->assertSame(DemoResetStatus::Refused, $outcome->status);
        $this->assertSame(DemoResetRefusal::UnsupportedForm, $outcome->refusal);
        $this->assertNull($outcome->result);
        $this->assertCount(2, array_filter($this->purger->calls, static fn (array $c): bool => $c[0] === 'hasUnsupportedForms'), 'checked before and inside the transaction');
        $this->assertSame([], $this->purger->writes(), 'purge was never called');
        $this->assertSame([], $this->log->withPrefix('patients.create'), 'nothing was seeded');
        $this->assertSame([], $this->world->insertedCodes);
        $this->assertSame([], $this->restore->writes);
        $this->assertSame(1, $this->log->count('tx.begin'));
        $this->assertSame(1, $this->log->count('tx.rollback'));
        $this->assertSame(0, $this->log->count('tx.commit'));
        $this->assertSame([], $this->log->withPrefix('acl:'));
        $this->assertSame(0, $this->log->count('audit'));
        $this->assertSame(1, $this->log->count('lock.release'));
        $this->assertSame(['demo_clerk' => DemoUserState::Demo], $this->restore->states);
    }

    #[Test]
    public function aBusyLockGivesAlreadyRunningAndNothingElseIsCalled(): void
    {
        $this->world->lockFree = false;

        $outcome = $this->service()->reset('admin');

        $this->assertSame(DemoResetStatus::AlreadyRunning, $outcome->status);
        $this->assertNull($outcome->result);
        $this->assertSame(['lock.busy'], $this->log->events);
        $this->assertSame([], $this->purger->calls, 'no read of the patient tables either');
        $this->assertSame([], $this->restore->writes);
    }

    #[Test]
    public function aFailureWhileSeedingRollsBackAndRunsNoAclAndNoAudit(): void
    {
        $this->world->failCreateFor = DemoPatients::pubpids()[2];

        $outcome = $this->service()->reset('admin');

        $this->assertSame(DemoResetStatus::Failed, $outcome->status);
        $this->assertNull($outcome->result);
        $this->assertSame(1, $this->log->count('tx.rollback'));
        $this->assertSame(0, $this->log->count('tx.commit'));
        $this->assertSame([], $this->log->withPrefix('acl:'));
        $this->assertSame(0, $this->log->count('audit'));
        $this->assertSame([], $this->world->audits);
        $this->assertSame(1, $this->log->count('lock.release'), 'the lock is released after a failure');
    }

    #[Test]
    public function aFailureWhileRestoringUsersRollsBackAndRunsNoAclAndNoAudit(): void
    {
        $this->restore->states = ['demo_doctor' => DemoUserState::Demo];
        $this->restore->failFor = 'demo_doctor';

        $outcome = $this->service()->reset('admin');

        $this->assertSame(DemoResetStatus::Failed, $outcome->status);
        $this->assertSame(1, $this->log->count('tx.rollback'));
        $this->assertSame([], $this->log->withPrefix('acl:'));
        $this->assertSame(0, $this->log->count('audit'));
    }

    #[Test]
    public function aFailureWhilePurgingRollsBackAndNothingIsSeeded(): void
    {
        $this->purger->purgeFailure = new \RuntimeException('boom');

        $outcome = $this->service()->reset('admin');

        $this->assertSame(DemoResetStatus::Failed, $outcome->status);
        $this->assertSame(1, $this->log->count('tx.rollback'));
        $this->assertSame([], $this->log->withPrefix('patients.create'));
        $this->assertSame(0, $this->log->count('audit'));
    }

    #[Test]
    public function aFailureLogsTheExceptionClassAndNeverItsMessage(): void
    {
        $this->world->failCreateFor = DemoPatients::pubpids()[0];

        $this->service()->reset('admin');

        $dump = $this->rig->logger->dump();
        $this->assertStringContainsString('RuntimeException', $dump);
        $this->assertStringNotContainsString('SQLSTATE', $dump);
        $this->assertStringNotContainsString('secret sql', $dump);
    }

    #[Test]
    public function theAuditCommentAndEveryLogContextHoldOnlyTheActorAndCounts(): void
    {
        $this->restore->states = ['demo_clerk' => DemoUserState::Demo];
        $this->groups->failFor = 'demo_clerk';
        $this->world->auditFailure = new \RuntimeException('audit broke');

        $this->service()->reset('admin');

        $recorded = implode("\n", $this->world->audits) . "\n" . $this->rig->logger->dump();
        $this->assertNotSame('', implode('', $this->world->audits));
        $forbidden = [self::OVERRIDE_PASSWORD, FakePasswordHasher::HASH_PREFIX, 'Synthetic', 'SYN-P', '$2y$', 'residency'];
        foreach (DemoPatients::pubpids() as $pubpid) {
            $forbidden[] = $pubpid;
        }
        foreach ($forbidden as $needle) {
            $this->assertStringNotContainsString($needle, $recorded, 'the audit or log text contains ' . $needle);
        }
        $this->assertMatchesRegularExpression('/^admin\|patients_deleted=3 rows_deleted=5 patients_created=' . count(DemoPatients::all()) . ' /', $this->world->audits[0]);
        $this->assertSame([self::OVERRIDE_PASSWORD], $this->hasher->received);
    }

    #[Test]
    public function theDefaultPasswordIsUsedWhenNoOverrideIsSetAndNeverAppearsInTheAuditOrLogs(): void
    {
        $this->rig->setEnv(['SEED_DEMO' => '1']);

        $this->service()->reset('admin');

        $this->assertSame(['demo'], $this->hasher->received);
        $this->assertStringNotContainsString(FakePasswordHasher::HASH_PREFIX, implode("\n", $this->world->audits) . $this->rig->logger->dump());
    }

    #[Test]
    public function aThrowingAuditorKeepsTheOutcomeSuccessfulAndIsLoggedWithTheEventInFull(): void
    {
        $this->restore->states = ['demo_clerk' => DemoUserState::Demo];
        $this->world->auditFailure = new \RuntimeException('audit sql text');

        $outcome = $this->service()->reset('boss');

        $this->assertSame(DemoResetStatus::Done, $outcome->status);
        $this->assertNotNull($outcome->result);
        $this->assertSame(['acl:demo_clerk'], array_slice($this->log->withPrefix('acl:'), 0, 1), 'groups were assigned');
        $this->assertSame(1, $this->log->count('lock.release'));
        $errors = array_values(array_filter($this->rig->logger->records, static fn (array $r): bool => $r['level'] === 'error'));
        $this->assertCount(1, $errors);
        $this->assertSame('demo-reset', $errors[0]['context']['event']);
        $this->assertSame('boss', $errors[0]['context']['actor']);
        $this->assertSame($outcome->result->summary(), $errors[0]['context']['counts']);
        $this->assertStringNotContainsString('audit sql text', $this->rig->logger->dump());
    }

    #[Test]
    public function aFailedGroupAssignmentIsCountedNotRolledBackAndTheAuditStillRuns(): void
    {
        $this->restore->states = ['demo_clerk' => DemoUserState::Demo];
        $this->groups->failFor = 'demo_clerk';

        $outcome = $this->service()->reset('admin');

        $this->assertSame(DemoResetStatus::Done, $outcome->status);
        $this->assertSame(1, $outcome->result?->groupsFailed);
        $this->assertSame(0, $this->log->count('tx.rollback'));
        $this->assertSame(1, $this->log->count('audit'));
        $this->assertArrayHasKey('demo_doctor', $this->groups->assigned, 'the other users still got their groups');
        $this->assertStringContainsString('groups_failed=1', $this->world->audits[0]);
    }

    #[Test]
    public function theRoleMapGetsMissingDemoTitlesAndKeepsWhatAnAdminSet(): void
    {
        $this->rig->seed(SettingsRepository::KEY_ROLE_MAP, '{"Physicians":"CLINIC_CLERK"}');

        $result = $this->service()->reset('admin')->result;

        $this->assertNotNull($result);
        $map = self::decodeMap($this->rig->value(SettingsRepository::KEY_ROLE_MAP));
        $this->assertSame('CLINIC_CLERK', $map['Physicians'] ?? null, 'an entry an admin set is kept');
        $this->assertSame('CLINIC_CLERK', $map['Front Office'] ?? null);
        $this->assertSame('CLINIC_CLERK', $map['Accounting'] ?? null);
        $this->assertSame(2, $result->roleMapAdded);
    }

    #[Test]
    public function aSecondResetOnTheFreshlySeededSetEndsInTheSameCatalogue(): void
    {
        $this->service()->reset('admin');
        $this->purger->demoPids = array_values($this->world->patients);
        $this->purger->presentPids = $this->purger->demoPids;
        $names = array_keys($this->world->patients);

        $second = $this->service()->reset('admin');

        $this->assertSame(DemoResetStatus::Done, $second->status);
        $this->assertSame(count(DemoPatients::all()), $second->result?->patientsDeleted);
        $this->assertSame(count(DemoPatients::all()), $second->result?->patientsCreated);
        $this->assertSame($names, array_keys($this->world->patients));
        $this->assertSame(0, $second->result?->codesAdded, 'codes are not added twice');
        $this->assertCount(count(DemoPatients::all()), $this->overrides());
    }

    #[Test]
    public function aResetWithNoDemoPatientsDeletesNothingAndSeedsAll(): void
    {
        $this->world->patients = [];
        $this->purger->demoPids = [];
        $this->purger->presentPids = [];
        $this->purger->encounters = [];
        $this->purger->purgeCounts = [];

        $result = $this->service()->reset('admin')->result;

        $this->assertNotNull($result);
        $this->assertSame(0, $result->patientsDeleted);
        $this->assertSame(0, $result->rowsDeleted());
        $this->assertSame(count(DemoPatients::all()), $result->patientsCreated);
        $this->assertCount(count(DemoPatients::all()), $this->world->patients);
    }

    #[Test]
    public function allThreeCatalogueUsersAreCreatedWhenNoneExists(): void
    {
        $result = $this->service()->reset('admin')->result;

        $this->assertNotNull($result);
        $this->assertSame(count(DemoUsers::all()), $result->usersCreated);
        $this->assertSame(['acl:demo_clerk', 'acl:demo_doctor', 'acl:demo_billing'], $this->log->withPrefix('acl:'));
        $this->assertSame(['Front Office', DemoUsers::FEE_SHEET_GROUP], $this->groups->assigned['demo_clerk']);
    }

    #[Test]
    public function theModuleRowStoreInterfaceIsTheOnlyPathToTheOutboxAndSyncTables(): void
    {
        $this->service()->reset('admin');
        $this->assertSame(['module.removeOutbox', 'module.removeSync'], $this->log->withPrefix('module.'));
        $this->assertSame(1, $this->log->count('module.removeOutbox'));
        $this->assertSame(1, $this->log->count('module.removeSync'));
    }
}
