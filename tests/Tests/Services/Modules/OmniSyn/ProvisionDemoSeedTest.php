<?php

/**
 * Provisioning step 5 against the real database: synthetic demo codes and patients, only with the opt-in flag,
 * stable and idempotent, never touching an existing patient.
 *
 * Covers plan acceptance criteria 23 to 28.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\OmniSyn;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Modules\OmniSyn\Mapping\BodyAllowList;
use OpenEMR\Modules\OmniSyn\Mapping\PatientAttributeMapper;
use OpenEMR\Modules\OmniSyn\Patient\AgeCalculator;
use OpenEMR\Modules\OmniSyn\Patient\PatientFactsReader;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeClock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

#[Group('omnisyn')]
#[Group('omnisyn-db')]
#[Group('omnisyn-acceptance')]
final class ProvisionDemoSeedTest extends ProvisionDbTestCase
{
    /** @return array<string, string> residency code => the residency text the seeder writes */
    private static function residencyTexts(): array
    {
        return ['SC' => 'Singaporean', 'PR' => 'Permanent Resident', 'EP' => 'Employment Pass', 'MDW' => 'Migrant Domestic Worker'];
    }

    /** @var array<string, array{int, string}> pubpid => age in years, residency code (SC, PR, EP, MDW), from the reference demo database */
    private const PROFILES = [
        'SYN-P01' => [38, 'SC'],
        'SYN-P02' => [32, 'SC'],
        'SYN-P03' => [56, 'SC'],
        'SYN-P04' => [78, 'SC'],
        'SYN-P05' => [68, 'SC'],
        'SYN-P06' => [29, 'SC'],
        'SYN-P07' => [44, 'PR'],
        'SYN-P08' => [41, 'EP'],
        'SYN-P09' => [7, 'SC'],
        'SYN-P10' => [35, 'SC'],
        'SYN-P11' => [72, 'SC'],
        'SYN-P12' => [31, 'MDW'],
        'SYN-P13' => [58, 'SC'],
        'SYN-P14' => [61, 'SC'],
        'SYN-P15' => [44, 'SC'],
        'SYN-P16' => [34, 'SC'],
    ];

    private function seedEnv(string $seed = '1'): void
    {
        $this->setEnv(self::trio(['SEED_DEMO' => $seed]));
    }

    private static function clockAt(string $date): FakeClock
    {
        $timestamp = strtotime($date . ' 12:00:00 UTC');
        self::assertIsInt($timestamp);
        return new FakeClock($timestamp);
    }

    private function wipeDemo(): void
    {
        foreach (QueryUtils::fetchRecords("SELECT pid, uuid FROM patient_data WHERE pubpid LIKE 'SYN-P%'") as $row) {
            QueryUtils::sqlStatementThrowException("DELETE FROM uuid_registry WHERE table_name = 'patient_data' AND uuid = ?", [$row['uuid']]);
            QueryUtils::sqlStatementThrowException('DELETE FROM patient_data WHERE pid = ?', [$row['pid']]);
        }
        QueryUtils::sqlStatementThrowException("DELETE FROM omnisyn_settings WHERE setting_key = 'patient_token_overrides'");
    }

    private static function patientCount(): int
    {
        return self::asInt(QueryUtils::fetchSingleValue('SELECT COUNT(*) AS n FROM patient_data', 'n'));
    }

    private static function codeCount(): int
    {
        return self::asInt(QueryUtils::fetchSingleValue('SELECT COUNT(*) AS n FROM codes', 'n'));
    }

    private static function cpt4Id(): int
    {
        return self::asInt(QueryUtils::fetchSingleValue("SELECT ct_id FROM code_types WHERE ct_key = 'CPT4'", 'ct_id'));
    }

    /**
     * @return array<string, array<string, mixed>> demo patient rows by pubpid
     */
    private static function demoPatients(): array
    {
        $out = [];
        foreach (self::fetchRows("SELECT * FROM patient_data WHERE pubpid LIKE 'SYN-P%' ORDER BY pubpid") as $row) {
            $out[self::asString($row['pubpid'])][] = $row;
        }
        $single = [];
        foreach ($out as $pubpid => $rows) {
            self::assertCount(1, $rows, 'duplicate pubpid ' . $pubpid);
            $single[$pubpid] = $rows[0];
        }
        return $single;
    }

    /**
     * @return array<int, string>
     */
    private static function overrides(): array
    {
        $decoded = json_decode((string) self::setting('patient_token_overrides'), true);
        self::assertIsArray($decoded);
        $out = [];
        foreach ($decoded as $pid => $token) {
            self::assertIsString($token);
            $out[(int) $pid] = $token;
        }
        return $out;
    }

    // ---- 23: opt-in only ------------------------------------------------------------------------------------

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function notExactlyOneProvider(): iterable
    {
        yield 'unset' => [''];
        yield 'zero' => ['0'];
        yield 'true' => ['true'];
        yield 'yes' => ['yes'];
        yield 'two' => ['2'];
        yield 'eleven' => ['11'];
    }

    #[Test]
    #[DataProvider('notExactlyOneProvider')]
    public function withoutTheExactOptInNoCodePatientOrOverrideIsWritten(string $flag): void
    {
        $this->seedEnv($flag);
        $codes = self::codeCount();
        $patients = self::patientCount();

        self::provisioner()->run();

        $this->assertSame($codes, self::codeCount(), 'no codes');
        $this->assertSame($patients, self::patientCount(), 'no patients');
        $this->assertSame([], self::demoPatients());
        $this->assertStringNotContainsString('SYN-P', (string) self::setting('patient_token_overrides'), 'no override');
    }

    // ---- 24: codes ------------------------------------------------------------------------------------------

    #[Test]
    public function theElevenDemoCodesAreWrittenOnceEachUnderTheCpt4TypeId(): void
    {
        $this->seedEnv();
        $cpt4 = self::cpt4Id();

        self::provisioner()->run();

        $rows = self::demoCodeRows();
        $mine = array_values(array_filter($rows, static fn(array $row): bool => self::asInt($row['code_type']) === $cpt4));
        $codes = array_map(static fn(array $row): string => self::asString($row['code']), $mine);
        sort($codes);
        $expected = self::DEMO_CODES;
        sort($expected);
        $this->assertSame($expected, $codes, 'exactly one row per demo code');
        foreach ($mine as $row) {
            $this->assertSame(1, self::asInt($row['active']));
            $this->assertSame('OmniSyn demo code ' . self::asString($row['code']), $row['code_text']);
        }
    }

    #[Test]
    public function aPreExistingCodeOfTheSameTypeIsNeitherDuplicatedNorChanged(): void
    {
        $this->seedEnv();
        $cpt4 = self::cpt4Id();
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO codes (code, code_type, code_text, active) VALUES ('1B', ?, 'Pre-existing text', 1)",
            [$cpt4]
        );

        self::provisioner()->run();

        $rows = self::fetchRows("SELECT code, code_text FROM codes WHERE code = '1B' AND code_type = ?", [$cpt4]);
        $this->assertCount(1, $rows);
        $this->assertSame('Pre-existing text', $rows[0]['code_text']);
        $this->assertCount(1, self::fetchRows("SELECT code FROM codes WHERE code = '2B' AND code_type = ?", [$cpt4]), 'the others are still added');
    }

    #[Test]
    public function withoutACpt4TypeNoCodesAreWrittenAndTheReportSaysSkipped(): void
    {
        $this->seedEnv();
        QueryUtils::sqlStatementThrowException("DELETE FROM code_types WHERE ct_key = 'CPT4'");
        $codes = self::codeCount();

        $report = self::provisioner()->run();

        // Only the HCPCS service codes are written: the CPT4 band and procedure codes need the missing type.
        $this->assertSame($codes + count(self::catalogueRows('services.json')), self::codeCount(), 'no CPT4 code rows written');
        $this->assertStringContainsString('Skipped', print_r($report, true), 'the report names the skip');
    }

    // ---- reserved residency field ---------------------------------------------------------------------------

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function reservedColumnProvider(): iterable
    {
        foreach (['pubpid', 'fname', 'lname', 'DOB', 'sex', 'pid', 'uuid', 'date', 'regdate', 'active'] as $column) {
            yield $column => [$column];
        }
        yield 'dob lower case' => ['dob'];
        yield 'FNAME upper case' => ['FNAME'];
        yield 'Lname mixed case' => ['Lname'];
        yield 'Sex mixed case' => ['Sex'];
        yield 'REGDATE upper case' => ['REGDATE'];
    }

    #[Test]
    #[DataProvider('reservedColumnProvider')]
    public function aResidencyFieldTheDemoInsertSetsItselfSkipsStepFiveAndWritesNothing(string $field): void
    {
        $this->setEnv(self::trio(['SEED_DEMO' => '1', 'RESIDENCY_FIELD' => $field]));
        QueryUtils::sqlStatementThrowException('DELETE FROM omnisyn_settings');
        $codes = self::codeCount();
        $patients = self::patientCount();

        $report = self::provisioner()->run();

        $this->assertStringContainsString('patients_residency_field_is_reserved_column', print_r($report, true), 'the skip is named');
        $this->assertStringContainsString('Skipped', print_r($report, true));
        $this->assertSame($codes, self::codeCount(), 'no demo codes');
        $this->assertSame([], self::demoCodeRows(), 'no demo code rows of any type');
        $this->assertSame($patients, self::patientCount(), 'no patients');
        $this->assertSame([], self::demoPatients());
        $this->assertStringNotContainsString('SYN-P', (string) self::setting('patient_token_overrides'), 'no token overrides');
    }

    #[Test]
    public function aNormalResidencyFieldStillSeeds(): void
    {
        $this->setEnv(self::trio(['SEED_DEMO' => '1', 'RESIDENCY_FIELD' => self::FIELD]));
        QueryUtils::sqlStatementThrowException('DELETE FROM omnisyn_settings');

        $report = self::provisioner()->run();

        $this->assertStringNotContainsString('patients_residency_field_is_reserved_column', print_r($report, true));
        $this->assertCount(16, self::demoPatients());
        $this->assertNotSame([], self::demoCodeRows());
        $this->assertStringContainsString('SYN-P01', (string) self::setting('patient_token_overrides'));
    }

    // ---- 25: patients ---------------------------------------------------------------------------------------

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function runDatesProvider(): iterable
    {
        yield 'ordinary day' => ['2026-12-12'];
        yield 'leap day' => ['2028-02-29'];
        yield 'day after a non-leap february' => ['2027-03-01'];
        yield 'last day of february' => ['2027-02-28'];
        yield 'leap day 2024' => ['2024-02-29'];
        yield 'a birthday date' => ['2026-06-15'];
        yield 'new year' => ['2027-01-01'];
    }

    #[Test]
    #[DataProvider('runDatesProvider')]
    public function theSixteenPatientsHaveTheBriefedAgesAndMapToTheRightResidency(string $date): void
    {
        $this->seedEnv();
        $this->wipeDemo();
        $clock = self::clockAt($date);

        self::provisioner($clock)->run();

        $patients = self::demoPatients();
        $this->assertSame(array_keys(self::PROFILES), array_keys($patients), 'one patient per pubpid');
        $age = new AgeCalculator($clock);
        $residencyMap = json_decode((string) self::setting('residency_map'), true);
        $this->assertIsArray($residencyMap);
        $mapperMap = [];
        foreach ($residencyMap as $text => $code) {
            $this->assertIsString($code);
            $mapperMap[(string) $text] = $code;
        }
        $mapper = new PatientAttributeMapper($age, new BodyAllowList(), self::FIELD, $mapperMap);
        $reader = new PatientFactsReader();
        QueryUtils::clearSchemaCache();

        foreach (self::PROFILES as $pubpid => [$years, $residencyCode]) {
            $row = $patients[$pubpid];
            $this->assertSame($years, $age->years(self::asString($row['DOB'])), $pubpid . ' age on ' . $date);
            $this->assertSame(self::residencyTexts()[$residencyCode] ?? null, $row[self::FIELD], $pubpid . ' residency text');
            $facts = $reader->read(self::asInt($row['pid']), self::FIELD);
            $this->assertNotNull($facts, $pubpid);
            $result = $mapper->map($facts);
            $this->assertNull($result->issue, $pubpid . ' has no setup issue (residency text ' . self::asString($row[self::FIELD]) . ')');
            $this->assertSame(['age' => $years, 'residency' => $residencyCode], $result->body, $pubpid . ' request body');
        }
    }

    // ---- 26: overrides --------------------------------------------------------------------------------------

    #[Test]
    public function everyDemoPatientGetsItsPubpidAsTheTokenOverride(): void
    {
        $this->seedEnv();

        self::provisioner()->run();

        $overrides = self::overrides();
        foreach (self::demoPatients() as $pubpid => $row) {
            $this->assertSame($pubpid, $overrides[self::asInt($row['pid'])] ?? null, 'override for ' . $pubpid);
        }
    }

    #[Test]
    public function existingOverridesAreKeptAndAnAdminTokenForADemoPidIsNotReplaced(): void
    {
        $this->seedEnv();
        QueryUtils::sqlStatementThrowException('DELETE FROM omnisyn_settings');
        self::writeSetting('patient_token_overrides', '{"4242424":"SYN-ZZ99"}');
        self::provisioner()->run();
        $patients = self::demoPatients();
        $p03 = self::asInt($patients['SYN-P03']['pid']);
        $overrides = self::overrides();
        $this->assertSame('SYN-ZZ99', $overrides[4242424] ?? null, 'an override for another pid survives the first seed');
        $overrides[$p03] = 'OEMR-CUSTOM';
        self::writeSetting('patient_token_overrides', json_encode($overrides, JSON_THROW_ON_ERROR));

        self::provisioner()->run();

        $after = self::overrides();
        $this->assertSame('OEMR-CUSTOM', $after[$p03] ?? null, 'a different token for a demo pid is unchanged');
        $this->assertSame('SYN-ZZ99', $after[4242424] ?? null);
        $this->assertSame('SYN-P01', $after[self::asInt($patients['SYN-P01']['pid'])] ?? null);
    }

    // ---- 27: idempotency ------------------------------------------------------------------------------------

    #[Test]
    public function aSecondRunChangesNothingInCodesPatientsOrSettings(): void
    {
        $this->seedEnv();
        $clock = self::clockAt('2026-12-12');
        self::provisioner($clock)->run();
        $before = [
            'codes' => self::demoCodeRows(),
            'patients' => self::demoPatients(),
            'patient_count' => self::patientCount(),
            'code_count' => self::codeCount(),
            'settings' => self::dump(['omnisyn_settings']),
        ];

        self::provisioner($clock)->run();

        $this->assertSame($before['codes'], self::demoCodeRows());
        $this->assertSame($before['patients'], self::demoPatients(), 'no duplicate pubpid, no changed row');
        $this->assertSame($before['patient_count'], self::patientCount());
        $this->assertSame($before['code_count'], self::codeCount());
        $this->assertSame($before['settings'], self::dump(['omnisyn_settings']));
    }

    #[Test]
    public function anExistingPatientWithADemoPubpidIsNeverModified(): void
    {
        $this->seedEnv();
        $this->addColumn();
        $uuid = (new UuidRegistry(['table_name' => 'patient_data']))->createUuid();
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO patient_data (pid, uuid, pubpid, fname, lname, DOB, sex) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [9_400_031, $uuid, 'SYN-P01', 'Existing', 'Person', '1970-01-01', 'Male']
        );
        $before = self::fetchRows("SELECT * FROM patient_data WHERE pubpid = 'SYN-P01'");

        self::provisioner()->run();

        $this->assertSame($before, self::fetchRows("SELECT * FROM patient_data WHERE pubpid = 'SYN-P01'"), 'the existing patient is untouched');
        $this->assertCount(1, self::fetchRows("SELECT pid FROM patient_data WHERE pubpid = 'SYN-P01'"), 'no second SYN-P01');
        $this->assertCount(16, self::demoPatients());
    }

    // ---- 28: synthetic only ---------------------------------------------------------------------------------

    #[Test]
    public function onlyTheSyntheticNameIdentifierBirthDateSexAndResidencyAreSet(): void
    {
        $this->seedEnv();
        self::provisioner()->run();
        $uuid = (new UuidRegistry(['table_name' => 'patient_data']))->createUuid();
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO patient_data (pid, uuid, pubpid) VALUES (?, ?, ?)',
            [9_400_032, $uuid, 'baseline-default-row']
        );
        $baselines = self::fetchRows('SELECT * FROM patient_data WHERE pid = 9400032');
        $this->assertCount(1, $baselines);
        $baseline = $baselines[0];
        $allowed = ['fname', 'lname', 'pubpid', 'DOB', 'sex', self::FIELD, 'id', 'pid', 'uuid', 'date', 'regdate', 'created_by', 'updated_by', 'last_updated'];

        foreach (self::demoPatients() as $pubpid => $row) {
            $this->assertSame('Synthetic', $row['fname'], $pubpid);
            $this->assertSame(substr($pubpid, 4), $row['lname'], $pubpid . ' last name is the profile code');
            foreach ($row as $column => $value) {
                if (in_array($column, $allowed, true)) {
                    continue;
                }
                $this->assertSame($baseline[$column] ?? null, $value, $pubpid . '.' . $column . ' is set beyond the synthetic fields');
            }
        }
    }
}
