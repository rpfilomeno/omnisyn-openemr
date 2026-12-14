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

    protected function setUp(): void
    {
        // A run killed inside a fax-queue test leaves the shared database with the real table parked under another
        // name, and possibly a stub in its place: put it back before anything else reads or backs up tables.
        self::recoverHeldFaxTable();
        parent::setUp();
    }

    /**
     * Undo an interrupted fax-queue test: whatever stands in for oe_faxsms_queue is dropped and the held table is
     * renamed back. Does nothing when no table is held.
     */
    private static function recoverHeldFaxTable(): void
    {
        QueryUtils::clearSchemaCache();
        if (!QueryUtils::existsTable('zz_omnisyn_fax_hold')) {
            return;
        }
        QueryUtils::sqlStatementThrowException('DROP TABLE IF EXISTS `oe_faxsms_queue`');
        QueryUtils::sqlStatementThrowException('RENAME TABLE `zz_omnisyn_fax_hold` TO `oe_faxsms_queue`');
        QueryUtils::clearSchemaCache();
    }

    #[Test]
    public function aFaxQueueTableLeftHeldByAnInterruptedRunIsRecoveredEvenWhenAStubStandsInItsPlace(): void
    {
        $realExisted = QueryUtils::existsTable('oe_faxsms_queue');
        if ($realExisted) {
            QueryUtils::sqlStatementThrowException('RENAME TABLE `oe_faxsms_queue` TO `zz_omnisyn_fax_real_aside`');
        }
        try {
            // The interrupted state: the held table (with a patient_id column) and a stub without one.
            QueryUtils::sqlStatementThrowException('CREATE TABLE `zz_omnisyn_fax_hold` (`id` int(11) NOT NULL AUTO_INCREMENT, `patient_id` int(11) DEFAULT NULL, `marker` varchar(63) DEFAULT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB');
            QueryUtils::sqlStatementThrowException('CREATE TABLE `oe_faxsms_queue` (`id` int(11) NOT NULL AUTO_INCREMENT, `account` varchar(63) DEFAULT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB');
            QueryUtils::sqlStatementThrowException("INSERT INTO `zz_omnisyn_fax_hold` (`patient_id`, `marker`) VALUES (NULL, 'held-null-patient'), (987654, 'held-other-patient')");
            QueryUtils::sqlStatementThrowException("INSERT INTO `oe_faxsms_queue` (`account`) VALUES ('stub-row')");
            QueryUtils::clearSchemaCache();
            $this->assertTrue(QueryUtils::existsTable('zz_omnisyn_fax_hold'));
            $this->assertTrue(QueryUtils::existsTable('oe_faxsms_queue'));

            self::recoverHeldFaxTable();

            $this->assertFalse(QueryUtils::existsTable('zz_omnisyn_fax_hold'), 'the held table is no longer parked');
            $this->assertTrue(QueryUtils::existsTable('oe_faxsms_queue'));
            $this->assertSame(1, self::rowCount('oe_faxsms_queue', 'patient_id IS NULL'), 'the table in place is the held one, with its patient_id column');
            $rows = self::fetchRows('SELECT patient_id, marker FROM `oe_faxsms_queue` ORDER BY id');
            $this->assertCount(2, $rows, 'exactly the held rows are in place');
            $this->assertNull($rows[0]['patient_id']);
            $this->assertSame('held-null-patient', $rows[0]['marker']);
            $this->assertSame(987654, self::asInt($rows[1]['patient_id']));
            $this->assertSame('held-other-patient', $rows[1]['marker']);
            $this->assertSame([], self::fetchRows('SHOW COLUMNS FROM `oe_faxsms_queue` LIKE \'account\''), 'the stub and its rows are gone');
        } finally {
            QueryUtils::sqlStatementThrowException('DROP TABLE IF EXISTS `oe_faxsms_queue`');
            QueryUtils::sqlStatementThrowException('DROP TABLE IF EXISTS `zz_omnisyn_fax_hold`');
            if ($realExisted) {
                QueryUtils::sqlStatementThrowException('RENAME TABLE `zz_omnisyn_fax_real_aside` TO `oe_faxsms_queue`');
            }
            QueryUtils::clearSchemaCache();
        }
        $this->assertSame($realExisted, QueryUtils::existsTable('oe_faxsms_queue'), 'the real table is as it was');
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

    // ---- 11b: newly covered tables -------------------------------------------------------------------------

    /**
     * @return array<string, int> ids of the planted rows, by name
     */
    private function plantContactData(int $pid, int $patientRowId, string $tag): array
    {
        $ids = [];
        $ids['contact'] = QueryUtils::sqlInsert("INSERT INTO contact (foreign_table_name, foreign_id) VALUES ('patient_data', ?)", [$pid]);
        $ids['address'] = self::nextId('addresses');
        QueryUtils::sqlStatementThrowException('INSERT INTO addresses (id, line1, city) VALUES (?, ?, ?)', [$ids['address'], $tag . ' street', 'Testville']);
        $ids['contact_address'] = QueryUtils::sqlInsert('INSERT INTO contact_address (contact_id, address_id) VALUES (?, ?)', [$ids['contact'], $ids['address']]);
        $ids['telecom'] = QueryUtils::sqlInsert("INSERT INTO contact_telecom (contact_id, `system`, value) VALUES (?, 'phone', ?)", [$ids['contact'], '555-' . $tag]);
        $ids['relation'] = QueryUtils::sqlInsert("INSERT INTO contact_relation (contact_id, target_table, target_id) VALUES (?, 'patient_data', ?)", [$ids['contact'], $pid]);
        $ids['link'] = QueryUtils::sqlInsert('INSERT INTO person_patient_link (person_id, patient_id) VALUES (?, ?)', [990000 + strlen($tag), $patientRowId]);
        $ids['external_encounter'] = QueryUtils::sqlInsert('INSERT INTO external_encounters (ee_pid, ee_date) VALUES (?, NOW())', [$pid]);
        $ids['external_procedure'] = QueryUtils::sqlInsert('INSERT INTO external_procedures (ep_pid, ep_date, ep_code) VALUES (?, NOW(), ?)', [$pid, 'X' . $tag]);
        $ids['observation'] = QueryUtils::sqlInsert('INSERT INTO immunization_observation (imo_im_id, imo_pid) VALUES (1, ?)', [$pid]);
        return $ids;
    }

    /**
     * Rows of the newly covered tables that already belong to the demo patients, as the purger counts them.
     *
     * @param array<string, int> $demo pubpid => pid
     * @return array<string, int>
     */
    private static function demoOwnedBaseline(array $demo): array
    {
        $pids = implode(', ', array_map(strval(...), array_values($demo)));
        $rowIds = implode(', ', array_map(strval(...), array_map(self::asInt(...), QueryUtils::fetchTableColumn('SELECT id FROM patient_data WHERE pid IN (' . $pids . ')', 'id'))));
        $contactSql = "SELECT id FROM contact WHERE foreign_table_name = 'patient_data' AND foreign_id IN (" . $pids . ')';
        $contacts = array_map(self::asInt(...), QueryUtils::fetchTableColumn($contactSql, 'id'));
        $in = $contacts === [] ? 'NULL' : implode(', ', array_map(strval(...), $contacts));
        return [
            'contact' => count($contacts),
            'contact_telecom' => self::rowCount('contact_telecom', 'contact_id IN (' . $in . ')'),
            'contact_address' => self::rowCount('contact_address', 'contact_id IN (' . $in . ')'),
            'contact_relation' => self::rowCount('contact_relation', 'contact_id IN (' . $in . ") OR (target_table = 'patient_data' AND target_id IN (" . $pids . '))'),
            'addresses' => self::rowCount('addresses', 'id IN (SELECT address_id FROM contact_address WHERE contact_id IN (' . $in . ')) AND id NOT IN (SELECT address_id FROM contact_address WHERE contact_id NOT IN (' . $in . '))'),
            'external_encounters' => self::rowCount('external_encounters', 'ee_pid IN (' . $pids . ')'),
            'external_procedures' => self::rowCount('external_procedures', 'ep_pid IN (' . $pids . ')'),
            'immunization_observation' => self::rowCount('immunization_observation', 'imo_pid IN (' . $pids . ')'),
            'person_patient_link' => self::rowCount('person_patient_link', 'patient_id IN (' . $rowIds . ')'),
            'form_clinical_notes' => self::rowCount('form_clinical_notes', 'pid IN (' . $pids . ") OR form_id IN (SELECT form_id FROM forms WHERE formdir = 'clinical_notes' AND pid IN (" . $pids . '))'),
        ];
    }

    #[Test]
    public function theNewlyCoveredTablesAreEmptiedByTheirOwnKeysAndOtherOwnersRowsStay(): void
    {
        $demo = $this->seededDemo();
        $pid = $demo['SYN-P03'];
        $patientRowId = self::asInt(QueryUtils::fetchSingleValue('SELECT id FROM patient_data WHERE pid = ?', 'id', [$pid]));
        $real = $this->createPatient('REAL-2', 'Real', 'Two');
        $realRowId = self::asInt(QueryUtils::fetchSingleValue('SELECT id FROM patient_data WHERE pid = ?', 'id', [$real]));
        foreach (['contact', 'contact_address', 'contact_telecom', 'contact_relation', 'addresses', 'external_encounters', 'external_procedures', 'immunization_observation', 'person_patient_link', 'phone_numbers', 'form_clinical_notes'] as $table) {
            $this->assertTrue(QueryUtils::existsTable($table), $table . ' is part of the stock schema');
        }
        $baseline = self::demoOwnedBaseline($demo);
        $mine = $this->plantContactData($pid, $patientRowId, 'demo');
        $theirs = $this->plantContactData($real, $realRowId, 'real');
        // An address shared with another contact stays, the link to it goes.
        $shared = self::nextId('addresses');
        QueryUtils::sqlStatementThrowException('INSERT INTO addresses (id, line1, city) VALUES (?, ?, ?)', [$shared, 'shared street', 'Testville']);
        $sharedMine = QueryUtils::sqlInsert('INSERT INTO contact_address (contact_id, address_id) VALUES (?, ?)', [$mine['contact'], $shared]);
        $sharedTheirs = QueryUtils::sqlInsert('INSERT INTO contact_address (contact_id, address_id) VALUES (?, ?)', [$theirs['contact'], $shared]);
        // A relation another contact has to the demo patient goes; its relation to the real patient stays.
        $towardsMe = QueryUtils::sqlInsert("INSERT INTO contact_relation (contact_id, target_table, target_id) VALUES (?, 'patient_data', ?)", [$theirs['contact'], $pid]);
        // phone_numbers.foreign_id is an owner id of another record kind: never deleted by pid.
        $phone = self::nextId('phone_numbers');
        QueryUtils::sqlStatementThrowException("INSERT INTO phone_numbers (id, number, foreign_id) VALUES (?, '1234', ?)", [$phone, $pid]);
        // A visit form whose table groups several rows by form_id, and a bystander row whose id equals the form id.
        $formId = max(self::nextId('forms', 'form_id'), self::nextId('form_clinical_notes', 'id'), self::nextId('form_clinical_notes', 'form_id')) + 10;
        $formsRow = QueryUtils::sqlInsert(
            "INSERT INTO forms (date, encounter, form_name, form_id, pid, user, groupname, authorized, formdir) VALUES (NOW(), 1, 'Clinical Notes', ?, ?, 'x', 'Default', 1, 'clinical_notes')",
            [$formId, $pid]
        );
        QueryUtils::sqlStatementThrowException('INSERT INTO form_clinical_notes (id, form_id, pid, encounter, activity) VALUES (?, ?, ?, 1, 1)', [$formId, $formId + 1, $real]);
        $notes = [];
        for ($i = 0; $i < 3; $i++) {
            $notes[] = QueryUtils::sqlInsert('INSERT INTO form_clinical_notes (form_id, pid, encounter, activity) VALUES (?, ?, 1, 1)', [$formId, $pid]);
        }
        // Documents: one already flagged deleted, one active, both keyed to the demo patient.
        $docSoft = self::nextId('documents');
        QueryUtils::sqlStatementThrowException("INSERT INTO documents (id, url, mimetype, foreign_id, date, deleted, storagemethod) VALUES (?, 'file:///nowhere/a', 'text/plain', ?, NOW(), 1, 0)", [$docSoft, $pid]);
        $docLive = self::nextId('documents');
        QueryUtils::sqlStatementThrowException("INSERT INTO documents (id, url, mimetype, foreign_id, date, deleted, storagemethod) VALUES (?, 'file:///nowhere/b', 'text/plain', ?, NOW(), 0, 0)", [$docLive, $pid]);
        $realDoc = self::nextId('documents');
        QueryUtils::sqlStatementThrowException("INSERT INTO documents (id, url, mimetype, foreign_id, date, deleted, storagemethod) VALUES (?, 'file:///nowhere/c', 'text/plain', ?, NOW(), 0, 0)", [$realDoc, $real]);
        $realBefore = self::patientRows([$real]);
        $phoneBefore = self::fetchRows('SELECT * FROM phone_numbers WHERE id = ?', [$phone]);

        $outcome = $this->resetDemo();

        $this->assertSame(DemoResetStatus::Done, $outcome->status);
        $result = $this->resultOf($outcome);
        foreach (['contact' => 1, 'contact_telecom' => 1, 'external_encounters' => 1, 'external_procedures' => 1, 'immunization_observation' => 1, 'person_patient_link' => 1, 'form_clinical_notes' => 3, 'addresses' => 1, 'contact_address' => 2, 'contact_relation' => 2] as $table => $planted) {
            $this->assertSame($baseline[$table] + $planted, $result->deletedByTable[$table] ?? null, 'rows deleted from ' . $table);
        }
        // Demo rows are gone by their own keys.
        $this->assertSame(0, self::rowCount('contact', 'id = ?', [$mine['contact']]));
        $this->assertSame(0, self::rowCount('contact_telecom', 'id = ?', [$mine['telecom']]));
        $this->assertSame(0, self::rowCount('contact_address', 'id IN (?, ?)', [$mine['contact_address'], $sharedMine]));
        $this->assertSame(0, self::rowCount('addresses', 'id = ?', [$mine['address']]), 'an address only the demo contact used is removed');
        $this->assertSame(0, self::rowCount('contact_relation', 'id IN (?, ?)', [$mine['relation'], $towardsMe]), 'relations of the patient and towards it are removed');
        $this->assertSame(0, self::rowCount('person_patient_link', 'id = ?', [$mine['link']]));
        $this->assertSame(0, self::rowCount('external_encounters', 'ee_id = ?', [$mine['external_encounter']]));
        $this->assertSame(0, self::rowCount('external_procedures', 'ep_id = ?', [$mine['external_procedure']]));
        $this->assertSame(0, self::rowCount('immunization_observation', 'imo_id = ?', [$mine['observation']]));
        $this->assertSame(0, self::rowCount('form_clinical_notes', 'id IN (' . implode(', ', $notes) . ')'), 'every row that shares the form id is removed');
        $this->assertSame(0, self::rowCount('forms', 'id = ?', [$formsRow]));
        foreach ([$docSoft, $docLive] as $document) {
            $row = self::fetchRows('SELECT deleted, foreign_id FROM documents WHERE id = ?', [$document]);
            $this->assertCount(1, $row, 'a document row is kept');
            $this->assertSame(1, self::asInt($row[0]['deleted']));
            $this->assertSame(0, self::asInt($row[0]['foreign_id']), 'the patient key is cleared, so a reused pid does not inherit it');
        }
        // Everything of the other owners stays.
        $this->assertSame(1, self::rowCount('addresses', 'id = ?', [$shared]), 'an address another contact uses is kept');
        $this->assertSame(1, self::rowCount('addresses', 'id = ?', [$theirs['address']]));
        $this->assertSame(1, self::rowCount('contact', 'id = ?', [$theirs['contact']]));
        $this->assertSame(1, self::rowCount('contact_telecom', 'id = ?', [$theirs['telecom']]));
        $this->assertSame(2, self::rowCount('contact_address', 'id IN (?, ?)', [$theirs['contact_address'], $sharedTheirs]), 'both address links of the real contact stay');
        $this->assertSame(1, self::rowCount('contact_relation', 'id = ?', [$theirs['relation']]), 'the real contact keeps its relation to the real patient');
        $this->assertSame(1, self::rowCount('person_patient_link', 'id = ?', [$theirs['link']]));
        $this->assertSame(1, self::rowCount('external_encounters', 'ee_id = ?', [$theirs['external_encounter']]));
        $this->assertSame(1, self::rowCount('external_procedures', 'ep_id = ?', [$theirs['external_procedure']]));
        $this->assertSame(1, self::rowCount('immunization_observation', 'imo_id = ?', [$theirs['observation']]));
        $this->assertSame(1, self::rowCount('form_clinical_notes', 'id = ? AND form_id = ? AND pid = ?', [$formId, $formId + 1, $real]), 'a bystander row whose id equals the form id stays');
        $this->assertSame(0, self::rowCount('documents', 'id = ? AND (deleted <> 0 OR foreign_id <> ?)', [$realDoc, $real]));
        $this->assertSame($phoneBefore, self::fetchRows('SELECT * FROM phone_numbers WHERE id = ?', [$phone]), 'phone_numbers is left alone');
        $this->assertSame($realBefore, self::patientRows([$real]), 'every row keyed to the real patient is unchanged');
    }

    #[Test]
    public function anOptionalTableThatDoesNotExistIsSkippedWithoutError(): void
    {
        $this->seededDemo();
        $this->assertTrue(QueryUtils::existsTable('external_procedures') && QueryUtils::existsTable('medex_outgoing'), 'both tables are part of the stock schema');
        QueryUtils::sqlStatementThrowException('RENAME TABLE `external_procedures` TO `zz_omnisyn_ep_hold`, `medex_outgoing` TO `zz_omnisyn_mo_hold`');
        QueryUtils::clearSchemaCache();
        try {
            $outcome = $this->resetDemo();
        } finally {
            QueryUtils::sqlStatementThrowException('RENAME TABLE `zz_omnisyn_ep_hold` TO `external_procedures`, `zz_omnisyn_mo_hold` TO `medex_outgoing`');
            QueryUtils::clearSchemaCache();
        }

        $this->assertSame(DemoResetStatus::Done, $outcome->status, 'a table the install does not have is skipped, not an error');
        $result = $this->resultOf($outcome);
        $this->assertArrayNotHasKey('external_procedures', $result->deletedByTable);
        $this->assertArrayNotHasKey('medex_outgoing', $result->deletedByTable);
        $this->assertTrue(QueryUtils::existsTable('external_procedures'), 'the table is back');
    }

    #[Test]
    public function faxQueueRowsAssignedToADemoPatientAreRemovedAndOtherPatientsAndUnassignedRowsStay(): void
    {
        $demo = $this->seededDemo();
        $real = $this->createPatient('REAL-5', 'Real', 'Five');
        $created = !QueryUtils::existsTable('oe_faxsms_queue');
        if ($created) {
            QueryUtils::sqlStatementThrowException('CREATE TABLE `oe_faxsms_queue` (`id` int(11) NOT NULL AUTO_INCREMENT, `patient_id` int(11) DEFAULT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB');
            QueryUtils::clearSchemaCache();
        }
        $planted = [];
        try {
            $demoPids = implode(', ', array_map(strval(...), array_values($demo)));
            $others = self::rowCount('oe_faxsms_queue', 'patient_id IN (' . $demoPids . ')');
            $mine = [
                QueryUtils::sqlInsert('INSERT INTO oe_faxsms_queue (patient_id) VALUES (?)', [$demo['SYN-P01']]),
                QueryUtils::sqlInsert('INSERT INTO oe_faxsms_queue (patient_id) VALUES (?)', [$demo['SYN-P04']]),
            ];
            $realRow = QueryUtils::sqlInsert('INSERT INTO oe_faxsms_queue (patient_id) VALUES (?)', [$real]);
            $unassigned = QueryUtils::sqlInsert('INSERT INTO oe_faxsms_queue (patient_id) VALUES (NULL)');
            $planted = [...$mine, $realRow, $unassigned];
            $realBefore = self::fetchRows('SELECT * FROM oe_faxsms_queue WHERE id IN (?, ?) ORDER BY id', [$realRow, $unassigned]);

            $outcome = $this->resetDemo();

            $this->assertSame(DemoResetStatus::Done, $outcome->status);
            $this->assertSame(count($mine) + $others, $this->resultOf($outcome)->deletedByTable['oe_faxsms_queue'] ?? null, 'rows deleted from oe_faxsms_queue');
            $this->assertSame(0, self::rowCount('oe_faxsms_queue', 'id IN (' . implode(', ', $mine) . ')'), 'faxes of the demo patients are gone');
            $this->assertSame($realBefore, self::fetchRows('SELECT * FROM oe_faxsms_queue WHERE id IN (?, ?) ORDER BY id', [$realRow, $unassigned]), 'the real patient fax and the unassigned fax are unchanged');
            $this->assertSame(2, self::rowCount('oe_faxsms_queue', 'id IN (?, ?)', [$realRow, $unassigned]));
        } finally {
            if ($created) {
                QueryUtils::sqlStatementThrowException('DROP TABLE IF EXISTS `oe_faxsms_queue`');
            } elseif ($planted !== []) {
                QueryUtils::sqlStatementThrowException('DELETE FROM oe_faxsms_queue WHERE id IN (' . implode(', ', $planted) . ')');
            }
            QueryUtils::clearSchemaCache();
        }
    }

    #[Test]
    public function withoutTheFaxQueueTableTheResetIsDoneAndReportsNoFaxCount(): void
    {
        $this->seededDemo();
        $existed = QueryUtils::existsTable('oe_faxsms_queue');
        if ($existed) {
            QueryUtils::sqlStatementThrowException('RENAME TABLE `oe_faxsms_queue` TO `zz_omnisyn_fax_hold`');
        }
        QueryUtils::clearSchemaCache();
        try {
            $this->assertFalse(QueryUtils::existsTable('oe_faxsms_queue'), 'the optional table is genuinely absent');
            $outcome = $this->resetDemo();
        } finally {
            if ($existed) {
                QueryUtils::sqlStatementThrowException('RENAME TABLE `zz_omnisyn_fax_hold` TO `oe_faxsms_queue`');
            }
            QueryUtils::clearSchemaCache();
        }

        $this->assertSame(DemoResetStatus::Done, $outcome->status, 'an install without the fax module resets cleanly');
        $this->assertArrayNotHasKey('oe_faxsms_queue', $this->resultOf($outcome)->deletedByTable);
        $this->assertSame($existed, QueryUtils::existsTable('oe_faxsms_queue'), 'the table is as it was');
    }

    #[Test]
    public function aFaxQueueTableWithoutAPatientIdColumnIsSkippedWithoutError(): void
    {
        $this->seededDemo();
        $existed = QueryUtils::existsTable('oe_faxsms_queue');
        if ($existed) {
            QueryUtils::sqlStatementThrowException('RENAME TABLE `oe_faxsms_queue` TO `zz_omnisyn_fax_hold`');
        }
        QueryUtils::sqlStatementThrowException('CREATE TABLE `oe_faxsms_queue` (`id` int(11) NOT NULL AUTO_INCREMENT, `account` varchar(63) DEFAULT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB');
        QueryUtils::clearSchemaCache();
        try {
            $row = QueryUtils::sqlInsert("INSERT INTO oe_faxsms_queue (account) VALUES ('keep')");
            $outcome = $this->resetDemo();

            $this->assertSame(DemoResetStatus::Done, $outcome->status, 'a table without the key column is skipped, not an error');
            $this->assertArrayNotHasKey('oe_faxsms_queue', $this->resultOf($outcome)->deletedByTable);
            $this->assertSame(1, self::rowCount('oe_faxsms_queue', 'id = ?', [$row]), 'its rows are untouched');
        } finally {
            QueryUtils::sqlStatementThrowException('DROP TABLE IF EXISTS `oe_faxsms_queue`');
            if ($existed) {
                QueryUtils::sqlStatementThrowException('RENAME TABLE `zz_omnisyn_fax_hold` TO `oe_faxsms_queue`');
            }
            QueryUtils::clearSchemaCache();
        }
        $this->assertSame($existed, QueryUtils::existsTable('oe_faxsms_queue'), 'the table is as it was');
    }

    // ---- 11c: vitals details, person rows, group tables without a patient key -------------------------------

    private function addVitals(int $pid, int $details): int
    {
        $id = QueryUtils::sqlInsert("INSERT INTO form_vitals (date, pid, user, groupname, authorized, activity) VALUES (NOW(), ?, 'x', 'Default', 1, 1)", [$pid]);
        for ($i = 0; $i < $details; $i++) {
            QueryUtils::sqlStatementThrowException("INSERT INTO form_vital_details (form_id, vitals_column) VALUES (?, ?)", [$id, 'col' . $i]);
        }
        return $id;
    }

    private function addFormsRow(int $pid, string $formdir, int $formId): int
    {
        return QueryUtils::sqlInsert(
            "INSERT INTO forms (date, encounter, form_name, form_id, pid, user, groupname, authorized, formdir) VALUES (NOW(), 1, ?, ?, ?, 'x', 'Default', 1, ?)",
            [$formdir, $formId, $pid, $formdir]
        );
    }

    #[Test]
    public function vitalDetailsOfDemoVitalsAreRemovedAndAnotherPatientsDetailsStay(): void
    {
        $demo = $this->seededDemo();
        $pid = $demo['SYN-P06'];
        $real = $this->createPatient('REAL-3', 'Real', 'Three');
        $mine = $this->addVitals($pid, 2);
        $theirs = $this->addVitals($real, 2);
        $this->addFormsRow($pid, 'vitals', $mine);
        $this->addFormsRow($real, 'vitals', $theirs);
        // A demo forms row that points at the real patient's vitals id must not take that patient's details with it.
        $this->addFormsRow($pid, 'vitals', $theirs);
        $realDetails = self::fetchRows('SELECT * FROM form_vital_details WHERE form_id = ? ORDER BY id', [$theirs]);
        $realVitals = self::fetchRows('SELECT * FROM form_vitals WHERE id = ?', [$theirs]);
        $realBefore = self::patientRows([$real]);

        $outcome = $this->resetDemo();

        $this->assertSame(DemoResetStatus::Done, $outcome->status);
        $result = $this->resultOf($outcome);
        $this->assertSame(2, $result->deletedByTable['form_vital_details'] ?? null);
        $this->assertSame(1, $result->deletedByTable['form_vitals'] ?? null);
        $this->assertSame(0, self::rowCount('form_vital_details', 'form_id = ?', [$mine]), 'the demo details are gone');
        $this->assertSame(0, self::rowCount('form_vitals', 'id = ?', [$mine]));
        $this->assertSame($realDetails, self::fetchRows('SELECT * FROM form_vital_details WHERE form_id = ? ORDER BY id', [$theirs]), 'the real patient details are untouched');
        $this->assertSame($realVitals, self::fetchRows('SELECT * FROM form_vitals WHERE id = ?', [$theirs]));
        $this->assertSame($realBefore, self::patientRows([$real]));
    }

    #[Test]
    public function aFormTableWithAFormIdButNoPatientKeyIsPurgedByFormIdOnlyAndABystanderRowStays(): void
    {
        $demo = $this->seededDemo();
        $pid = $demo['SYN-P07'];
        QueryUtils::sqlStatementThrowException('CREATE TABLE `form_zzomnisyn` (`id` bigint(20) NOT NULL AUTO_INCREMENT, `form_id` bigint(20) NOT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB');
        QueryUtils::clearSchemaCache();
        try {
            $formId = self::nextId('forms', 'form_id') + 500;
            $this->addFormsRow($pid, 'zzomnisyn', $formId);
            $mine = [
                QueryUtils::sqlInsert('INSERT INTO form_zzomnisyn (form_id) VALUES (?)', [$formId]),
                QueryUtils::sqlInsert('INSERT INTO form_zzomnisyn (form_id) VALUES (?)', [$formId]),
            ];
            // Another patient's row whose id happens to equal the form id; its own group key is different.
            QueryUtils::sqlStatementThrowException('INSERT INTO form_zzomnisyn (id, form_id) VALUES (?, ?)', [$formId, $formId + 1]);

            $outcome = $this->resetDemo();

            $this->assertSame(DemoResetStatus::Done, $outcome->status);
            $this->assertSame(2, $this->resultOf($outcome)->deletedByTable['form_zzomnisyn'] ?? null);
            $this->assertSame(0, self::rowCount('form_zzomnisyn', 'id IN (' . implode(', ', $mine) . ')'), 'every row of the demo form group is gone');
            $this->assertSame(1, self::rowCount('form_zzomnisyn', 'id = ? AND form_id = ?', [$formId, $formId + 1]), 'the bystander row survives');
        } finally {
            QueryUtils::sqlStatementThrowException('DROP TABLE IF EXISTS `form_zzomnisyn`');
            QueryUtils::clearSchemaCache();
        }
    }

    #[Test]
    public function personRowsOnlyTheDemoPatientsUseAreDeletedAndSharedOrReferencedOnesStay(): void
    {
        $demo = $this->seededDemo();
        $pid = $demo['SYN-P09'];
        $rowId = self::asInt(QueryUtils::fetchSingleValue('SELECT id FROM patient_data WHERE pid = ?', 'id', [$pid]));
        $real = $this->createPatient('REAL-4', 'Real', 'Four');
        $realRowId = self::asInt(QueryUtils::fetchSingleValue('SELECT id FROM patient_data WHERE pid = ?', 'id', [$real]));
        $newPerson = static fn (string $name): int => QueryUtils::sqlInsert(
            'INSERT INTO person (uuid, first_name, last_name) VALUES (?, ?, ?)',
            [(new \OpenEMR\Common\Uuid\UuidRegistry(['table_name' => 'person']))->createUuid(), $name, 'Person']
        );
        $only = $newPerson('Only');
        $shared = $newPerson('Shared');
        $referenced = $newPerson('Referenced');
        $onlyUuid = QueryUtils::fetchSingleValue('SELECT uuid FROM person WHERE id = ?', 'uuid', [$only]);
        $this->assertIsString($onlyUuid);
        $links = [
            'only' => QueryUtils::sqlInsert('INSERT INTO person_patient_link (person_id, patient_id) VALUES (?, ?)', [$only, $rowId]),
            'shared demo' => QueryUtils::sqlInsert('INSERT INTO person_patient_link (person_id, patient_id) VALUES (?, ?)', [$shared, $rowId]),
            'shared real' => QueryUtils::sqlInsert('INSERT INTO person_patient_link (person_id, patient_id) VALUES (?, ?)', [$shared, $realRowId]),
            'referenced' => QueryUtils::sqlInsert('INSERT INTO person_patient_link (person_id, patient_id) VALUES (?, ?)', [$referenced, $rowId]),
        ];
        // The demo-only person has its own contact data and a relation from the demo patient's contact targets it.
        $personContact = QueryUtils::sqlInsert("INSERT INTO contact (foreign_table_name, foreign_id) VALUES ('person', ?)", [$only]);
        $address = self::nextId('addresses');
        QueryUtils::sqlStatementThrowException("INSERT INTO addresses (id, line1, city) VALUES (?, 'person street', 'Testville')", [$address]);
        QueryUtils::sqlInsert('INSERT INTO contact_address (contact_id, address_id) VALUES (?, ?)', [$personContact, $address]);
        $telecom = QueryUtils::sqlInsert("INSERT INTO contact_telecom (contact_id, `system`, value) VALUES (?, 'phone', '555-0100')", [$personContact]);
        $demoContact = QueryUtils::sqlInsert("INSERT INTO contact (foreign_table_name, foreign_id) VALUES ('patient_data', ?)", [$pid]);
        $towardsOnly = QueryUtils::sqlInsert("INSERT INTO contact_relation (contact_id, target_table, target_id) VALUES (?, 'person', ?)", [$demoContact, $only]);
        // A real contact has a relation to the third person, so it must stay.
        $realContact = QueryUtils::sqlInsert("INSERT INTO contact (foreign_table_name, foreign_id) VALUES ('patient_data', ?)", [$real]);
        $realRelation = QueryUtils::sqlInsert("INSERT INTO contact_relation (contact_id, target_table, target_id) VALUES (?, 'person', ?)", [$realContact, $referenced]);

        $outcome = $this->resetDemo();

        $this->assertSame(DemoResetStatus::Done, $outcome->status);
        $this->assertSame(1, $this->resultOf($outcome)->deletedByTable['person'] ?? null, 'only the demo-only person is deleted');
        $this->assertSame(0, self::rowCount('person', 'id = ?', [$only]));
        $this->assertSame(0, self::rowCount('uuid_registry', "table_name = 'person' AND uuid = ?", [$onlyUuid]), 'its registry row goes with it');
        $this->assertSame(0, self::rowCount('contact', 'id = ?', [$personContact]), 'the person contact goes');
        $this->assertSame(0, self::rowCount('contact_address', 'contact_id = ?', [$personContact]));
        $this->assertSame(0, self::rowCount('addresses', 'id = ?', [$address]));
        $this->assertSame(0, self::rowCount('contact_telecom', 'id = ?', [$telecom]));
        $this->assertSame(0, self::rowCount('contact_relation', 'id = ?', [$towardsOnly]));
        $this->assertSame(1, self::rowCount('person', 'id = ?', [$shared]), 'a person also linked to a real patient is kept');
        $this->assertSame(1, self::rowCount('person_patient_link', 'id = ?', [$links['shared real']]), 'and so is its link to the real patient');
        $this->assertSame(1, self::rowCount('person', 'id = ?', [$referenced]), 'a person a real contact has a relation to is kept');
        $this->assertSame(1, self::rowCount('contact_relation', 'id = ?', [$realRelation]));
        $this->assertSame(1, self::rowCount('contact', 'id = ?', [$realContact]));
        $this->assertSame(0, self::rowCount('person_patient_link', 'id IN (?, ?, ?)', [$links['only'], $links['shared demo'], $links['referenced']]), 'every link of a demo patient is removed');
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
        $this->assertSame($before, self::snapshot(), 'no table changed, the other demo patients included');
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
