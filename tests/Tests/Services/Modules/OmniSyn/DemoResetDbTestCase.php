<?php

/**
 * Shared fixtures for the demo reset DB tests: full table backup and restore, patient and user builders, snapshots
 * and a service wired like ServiceFactory but with replaceable stores for the rollback tests.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\OmniSyn;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AclExtended;
use OpenEMR\Common\Auth\AuthHash;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Modules\OmniSyn\Mapping\EncounterRefFactory;
use OpenEMR\Modules\OmniSyn\Provision\AuthHashPasswordHasher;
use OpenEMR\Modules\OmniSyn\Provision\DemoOverrideCleaner;
use OpenEMR\Modules\OmniSyn\Provision\DemoPatientStore;
use OpenEMR\Modules\OmniSyn\Provision\DemoResetOutcome;
use OpenEMR\Modules\OmniSyn\Provision\DemoResetResult;
use OpenEMR\Modules\OmniSyn\Provision\DemoResetService;
use OpenEMR\Modules\OmniSyn\Provision\DemoRoleMapMerger;
use OpenEMR\Modules\OmniSyn\Provision\DemoSeeder;
use OpenEMR\Modules\OmniSyn\Provision\DemoUserResetter;
use OpenEMR\Modules\OmniSyn\Provision\DemoUserRestoreStore;
use OpenEMR\Modules\OmniSyn\Provision\EventAuditResetAuditor;
use OpenEMR\Modules\OmniSyn\Provision\PatientServiceDemoStore;
use OpenEMR\Modules\OmniSyn\Provision\ProcessEnvReader;
use OpenEMR\Modules\OmniSyn\Provision\QueryUtilsCodeStore;
use OpenEMR\Modules\OmniSyn\Provision\QueryUtilsDemoModuleRowStore;
use OpenEMR\Modules\OmniSyn\Provision\QueryUtilsDemoPatientPurger;
use OpenEMR\Modules\OmniSyn\Provision\QueryUtilsDemoUserStore;
use OpenEMR\Modules\OmniSyn\Provision\QueryUtilsResetLock;
use OpenEMR\Modules\OmniSyn\Provision\QueryUtilsResetTransaction;
use OpenEMR\Modules\OmniSyn\Provision\ResetAuditor;
use OpenEMR\Modules\OmniSyn\ServiceFactory;
use OpenEMR\Modules\OmniSyn\Settings\QueryUtilsSettingsStore;
use OpenEMR\Modules\OmniSyn\Settings\SettingsRepository;
use OpenEMR\Modules\OmniSyn\Settings\SettingsRules;
use OpenEMR\Services\PatientService;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeClock;

abstract class DemoResetDbTestCase extends ProvisionDbTestCase
{
    protected const ADMIN = 'resettest-admin';
    protected const OVERRIDE = 'Other1!pw';
    protected const USERS = ['demo_clerk', 'demo_doctor', 'demo_billing'];

    /** Tables the reset can write, and the fixtures the tests add; all are restored after each test. */
    private const BACKUP_TABLES = [
        'patient_data', 'forms', 'form_encounter', 'billing', 'pnotes', 'documents', 'categories_to_documents',
        'gprelations', 'history_data', 'insurance_data', 'lists', 'lists_medication', 'issue_encounter',
        'immunizations', 'prescriptions', 'claims', 'drug_sales', 'payments', 'ar_activity', 'transactions',
        'employer_data', 'patient_history', 'openemr_postcalendar_events', 'shared_attributes', 'lists_touch',
        'uuid_registry', 'users', 'users_secure', 'groups', 'gacl_aro', 'gacl_groups_aro_map',
        'contact', 'contact_address', 'contact_telecom', 'contact_relation', 'addresses', 'external_encounters',
        'external_procedures', 'immunization_observation', 'person_patient_link', 'phone_numbers', 'form_clinical_notes',
        'person', 'form_vitals', 'form_vital_details', 'omnisyn_encounter_panel',
    ];

    /** Tables snapshotted as a whole for the "nothing changed" comparisons. */
    protected const WATCHED = [
        'patient_data', 'forms', 'form_encounter', 'billing', 'pnotes', 'documents', 'categories_to_documents',
        'history_data', 'insurance_data', 'lists', 'users', 'users_secure', 'groups', 'uuid_registry', 'gacl_aro',
        'gacl_groups_aro_map', 'omnisyn_settings', 'omnisyn_outbox', 'omnisyn_patient_sync', 'openemr_postcalendar_events',
    ];

    /** Tables that record who did what; they are never part of a patient comparison. */
    private const AUDIT_TABLES = ['log', 'api_log', 'extended_log', 'log_comment_encrypt'];

    /** @var array<string, list<array<string, mixed>>> */
    private array $resetBackup = [];

    private int $resetLogMark = 0;

    /** @var list<string> temp files created by a test */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::BACKUP_TABLES as $table) {
            if (QueryUtils::existsTable($table)) {
                $this->resetBackup[$table] = self::backupTable($table);
            }
        }
        // A stack that was provisioned before the test maps the old demo pids; the tests start from a fresh stack's state.
        QueryUtils::sqlStatementThrowException("DELETE FROM omnisyn_settings WHERE setting_key = 'patient_token_overrides'");
        $this->resetLogMark = self::asInt(QueryUtils::fetchSingleValue('SELECT COALESCE(MAX(id), 0) AS n FROM log', 'n'));
    }

    protected function tearDown(): void
    {
        $this->clearEnv();
        foreach ($this->resetBackup as $table => $rows) {
            if (self::backupTable($table) !== $rows) {
                self::restoreTable($table, $rows);
            }
        }
        $this->resetBackup = [];
        QueryUtils::sqlStatementThrowException('DELETE FROM log WHERE id > ?', [$this->resetLogMark]);
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        $this->tempFiles = [];
        parent::tearDown();
    }

    // ---- running ---------------------------------------------------------------------------------------------

    /**
     * Creates the demo patients, the demo users, the settings and the residency column exactly as a deployment does.
     *
     * @param array<string, string> $extra by EnvVar case name
     */
    protected function provisionDemo(array $extra = []): void
    {
        $this->setEnv(self::trio(['SEED_DEMO' => '1'] + $extra));
        $report = self::provisioner()->run();
        $this->assertFalse($report->hasFailed(), 'the provisioning run that sets the demo up must succeed');
        QueryUtils::clearSchemaCache();
    }

    /**
     * @param array<string, string> $extra by EnvVar case name
     */
    protected function resetDemo(array $extra = [], ?DemoResetService $service = null): DemoResetOutcome
    {
        $this->setEnv(self::trio(['SEED_DEMO' => '1'] + $extra));
        return ($service ?? $this->service())->reset(self::ADMIN);
    }

    protected function service(): DemoResetService
    {
        return (new ServiceFactory(clock: new FakeClock()))->demoResetService();
    }

    /**
     * The service of ServiceFactory with the patient store, the user restore store or the auditor replaced.
     */
    protected function serviceWith(?DemoPatientStore $patients = null, ?DemoUserRestoreStore $restore = null, ?ResetAuditor $auditor = null): DemoResetService
    {
        $factory = new ServiceFactory(clock: new FakeClock());
        $settings = $factory->settings();
        $repository = new SettingsRepository(ServiceContainer::getCrypto(), $settings->siteId, new QueryUtilsSettingsStore(), ServiceContainer::getLogger());
        $env = new ProcessEnvReader();
        $knownGroups = static fn (): array => array_values(array_filter(AclExtended::aclGetGroupTitleList(), is_string(...)));
        $realPatients = new PatientServiceDemoStore(static fn (): PatientService => new PatientService());
        $codes = new QueryUtilsCodeStore();
        $purger = new QueryUtilsDemoPatientPurger();
        $users = new QueryUtilsDemoUserStore();
        $patientStore = $patients ?? $realPatients;
        return new DemoResetService(
            new QueryUtilsResetLock(),
            new QueryUtilsResetTransaction(),
            $purger,
            new QueryUtilsDemoModuleRowStore(),
            new DemoOverrideCleaner($repository, $purger),
            new DemoSeeder($codes, $patientStore, $repository, new SettingsRules(), new FakeClock()),
            $patientStore,
            $codes,
            new EncounterRefFactory($settings->salt, $settings->siteId),
            new DemoUserResetter($restore ?? $users, $users, new AuthHashPasswordHasher(), $env, $knownGroups),
            new DemoRoleMapMerger($env, new QueryUtilsSettingsStore(), $repository, $knownGroups),
            $auditor ?? new EventAuditResetAuditor(),
            ServiceContainer::getLogger(),
            $settings->residencyFieldId,
        );
    }

    protected function encounterRef(int $pid, int $encounter): string
    {
        $settings = (new ServiceFactory(clock: new FakeClock()))->settings();
        return (new EncounterRefFactory($settings->salt, $settings->siteId))->forEncounter($pid, $encounter);
    }

    // ---- patients ---------------------------------------------------------------------------------------------

    protected function createPatient(string $pubpid, string $fname, string $lname): int
    {
        $pid = self::asInt(QueryUtils::fetchSingleValue('SELECT COALESCE(MAX(pid), 0) + 1 AS n FROM patient_data', 'n'));
        $uuid = (new UuidRegistry(['table_name' => 'patient_data']))->createUuid();
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO patient_data (pid, uuid, pubpid, fname, lname, DOB, sex) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$pid, $uuid, $pubpid, $fname, $lname, '1970-03-04', 'Female']
        );
        return $pid;
    }

    /**
     * Rows in every table the reset covers, for one patient: an encounter, its forms row, a billing line, a note, a
     * history row, an insurance row, an issue, and a document with a category link. Returns the encounter number.
     */
    protected function addChartRows(int $pid, ?string $documentFile = null): int
    {
        $encounter = self::asInt(QueryUtils::fetchSingleValue('SELECT COALESCE(MAX(encounter), 900000) + 1 AS n FROM form_encounter', 'n'));
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO form_encounter (date, pid, encounter, reason, facility_id) VALUES (NOW(), ?, ?, ?, 1)',
            [$pid, $encounter, 'reset test']
        );
        $formId = self::asInt(QueryUtils::fetchSingleValue('SELECT MAX(id) AS n FROM form_encounter', 'n'));
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO forms (date, encounter, form_name, form_id, pid, user, groupname, authorized, formdir) VALUES (NOW(), ?, 'New Patient Encounter', ?, ?, 'x', 'Default', 1, 'newpatient')",
            [$encounter, $formId, $pid]
        );
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO billing (date, code_type, code, pid, encounter, user, groupname, authorized, activity, billed) VALUES (NOW(), 'CPT4', '1B', ?, ?, 1, 'Default', 1, 1, 0)",
            [$pid, $encounter]
        );
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO pnotes (date, body, pid, user, groupname, authorized, activity, title) VALUES (NOW(), 'note', ?, 'x', 'Default', 1, 1, 'Unassigned')",
            [$pid]
        );
        QueryUtils::sqlStatementThrowException('INSERT INTO history_data (pid, date) VALUES (?, NOW())', [$pid]);
        QueryUtils::sqlStatementThrowException("INSERT INTO insurance_data (type, pid, provider) VALUES ('primary', ?, '')", [$pid]);
        QueryUtils::sqlStatementThrowException("INSERT INTO lists (pid, type, title, date) VALUES (?, 'medical_problem', 'reset test problem', NOW())", [$pid]);
        if ($documentFile !== null) {
            // documents.id has no auto increment: core takes the next id from its own sequence.
            $documentId = self::asInt(QueryUtils::fetchSingleValue('SELECT COALESCE(MAX(id), 0) + 1 AS n FROM documents', 'n'));
            QueryUtils::sqlStatementThrowException(
                "INSERT INTO documents (id, url, mimetype, foreign_id, date, deleted, storagemethod) VALUES (?, ?, 'text/plain', ?, NOW(), 0, 0)",
                [$documentId, 'file://' . $documentFile, $pid]
            );
            QueryUtils::sqlStatementThrowException('INSERT INTO categories_to_documents (category_id, document_id) VALUES (1, ?)', [$documentId]);
        }
        return $encounter;
    }

    protected static function nextId(string $table, string $column = 'id'): int
    {
        return self::asInt(QueryUtils::fetchSingleValue('SELECT COALESCE(MAX(`' . $column . '`), 0) + 1 AS n FROM `' . $table . '`', 'n'));
    }

    /**
     * @param list<scalar|null> $params
     */
    protected static function rowCount(string $table, string $where, array $params = []): int
    {
        return self::asInt(QueryUtils::fetchSingleValue('SELECT COUNT(*) AS n FROM `' . $table . '` WHERE ' . $where, 'n', $params));
    }

    protected function tempFile(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'omnisyn-reset-');
        self::assertIsString($path);
        file_put_contents($path, 'document body');
        $this->tempFiles[] = $path;
        return $path;
    }

    protected function addOutboxRow(string $encounterRef, string $key): void
    {
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO omnisyn_outbox (encounter_ref, reason, occurred_at, idempotency_key, actor_user_id, actor_role, facility_token, attempts, next_attempt_at, created_at) VALUES (?, 'test', '2026-01-01T00:00:00Z', ?, 'u', 'CLINIC_CLERK', 'f', 0, NOW(), NOW())",
            [$encounterRef, $key]
        );
    }

    protected function addSyncRow(int $pid): void
    {
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO omnisyn_patient_sync (pid, patient_token, attrs_hash, synced_at) VALUES (?, 'tok', 'hash', NOW())",
            [$pid]
        );
    }

    /**
     * @return array<string, int> pubpid => pid of the demo patients that exist now
     */
    protected static function demoPidsByPubpid(): array
    {
        $out = [];
        foreach (self::fetchRows("SELECT pid, pubpid FROM patient_data WHERE pubpid LIKE 'SYN-P%' AND fname = 'Synthetic' ORDER BY pubpid") as $row) {
            $out[self::asString($row['pubpid'])] = self::asInt($row['pid']);
        }
        return $out;
    }

    /**
     * Every row of every table that has a patient key column, filtered to these pids, as comparable text.
     *
     * @param list<int> $pids
     * @return array<string, string>
     */
    protected static function patientRows(array $pids): array
    {
        $in = implode(', ', array_fill(0, count($pids), '?'));
        $out = [];
        $columns = self::fetchRows(
            "SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME IN ('pid', 'patient_id', 'pc_pid', 'foreign_id') ORDER BY TABLE_NAME, COLUMN_NAME"
        );
        foreach ($columns as $column) {
            $table = self::asString($column['t']);
            $name = self::asString($column['c']);
            if (in_array($table, self::AUDIT_TABLES, true)) {
                continue;
            }
            $rows = self::fetchRows('SELECT * FROM `' . $table . '` WHERE `' . $name . '` IN (' . $in . ')', $pids);
            $text = array_map(serialize(...), $rows);
            sort($text);
            $out[$table . '.' . $name] = implode("\n", $text);
        }
        return $out;
    }

    /**
     * @param list<string> $tables
     * @return array<string, string>
     */
    protected static function snapshot(array $tables = self::WATCHED): array
    {
        $out = [];
        foreach ($tables as $table) {
            if (!QueryUtils::existsTable($table)) {
                continue;
            }
            $text = array_map(serialize(...), self::fetchRows('SELECT * FROM `' . $table . '`'));
            sort($text);
            $out[$table] = implode("\n", $text);
        }
        return $out;
    }

    /**
     * Core stores log.comments base64 encoded.
     */
    protected static function decodedComment(mixed $stored): string
    {
        $decoded = base64_decode(self::asString($stored), true);
        self::assertIsString($decoded, 'log.comments is base64 encoded');
        return $decoded;
    }

    protected function demoResetEvents(): int
    {
        return self::asInt(QueryUtils::fetchSingleValue("SELECT COUNT(*) AS n FROM log WHERE event = 'demo-reset' AND id > ?", 'n', [$this->resetLogMark]));
    }

    protected function resultOf(DemoResetOutcome $outcome): DemoResetResult
    {
        $result = $outcome->result;
        self::assertNotNull($result, 'the reset produced a result');
        return $result;
    }

    protected static function passwordMatches(string $password, string $hash): bool
    {
        return AuthHash::passwordVerify($password, $hash);
    }

    /**
     * @return array<string, string>
     */
    protected static function decodeMap(?string $json): array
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

    // ---- users ------------------------------------------------------------------------------------------------

    /**
     * @param list<string> $groups
     */
    protected function insertUser(string $username, ?string $info, int $active, string $password, array $groups, int $failCounter = 0): int
    {
        $this->removeUser($username);
        $id = QueryUtils::sqlInsert(
            'INSERT INTO users (username, password, fname, lname, active, authorized, info) VALUES (?, ?, ?, ?, ?, 0, ?)',
            [$username, 'NoLongerUsed', 'Fixture', 'Person', $active, $info]
        );
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO users_secure (id, username, password, last_update_password, login_fail_counter) VALUES (?, ?, ?, NOW(), ?)',
            [$id, $username, (new AuthHashPasswordHasher())->hash($password), $failCounter]
        );
        QueryUtils::sqlStatementThrowException('INSERT INTO `groups` (name, user) VALUES (?, ?)', ['Default', $username]);
        if ($groups !== []) {
            AclExtended::setUserAro($groups, $username, 'Fixture', '', 'Person');
        }
        return $id;
    }

    protected function removeUser(string $username): void
    {
        foreach (QueryUtils::fetchTableColumn('SELECT uuid FROM users WHERE username = ?', 'uuid', [$username]) as $uuid) {
            QueryUtils::sqlStatementThrowException("DELETE FROM uuid_registry WHERE table_name = 'users' AND uuid = ?", [$uuid]);
        }
        foreach (QueryUtils::fetchTableColumn("SELECT id FROM gacl_aro WHERE section_value = 'users' AND value = ?", 'id', [$username]) as $aroId) {
            QueryUtils::sqlStatementThrowException('DELETE FROM gacl_groups_aro_map WHERE aro_id = ?', [$aroId]);
            QueryUtils::sqlStatementThrowException('DELETE FROM gacl_aro WHERE id = ?', [$aroId]);
        }
        QueryUtils::sqlStatementThrowException('DELETE FROM users_secure WHERE username = ?', [$username]);
        QueryUtils::sqlStatementThrowException('DELETE FROM `groups` WHERE `user` = ?', [$username]);
        QueryUtils::sqlStatementThrowException('DELETE FROM users WHERE username = ?', [$username]);
    }

    /**
     * Every row that belongs to the user, in all the tables that hold one, as comparable text.
     *
     * @return array<string, string>
     */
    protected static function userRows(string $username): array
    {
        $out = [];
        $queries = [
            'users' => ['SELECT * FROM users WHERE username = ?', [$username]],
            'users_secure' => ['SELECT * FROM users_secure WHERE username = ?', [$username]],
            'groups' => ['SELECT * FROM `groups` WHERE `user` = ?', [$username]],
            'gacl_aro' => ["SELECT * FROM gacl_aro WHERE section_value = 'users' AND value = ?", [$username]],
            'gacl_groups_aro_map' => ["SELECT m.* FROM gacl_groups_aro_map m JOIN gacl_aro a ON a.id = m.aro_id WHERE a.section_value = 'users' AND a.value = ?", [$username]],
        ];
        foreach ($queries as $name => [$sql, $params]) {
            $text = array_map(serialize(...), self::fetchRows($sql, $params));
            sort($text);
            $out[$name] = implode("\n", $text);
        }
        return $out;
    }

    /**
     * @return list<string>
     */
    protected static function groupTitles(string $username): array
    {
        $titles = AclExtended::aclGetGroupTitles($username);
        $out = is_array($titles) ? array_values(array_filter($titles, is_string(...))) : [];
        sort($out);
        return $out;
    }
}
