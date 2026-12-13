<?php

/**
 * Plan omnisyn-reset-demo-button, criteria 11 to 13, 17 to 19 and 21: the patient side of the reset against a real
 * database. Every table the tests touch is backed up and restored.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\OmniSyn;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use OpenEMR\BC\DatabaseConnectionOptions;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Modules\OmniSyn\Provision\DemoPatientPurger;
use OpenEMR\Modules\OmniSyn\Provision\DemoPatients;
use OpenEMR\Modules\OmniSyn\Provision\DemoPatientStore;
use OpenEMR\Modules\OmniSyn\Provision\DemoResetRefusal;
use OpenEMR\Modules\OmniSyn\Provision\DemoResetStatus;
use OpenEMR\Modules\OmniSyn\Provision\Outcome;
use OpenEMR\Modules\OmniSyn\Provision\QueryUtilsResetLock;
use OpenEMR\Modules\OmniSyn\Provision\Step;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

#[Group('omnisyn')]
#[Group('omnisyn-db')]
#[Group('omnisyn-acceptance')]
final class DemoResetPatientsDbTest extends DemoResetDbTestCase
{
    /**
     * @return array<string, int> pubpid => pid
     */
    private function seededDemo(): array
    {
        $this->provisionDemo();
        $demo = self::demoPidsByPubpid();
        $this->assertSame(DemoPatients::pubpids(), array_keys($demo), 'the provisioning run created the catalogue patients');
        return $demo;
    }

    /**
     * @return array<int|string, mixed>
     */
    private static function overrides(): array
    {
        $decoded = json_decode((string) self::setting('patient_token_overrides'), true);
        return is_array($decoded) ? $decoded : [];
    }

    // ---- 11 ------------------------------------------------------------------------------------------------

    #[Test]
    public function aResetRemovesEverythingKeyedToTheOldDemoPatientsAndRestoresTheCatalogue(): void
    {
        $old = $this->seededDemo();
        $oldPid = $old['SYN-P01'];
        $file = $this->tempFile();
        $encounter = $this->addChartRows($oldPid, $file);
        $ref = $this->encounterRef($oldPid, $encounter);
        $this->addOutboxRow($ref, 'reset-test-demo');
        $this->addOutboxRow($this->encounterRef(999999, 1), 'reset-test-other');
        $this->addSyncRow($oldPid);
        $documentId = self::asInt(QueryUtils::fetchSingleValue('SELECT id FROM documents WHERE foreign_id = ?', 'id', [$oldPid]));
        // Core hands out MAX(pid) + 1, so the re-seed may reuse the pids: what was removed is found by its own keys.
        $oldIds = array_map(self::asInt(...), QueryUtils::fetchTableColumn('SELECT id FROM patient_data WHERE pid IN (' . implode(', ', array_map(strval(...), $old)) . ')', 'id'));
        $oldUuids = QueryUtils::fetchTableColumn('SELECT uuid FROM patient_data WHERE pid IN (' . implode(', ', array_map(strval(...), $old)) . ')', 'uuid');
        $this->assertCount(count($old), $oldIds);
        $planted = [];
        foreach (['form_encounter', 'forms', 'billing', 'pnotes', 'history_data', 'insurance_data', 'lists'] as $table) {
            $planted[$table] = array_map(self::asInt(...), QueryUtils::fetchTableColumn('SELECT id FROM `' . $table . '` WHERE pid = ?', 'id', [$oldPid]));
            $this->assertNotSame([], $planted[$table], 'the fixture planted a ' . $table . ' row');
        }
        $beforeCodes = self::asInt(QueryUtils::fetchSingleValue("SELECT COUNT(*) AS n FROM codes WHERE code IN ('1B', '2B')", 'n'));

        $outcome = $this->resetDemo();

        $this->assertSame(DemoResetStatus::Done, $outcome->status);
        $result = $outcome->result;
        $this->assertNotNull($result);
        $this->assertSame(count(DemoPatients::all()), $result->patientsDeleted);
        $this->assertSame(count(DemoPatients::all()), $result->patientsCreated);
        $this->assertSame(1, $result->outboxRemoved, 'only the row of the demo encounter');
        $this->assertSame(1, $result->syncRemoved);
        $this->assertSame(count(DemoPatients::all()), $result->overridesRemoved);
        $this->assertSame(0, $result->groupsFailed);
        $this->assertSame(1, $result->deletedByTable['form_encounter'] ?? null);
        $this->assertSame(1, $result->deletedByTable['billing'] ?? null);
        $this->assertSame(1, $result->deletedByTable['pnotes'] ?? null);
        $this->assertSame(1, $result->deletedByTable['documents'] ?? null);
        $this->assertSame(count(DemoPatients::all()), $result->deletedByTable['patient_data'] ?? null);
        $this->assertGreaterThanOrEqual($beforeCodes, self::asInt(QueryUtils::fetchSingleValue("SELECT COUNT(*) AS n FROM codes WHERE code IN ('1B', '2B')", 'n')), 'codes are never deleted');

        foreach ($planted as $table => $ids) {
            $this->assertSame(0, self::asInt(QueryUtils::fetchSingleValue('SELECT COUNT(*) AS n FROM `' . $table . '` WHERE id IN (' . implode(', ', $ids) . ')', 'n')), $table . ' still has a planted row');
        }
        $this->assertSame(0, self::asInt(QueryUtils::fetchSingleValue('SELECT COUNT(*) AS n FROM patient_data WHERE id IN (' . implode(', ', $oldIds) . ')', 'n')), 'the old patient rows are gone by their own ids');
        foreach ($oldUuids as $uuid) {
            $this->assertSame(0, self::asInt(QueryUtils::fetchSingleValue('SELECT COUNT(*) AS n FROM patient_data WHERE uuid = ?', 'n', [$uuid])), 'an old patient uuid is never reused');
        }
        $this->assertSame(0, self::asInt(QueryUtils::fetchSingleValue("SELECT COUNT(*) AS n FROM omnisyn_patient_sync WHERE patient_token = 'tok' AND attrs_hash = 'hash'", 'n')), 'the planted sync row is gone');
        $this->assertSame(0, self::asInt(QueryUtils::fetchSingleValue('SELECT COUNT(*) AS n FROM omnisyn_outbox WHERE encounter_ref = ?', 'n', [$ref])), 'the outbox row of the demo encounter is gone');
        $this->assertSame(1, self::asInt(QueryUtils::fetchSingleValue('SELECT COUNT(*) AS n FROM omnisyn_outbox WHERE idempotency_key = ?', 'n', ['reset-test-other'])), 'an unrelated outbox row stays');
        $this->assertSame(1, self::asInt(QueryUtils::fetchSingleValue('SELECT deleted FROM documents WHERE id = ?', 'deleted', [$documentId])), 'the document is flagged deleted, not removed');
        $this->assertFileExists($file, 'the document file on disk is untouched');
        $this->assertSame(0, self::asInt(QueryUtils::fetchSingleValue('SELECT COUNT(*) AS n FROM categories_to_documents WHERE document_id = ?', 'n', [$documentId])));

        $new = self::demoPidsByPubpid();
        $this->assertSame(DemoPatients::pubpids(), array_keys($new));
        foreach (DemoPatients::all() as $patient) {
            $row = self::fetchRows('SELECT pid, fname, lname FROM patient_data WHERE pubpid = ?', [$patient->pubpid]);
            $this->assertCount(1, $row, $patient->pubpid);
            $this->assertSame($patient->firstName, $row[0]['fname']);
            $this->assertSame($patient->lastName, $row[0]['lname']);
        }
        $expected = [];
        foreach ($new as $pubpid => $pid) {
            $expected[$pid] = $pubpid;
        }
        $overrides = [];
        foreach (self::overrides() as $pid => $token) {
            $overrides[(int) $pid] = $token;
        }
        ksort($expected);
        ksort($overrides);
        $this->assertSame($expected, $overrides, 'every current demo pid has its token, and nothing else is mapped');
    }

    // ---- 12 ------------------------------------------------------------------------------------------------

    #[Test]
    public function aRealPatientWithACollidingNameOrASimilarPubpidIsUntouched(): void
    {
        $this->seededDemo();
        $realA = $this->createPatient('REAL-1', 'Synthetic', 'P01');
        $realB = $this->createPatient('X-100', 'Demo', 'Clerk');
        $realC = $this->createPatient('SYN-P011', 'Synthetic', 'P01');
        $pids = [$realA, $realB, $realC];
        $encounter = $this->addChartRows($realA, $this->tempFile());
        $this->addChartRows($realB);
        $this->addOutboxRow($this->encounterRef($realA, $encounter), 'real-patient-outbox');
        $this->addSyncRow($realA);
        $before = self::patientRows($pids);
        $this->assertNotSame([], array_filter($before, static fn (string $text): bool => $text !== ''), 'the fixture has rows to compare');

        $outcome = $this->resetDemo();

        $this->assertSame(DemoResetStatus::Done, $outcome->status, 'SYN-P011 is not a catalogue pubpid, so it is no conflict');
        $this->assertSame($before, self::patientRows($pids), 'every row of the real patients is byte for byte the same');
        $this->assertSame(1, self::asInt(QueryUtils::fetchSingleValue('SELECT COUNT(*) AS n FROM omnisyn_outbox WHERE idempotency_key = ?', 'n', ['real-patient-outbox'])));
        $this->assertSame(1, self::asInt(QueryUtils::fetchSingleValue('SELECT COUNT(*) AS n FROM omnisyn_patient_sync WHERE pid = ?', 'n', [$realA])));
    }

    #[Test]
    public function patientsParkedUnderAnotherPubpidWithADemoNameAreNotDemoPatients(): void
    {
        $this->seededDemo();
        $held = $this->createPatient('hold-SYN-P01', 'Synthetic', 'P01');
        $before = self::patientRows([$held]);

        $outcome = $this->resetDemo();

        $this->assertSame(DemoResetStatus::Done, $outcome->status);
        $this->assertSame($before, self::patientRows([$held]));
    }

    // ---- 13 ------------------------------------------------------------------------------------------------

    #[Test]
    public function aRecordThatHoldsADemoPubpidUnderAnotherNameMakesTheResetRefuseAndChangeNothing(): void
    {
        $demo = $this->seededDemo();
        QueryUtils::sqlStatementThrowException("UPDATE patient_data SET fname = 'Someone', lname = 'Else' WHERE pid = ?", [$demo['SYN-P01']]);
        $this->addChartRows($demo['SYN-P03']);
        $before = self::snapshot();

        $outcome = $this->resetDemo();

        $this->assertSame(DemoResetStatus::Refused, $outcome->status);
        $this->assertSame(DemoResetRefusal::PubpidConflict, $outcome->refusal);
        $this->assertSame($before, self::snapshot(), 'no table changed, the six other demo patients included');
        $this->assertSame(0, $this->demoResetEvents(), 'a refusal writes no audit event');
    }

    #[Test]
    public function aDemoPubpidInAnotherLetterCaseIsAConflictAndNothingChanges(): void
    {
        $this->seededDemo();
        $this->createPatient('syn-p03x', 'Synthetic', 'P03');
        QueryUtils::sqlStatementThrowException("UPDATE patient_data SET pubpid = 'syn-p03' WHERE pubpid = 'syn-p03x'");
        $before = self::snapshot();

        $outcome = $this->resetDemo();

        // A case-insensitive lookup by the seeder would find this record, so the reset must not start.
        $this->assertSame(DemoResetStatus::Refused, $outcome->status);
        $this->assertSame(DemoResetRefusal::PubpidConflict, $outcome->refusal);
        $this->assertSame($before, self::snapshot());
    }

    // ---- 17 ------------------------------------------------------------------------------------------------

    #[Test]
    public function aFailureAfterThePurgeWhileSeedingRollsEverythingBack(): void
    {
        $demo = $this->seededDemo();
        $encounter = $this->addChartRows($demo['SYN-P01'], $this->tempFile());
        $this->addOutboxRow($this->encounterRef($demo['SYN-P01'], $encounter), 'rollback-outbox');
        $this->addSyncRow($demo['SYN-P01']);
        $before = self::snapshot();
        $real = new \OpenEMR\Modules\OmniSyn\Provision\PatientServiceDemoStore(static fn (): \OpenEMR\Services\PatientService => new \OpenEMR\Services\PatientService());
        $failing = new class ($real) implements DemoPatientStore {
            private int $created = 0;

            public function __construct(private readonly DemoPatientStore $inner)
            {
            }

            public function hasColumn(string $column): bool
            {
                return $this->inner->hasColumn($column);
            }

            public function findPid(string $pubpid): ?int
            {
                return $this->inner->findPid($pubpid);
            }

            public function create(string $pubpid, string $firstName, string $lastName, string $dateOfBirth, string $sex, string $residencyColumn, string $residencyValue): int
            {
                $pid = $this->inner->create($pubpid, $firstName, $lastName, $dateOfBirth, $sex, $residencyColumn, $residencyValue);
                if (++$this->created === 3) {
                    throw new \RuntimeException('forced failure after the third patient');
                }
                return $pid;
            }
        };

        $outcome = $this->resetDemo(service: $this->serviceWith(patients: $failing));

        $this->assertSame(DemoResetStatus::Failed, $outcome->status);
        $this->assertNull($outcome->result);
        $this->assertSame($before, self::snapshot(), 'every watched table equals its state before the attempt');
        $this->assertSame(0, $this->demoResetEvents(), 'no audit event for a rolled back attempt');
    }

    // ---- 18 ------------------------------------------------------------------------------------------------

    /**
     * The state of the demo with the values that legitimately differ between two resets left out: pids, uuids, dates,
     * the password timestamp.
     *
     * @return array<string, mixed>
     */
    private static function normalisedState(): array
    {
        $patients = [];
        foreach (self::fetchRows("SELECT pubpid, fname, lname, sex, DOB, `" . self::FIELD . "` AS residency FROM patient_data WHERE pubpid LIKE 'SYN-P%' AND fname = 'Synthetic' ORDER BY pubpid") as $row) {
            $patients[] = $row;
        }
        $users = [];
        foreach (self::USERS as $name) {
            $row = self::fetchRows('SELECT username, fname, lname, active, authorized, see_auth, info, facility_id FROM users WHERE username = ?', [$name]);
            $secure = self::fetchRows('SELECT login_fail_counter FROM users_secure WHERE username = ?', [$name]);
            $users[$name] = [$row, $secure, self::groupTitles($name)];
        }
        $overrides = array_values(self::overrides());
        sort($overrides);
        return [
            'patients' => $patients,
            'users' => $users,
            'override tokens' => $overrides,
            'patient count' => self::asInt(QueryUtils::fetchSingleValue('SELECT COUNT(*) AS n FROM patient_data', 'n')),
            'user count' => self::asInt(QueryUtils::fetchSingleValue('SELECT COUNT(*) AS n FROM users', 'n')),
            'role map' => self::setting('role_map'),
            'codes' => self::asInt(QueryUtils::fetchSingleValue("SELECT COUNT(*) AS n FROM codes WHERE code IN ('1B','2B','2C','3A','3B','4A','5A','5B','MSP')", 'n')),
        ];
    }

    #[Test]
    public function aSecondResetEndsInTheSameState(): void
    {
        $this->seededDemo();

        $first = $this->resetDemo();
        $afterFirst = self::normalisedState();
        $second = $this->resetDemo();
        $afterSecond = self::normalisedState();

        $this->assertSame(DemoResetStatus::Done, $first->status);
        $this->assertSame(DemoResetStatus::Done, $second->status);
        $this->assertSame($afterFirst, $afterSecond);
        $this->assertSame(count(DemoPatients::all()), $this->resultOf($second)->patientsDeleted, 'the second run deletes the freshly seeded set');
        $this->assertSame(0, $this->resultOf($second)->codesAdded);
        $this->assertSame(0, $this->resultOf($second)->roleMapAdded);
    }

    #[Test]
    public function aDatabaseWithNoDemoPatientsAndNoDemoUsersGetsAllOfThem(): void
    {
        $this->provisionDemo();
        foreach (self::USERS as $name) {
            $this->removeUser($name);
        }
        foreach (self::demoPidsByPubpid() as $pid) {
            QueryUtils::sqlStatementThrowException('DELETE FROM patient_data WHERE pid = ?', [$pid]);
        }
        QueryUtils::sqlStatementThrowException("DELETE FROM omnisyn_settings WHERE setting_key = 'patient_token_overrides'");
        $this->assertSame([], self::demoPidsByPubpid());

        $outcome = $this->resetDemo();

        $this->assertSame(DemoResetStatus::Done, $outcome->status);
        $this->assertSame(0, $this->resultOf($outcome)->patientsDeleted);
        $this->assertSame(0, $this->resultOf($outcome)->rowsDeleted());
        $this->assertSame(count(DemoPatients::all()), $this->resultOf($outcome)->patientsCreated);
        $this->assertSame(count(self::USERS), $this->resultOf($outcome)->usersCreated);
        $this->assertSame(DemoPatients::pubpids(), array_keys(self::demoPidsByPubpid()));
        foreach (self::USERS as $name) {
            $this->assertSame(1, self::asInt(QueryUtils::fetchSingleValue('SELECT COUNT(*) AS n FROM users WHERE username = ? AND info = ?', 'n', [$name, 'OmniSyn demo user'])), $name);
        }
    }

    // ---- 19 ------------------------------------------------------------------------------------------------

    private function scalar(Connection $connection, string $sql): int
    {
        $value = $connection->fetchOne($sql);
        return is_numeric($value) ? (int) $value : -1;
    }

    /**
     * A second connection opened the way core opens its own audit connection (same site settings, host or socket).
     */
    private function otherConnection(): Connection
    {
        $options = DatabaseConnectionOptions::forSite(OEGlobalsBag::getInstance()->getString('OE_SITE_DIR'));
        return DriverManager::getConnection($options->toDbalParams());
    }

    #[Test]
    public function whileAnotherConnectionHoldsTheLockTheResetDoesNothingAndAfterwardsItRuns(): void
    {
        $this->seededDemo();
        $before = self::snapshot();
        $other = $this->otherConnection();
        $got = $this->scalar($other, "SELECT GET_LOCK('" . QueryUtilsResetLock::LOCK_NAME . "', 0)");
        $this->assertSame(1, $got, 'the second connection holds the lock');

        try {
            $outcome = $this->resetDemo();
            $this->assertSame(DemoResetStatus::AlreadyRunning, $outcome->status);
            $this->assertNull($outcome->result);
            $this->assertSame($before, self::snapshot());
            $this->assertSame(0, $this->demoResetEvents());
        } finally {
            $this->scalar($other, "SELECT RELEASE_LOCK('" . QueryUtilsResetLock::LOCK_NAME . "')");
        }

        $next = $this->resetDemo();
        $this->assertSame(DemoResetStatus::Done, $next->status);
        $free = $this->scalar($other, "SELECT IS_FREE_LOCK('" . QueryUtilsResetLock::LOCK_NAME . "')");
        $this->assertSame(1, $free, 'the lock is released after a run');
    }

    // ---- 20 ------------------------------------------------------------------------------------------------

    #[Test]
    public function theProvisioningPathStillNeverTouchesEditedDemoRows(): void
    {
        $demo = $this->seededDemo();
        QueryUtils::sqlStatementThrowException("UPDATE patient_data SET DOB = '1950-01-01' WHERE pid = ?", [$demo['SYN-P01']]);
        QueryUtils::sqlStatementThrowException("UPDATE users SET active = 0 WHERE username = 'demo_doctor'");
        $before = self::snapshot(['patient_data', 'users', 'users_secure', 'groups', 'omnisyn_settings']);

        $this->setEnv(self::trio(['SEED_DEMO' => '1']));
        $report = self::provisioner()->run();

        $this->assertFalse($report->hasFailed());
        $this->assertSame($before, self::snapshot(['patient_data', 'users', 'users_secure', 'groups', 'omnisyn_settings']));
        $this->assertSame(Outcome::AlreadyPresent, $report->outcome(Step::Demo, 'patient.SYN-P01'));
        $this->assertSame(Outcome::AlreadyPresent, $report->outcome(Step::DemoUsers, 'user.demo_doctor'));
    }

    // ---- 21 ------------------------------------------------------------------------------------------------

    #[Test]
    public function everyTableWithAPatientKeyColumnIsClassifiedByThePurger(): void
    {
        $tables = QueryUtils::fetchTableColumn(
            "SELECT DISTINCT TABLE_NAME AS t FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME IN ('pid', 'patient_id', 'pc_pid', 'foreign_id') ORDER BY TABLE_NAME",
            't'
        );
        $this->assertNotSame([], $tables);
        $unclassified = [];
        foreach ($tables as $table) {
            $this->assertIsString($table);
            $covered = in_array($table, DemoPatientPurger::COVERED_TABLES, true)
                || in_array($table, DemoPatientPurger::NOT_COVERED_TABLES, true);
            foreach (DemoPatientPurger::COVERED_TABLE_PREFIXES as $prefix) {
                $covered = $covered || str_starts_with($table, $prefix);
            }
            if (!$covered) {
                $unclassified[] = $table;
            }
        }
        $this->assertSame([], $unclassified, 'add each table to COVERED_TABLES or NOT_COVERED_TABLES (and the README)');
    }
}
