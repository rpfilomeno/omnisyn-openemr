<?php

/**
 * Base for the OmniSyn provisioning DB tests. Backs up every table the provisioner can touch and restores it, removes
 * patients the test created, restores the process environment, and drops the patient_data column the test created.
 *
 * The environment is real process environment (putenv): the production reader is the only env seam, so the
 * tests drive the composition root, ServiceFactory::provisioner(), exactly as the CLI does.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\OmniSyn;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Modules\OmniSyn\Provision\EnvVar;
use OpenEMR\Modules\OmniSyn\Provision\Provisioner;
use OpenEMR\Modules\OmniSyn\ServiceFactory;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeClock;
use Psr\Clock\ClockInterface;

abstract class ProvisionDbTestCase extends OmniSynDbTestCase
{
    protected const MODULE = 'oe-module-omnisyn';
    protected const FIELD = 'citizenship';

    /** Obviously fake; matches nothing real. */
    protected const URL = 'https://omnisyn.example.test';
    protected const INTEGRATION_ID = 'synthetic-integration-0001';
    protected const KEY = 'test-key-DO-NOT-USE-0001';

    /** @var list<string> the superbill categories the code lists add */
    protected const SUPERBILL_OPTIONS = ['omn_tosp', 'omn_svc'];

    /** @var list<string> */
    protected const DEMO_CODES = ['1B', '1C', '2B', '2C', '3A', '3B', '4A', '5A', '5B', '7C', 'MSP'];

    /** @var list<string> tables restored in full after each test */
    private const SNAPSHOT_TABLES = [
        'modules',
        'module_acl_sections',
        'background_services',
        'omnisyn_settings',
        'omnisyn_outbox',
        'omnisyn_circuit',
        'omnisyn_patient_sync',
        'layout_options',
        'code_types',
    ];

    /** @var array<string, list<array<string, mixed>>> */
    private array $tableBackup = [];

    /** @var list<array<string, mixed>> */
    private array $codesBackup = [];

    /** @var list<array<string, mixed>> prices of the codes in $codesBackup */
    private array $pricesBackup = [];

    /** @var list<array<string, mixed>> */
    private array $diagnosisBackup = [];

    /** @var list<array<string, mixed>> */
    private array $superbillBackup = [];

    /** @var array<string, string|false> */
    private array $envBackup = [];

    /** @var list<int> */
    private array $pidsBefore = [];

    private bool $hadColumn = false;

    private bool $previousEncryptionFlag = false;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (EnvVar::cases() as $case) {
            $this->envBackup[$case->value] = getenv($case->value);
        }
        $this->clearEnv();
        $bag = OEGlobalsBag::getInstance();
        $this->previousEncryptionFlag = $bag->getBoolean('database_encryption');
        $bag->set('database_encryption', true);
        ServiceContainer::reset();

        foreach (self::SNAPSHOT_TABLES as $table) {
            $this->tableBackup[$table] = self::backupTable($table);
        }
        // The code lists of the demo seed are written by a SEED_DEMO=1 run: the rows a test finds before it runs are
        // saved by identity (code string, diagnosis code, option id) and put back, everything else it adds is removed.
        $this->codesBackup = self::fetchRows('SELECT * FROM codes WHERE code IN (' . $this->codePlaceholders() . ')', $this->seededCodes());
        $this->pricesBackup = self::pricesOf($this->codesBackup);
        $this->diagnosisBackup = QueryUtils::existsTable('icd10_dx_order_code')
            ? self::fetchRows('SELECT * FROM icd10_dx_order_code WHERE formatted_dx_code IN (' . $this->diagnosisPlaceholders() . ')', self::catalogueDiagnosisCodes())
            : [];
        $this->superbillBackup = self::fetchRows("SELECT * FROM list_options WHERE list_id = 'superbill' AND option_id IN (" . $this->superbillPlaceholders() . ')', self::SUPERBILL_OPTIONS);
        $this->pidsBefore = array_map(self::asInt(...), QueryUtils::fetchTableColumn('SELECT pid FROM patient_data', 'pid'));
        $this->hadColumn = $this->columnExists();
        // Demo patients that already exist (a provisioned dev stack) are parked under another pubpid for the test.
        QueryUtils::sqlStatementThrowException("UPDATE patient_data SET pubpid = CONCAT('hold-', pubpid) WHERE pubpid LIKE 'SYN-P%'");
    }

    protected function tearDown(): void
    {
        $this->clearEnv();
        foreach ($this->envBackup as $name => $value) {
            if ($value !== false) {
                putenv($name . '=' . $value);
            }
        }
        $this->envBackup = [];

        // The tables may have been dropped by the test (a fresh-install scenario); recreate them before restoring rows.
        self::installTableSql();
        foreach ($this->tableBackup as $table => $rows) {
            self::restoreTable($table, $rows);
        }
        $this->tableBackup = [];
        $this->removeSeededCodeLists();
        self::insertRows('codes', $this->codesBackup);
        self::insertRows('prices', $this->pricesBackup);
        if (QueryUtils::existsTable('icd10_dx_order_code')) {
            self::insertRows('icd10_dx_order_code', $this->diagnosisBackup);
        }
        self::insertRows('list_options', $this->superbillBackup);
        $this->pricesBackup = [];
        $this->diagnosisBackup = [];
        $this->superbillBackup = [];
        $this->codesBackup = [];
        $this->deletePatientsCreatedSince();
        QueryUtils::sqlStatementThrowException("UPDATE patient_data SET pubpid = SUBSTRING(pubpid, 6) WHERE pubpid LIKE 'hold-SYN-P%'");

        $has = $this->columnExists();
        // Observed: repeatedly adding and dropping patient_data.citizenship eventually fails with 'Row size too large'
        // on the next drop. The suspected cause (unconfirmed) is that an instant DROP COLUMN keeps dropped-column
        // metadata until patient_data hits the row-size limit. ALGORITHM=COPY rebuilds the table, so the schema is
        // restored exactly.
        if ($has && !$this->hadColumn) {
            QueryUtils::sqlStatementThrowException('ALTER TABLE patient_data DROP COLUMN `' . self::FIELD . '`, ALGORITHM=COPY');
        } elseif (!$has && $this->hadColumn) {
            QueryUtils::sqlStatementThrowException('ALTER TABLE patient_data ADD COLUMN `' . self::FIELD . '` TEXT');
        }
        QueryUtils::clearSchemaCache();
        OEGlobalsBag::getInstance()->set('database_encryption', $this->previousEncryptionFlag);
        ServiceContainer::reset();
        parent::tearDown();
    }

    private function codePlaceholders(): string
    {
        return implode(', ', array_fill(0, count($this->seededCodes()), '?'));
    }

    private function diagnosisPlaceholders(): string
    {
        return implode(', ', array_fill(0, count(self::catalogueDiagnosisCodes()), '?'));
    }

    private function superbillPlaceholders(): string
    {
        return implode(', ', array_fill(0, count(self::SUPERBILL_OPTIONS), '?'));
    }

    /**
     * Removes every row a SEED_DEMO=1 run writes for the code lists: the band codes, the catalogue codes, the prices of
     * all of them, the catalogue diagnoses and the two superbill options.
     */
    protected function removeSeededCodeLists(): void
    {
        $ids = array_map(
            self::asInt(...),
            QueryUtils::fetchTableColumn('SELECT id FROM codes WHERE code IN (' . $this->codePlaceholders() . ')', 'id', $this->seededCodes())
        );
        foreach (array_chunk($ids, 500) as $chunk) {
            QueryUtils::sqlStatementThrowException('DELETE FROM prices WHERE pr_id IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')', array_map(strval(...), $chunk));
        }
        QueryUtils::sqlStatementThrowException('DELETE FROM codes WHERE code IN (' . $this->codePlaceholders() . ')', $this->seededCodes());
        if (QueryUtils::existsTable('icd10_dx_order_code')) {
            QueryUtils::sqlStatementThrowException('DELETE FROM icd10_dx_order_code WHERE formatted_dx_code IN (' . $this->diagnosisPlaceholders() . ')', self::catalogueDiagnosisCodes());
        }
        QueryUtils::sqlStatementThrowException("DELETE FROM list_options WHERE list_id = 'superbill' AND option_id IN (" . $this->superbillPlaceholders() . ')', self::SUPERBILL_OPTIONS);
    }

    /**
     * @param list<array<string, mixed>> $codes
     * @return list<array<string, mixed>> the prices of these code rows
     */
    private static function pricesOf(array $codes): array
    {
        $ids = array_map(static fn (array $row): string => self::asString($row['id']), $codes);
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $out = [...$out, ...self::fetchRows('SELECT * FROM prices WHERE pr_id IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')', $chunk)];
        }
        return $out;
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private static function insertRows(string $table, array $rows): void
    {
        foreach ($rows as $row) {
            $columns = array_map(static fn (int|string $name): string => '`' . $name . '`', array_keys($row));
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO `' . $table . '` (' . implode(', ', $columns) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')',
                array_values($row)
            );
        }
    }

    /**
     * @return list<string> the band codes and every code of the shipped code lists
     */
    protected function seededCodes(): array
    {
        return [...self::DEMO_CODES, ...self::catalogueCodes()];
    }

    /**
     * @return list<string> every code of the shipped procedure and service lists
     */
    protected static function catalogueCodes(): array
    {
        $codes = [];
        foreach (['tosp.json', 'services.json'] as $file) {
            foreach (self::catalogueRows($file) as $row) {
                $codes[] = self::asString($row['code'] ?? null);
            }
        }
        return $codes;
    }

    /**
     * @return list<string> the formatted code of every shipped diagnosis
     */
    protected static function catalogueDiagnosisCodes(): array
    {
        return array_map(static fn (array $row): string => self::asString($row['formatted'] ?? null), self::catalogueRows('icd10.json'));
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected static function catalogueRows(string $file): array
    {
        $decoded = json_decode((string) file_get_contents(self::moduleDir() . '/data/catalogue/' . $file), true, 8, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        $rows = [];
        foreach ($decoded as $row) {
            self::assertIsArray($row);
            $typed = [];
            foreach ($row as $key => $value) {
                $typed[(string) $key] = $value;
            }
            $rows[] = $typed;
        }
        return $rows;
    }

    private function deletePatientsCreatedSince(): void
    {
        foreach (QueryUtils::fetchRecords('SELECT pid, uuid FROM patient_data') as $row) {
            $pid = self::asInt($row['pid']);
            if (in_array($pid, $this->pidsBefore, true)) {
                continue;
            }
            QueryUtils::sqlStatementThrowException("DELETE FROM uuid_registry WHERE table_name = 'patient_data' AND uuid = ?", [$row['uuid']]);
            QueryUtils::sqlStatementThrowException('DELETE FROM patient_data WHERE pid = ?', [$pid]);
            QueryUtils::sqlStatementThrowException('DELETE FROM history_data WHERE pid = ?', [$pid]);
        }
        $this->pidsBefore = [];
    }

    // ---- environment ----------------------------------------------------------------------------------------

    protected static function envName(string $case): string
    {
        $found = constant(EnvVar::class . '::' . $case);
        self::assertInstanceOf(EnvVar::class, $found);
        return $found->value;
    }

    protected function clearEnv(): void
    {
        foreach (EnvVar::cases() as $case) {
            putenv($case->value);
        }
    }

    /**
     * Replaces the OMNISYN_* environment with exactly these variables (keys are EnvVar case names).
     *
     * @param array<string, string> $byCase
     */
    protected function setEnv(array $byCase): void
    {
        $this->clearEnv();
        foreach ($byCase as $case => $value) {
            putenv(self::envName($case) . '=' . $value);
        }
    }

    /**
     * @param array<string, string> $extra
     * @return array<string, string>
     */
    protected static function trio(array $extra = []): array
    {
        return $extra + [
            'BASE_URL' => self::URL,
            'INTEGRATION_ID' => self::INTEGRATION_ID,
            'INTEGRATION_KEY' => self::KEY,
        ];
    }

    protected static function provisioner(?ClockInterface $clock = null): Provisioner
    {
        return (new ServiceFactory(clock: $clock ?? new FakeClock()))->provisioner();
    }

    // ---- state helpers --------------------------------------------------------------------------------------

    /**
     * A database value that must be text or a number, as a string.
     */
    protected static function asString(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        self::assertIsInt($value, 'a text or integer column value');
        return (string) $value;
    }

    protected static function setting(string $key): ?string
    {
        $value = QueryUtils::fetchSingleValue('SELECT setting_value FROM omnisyn_settings WHERE setting_key = ?', 'setting_value', [$key]);
        return is_string($value) ? $value : null;
    }

    protected static function writeSetting(string $key, string $value): void
    {
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO omnisyn_settings (setting_key, setting_value, is_encrypted) VALUES (?, ?, 0) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)',
            [$key, $value]
        );
    }

    /**
     * Row dumps of the tables a provisioning run can touch, for "run twice" comparisons.
     *
     * @param list<string> $tables
     * @return array<string, list<array<string, mixed>>>
     */
    protected static function dump(array $tables): array
    {
        $orderBy = [
            'modules' => 'mod_id',
            'module_acl_sections' => 'section_id, module_id',
            'background_services' => 'name',
            'omnisyn_settings' => 'setting_key',
            'layout_options' => 'form_id, field_id, seq',
            'codes' => 'code_type, code, code_text',
            'patient_data' => 'pid',
        ];
        $out = [];
        foreach ($tables as $table) {
            $out[$table] = self::fetchRows('SELECT * FROM `' . $table . '` ORDER BY ' . $orderBy[$table]);
        }
        return $out;
    }

    /**
     * @return array<string, mixed>|null the modules row of this module
     */
    protected static function moduleRow(): ?array
    {
        $rows = self::fetchRows('SELECT * FROM modules WHERE mod_directory = ?', [self::MODULE]);
        return $rows[0] ?? null;
    }

    protected static function backgroundActive(): int
    {
        return self::asInt(QueryUtils::fetchSingleValue('SELECT active FROM background_services WHERE name = ?', 'active', [self::SERVICE_NAME]));
    }

    protected function columnExists(): bool
    {
        return self::fetchRows("SHOW COLUMNS FROM patient_data LIKE '" . self::FIELD . "'") !== [];
    }

    protected function dropColumn(): void
    {
        // Observed: repeatedly adding and dropping patient_data.citizenship eventually fails with 'Row size too large'
        // on the next drop. The suspected cause (unconfirmed) is that an instant DROP COLUMN keeps dropped-column
        // metadata until patient_data hits the row-size limit. ALGORITHM=COPY rebuilds the table, so the schema is
        // restored exactly.
        if ($this->columnExists()) {
            QueryUtils::sqlStatementThrowException('ALTER TABLE patient_data DROP COLUMN `' . self::FIELD . '`, ALGORITHM=COPY');
        }
        QueryUtils::clearSchemaCache();
    }

    protected function addColumn(): void
    {
        if (!$this->columnExists()) {
            QueryUtils::sqlStatementThrowException('ALTER TABLE patient_data ADD COLUMN `' . self::FIELD . '` TEXT');
        }
        QueryUtils::clearSchemaCache();
    }

    protected function deleteLayoutRow(): void
    {
        QueryUtils::sqlStatementThrowException("DELETE FROM layout_options WHERE form_id = 'DEM' AND field_id = ?", [self::FIELD]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected static function layoutRows(): array
    {
        return self::fetchRows("SELECT * FROM layout_options WHERE form_id = 'DEM' AND field_id = ?", [self::FIELD]);
    }

    /**
     * Back to a stock database as far as step 3 is concerned: no column, no layout row.
     */
    protected function stockLayout(): void
    {
        $this->dropColumn();
        $this->deleteLayoutRow();
    }

    /**
     * A fresh-install state for step 1: no module row, no ACL section, no module tables, no background service.
     */
    protected function uninstallModule(): void
    {
        $row = self::moduleRow();
        if ($row !== null) {
            QueryUtils::sqlStatementThrowException('DELETE FROM module_acl_sections WHERE module_id = ?', [$row['mod_id']]);
        }
        QueryUtils::sqlStatementThrowException('DELETE FROM modules WHERE mod_directory = ?', [self::MODULE]);
        self::runCleanupSql();
    }

    /**
     * The sql_version the module manager records: "major.minor.patch" from the module's version.php.
     */
    protected static function moduleDatabaseVersion(): string
    {
        $text = (string) file_get_contents(self::moduleDir() . '/version.php');
        $parts = [];
        foreach (['v_major', 'v_minor', 'v_patch'] as $name) {
            self::assertSame(1, preg_match('/\$' . $name . "\\s*=\\s*'(\\d+)'\\s*;/", $text, $m), $name);
            $parts[] = $m[1];
        }
        return implode('.', $parts);
    }

    /**
     * @return list<array<string, mixed>> the demo code rows, any type
     */
    protected static function demoCodeRows(): array
    {
        return self::fetchRows(
            'SELECT code, code_type, code_text, active FROM codes WHERE code IN (' . implode(', ', array_fill(0, count(self::DEMO_CODES), '?')) . ') ORDER BY code_type, code',
            self::DEMO_CODES
        );
    }
}
