<?php

/**
 * Plan all-48-scenarios, criteria 1 to 5 and 7: the demo data offers every testable workbook scenario (47 of 48, S41 is
 * refused by design), each entry reproduces the engine fixture payload, and the README coverage table says so.
 *
 * The values below are copied from the plan (section 2.4) and from the engine fixture scenarios_43.json
 * (payload and expect.s). They are the contract: a failing row is a finding, never a reason to edit the row.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance;

require_once dirname(__DIR__) . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Demo\DemoScenarios;
use OpenEMR\Modules\OmniSyn\Mapping\ClerkFieldCatalog;
use OpenEMR\Modules\OmniSyn\Provision\DemoPatients;
use OpenEMR\Modules\OmniSyn\Web\ResultPresenter;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Demo\CollectingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class AllScenariosDataTest extends TestCase
{
    private const MODULE = '/interface/modules/custom_modules/oe-module-omnisyn';

    /** The as-of date of the walkthrough; the fixture dates S29 with it. */
    private const AS_OF = '2026-11-27';

    /** Scenarios of the file that are not workbook ids. */
    private const PRESETS = ['ERR-15', 'ERR-18', 'ERR-25', 'UNPRICED'];

    /** The only workbook id the module cannot express: identity in the payload is refused (BodyAllowList, PHI guard). */
    private const NOT_TESTABLE = 'S41';

    /** Ids allowed to leave the claim type empty (plan 3.5; 6.1 may add S05, which then needs a plan change). */
    private const BLANK_CLAIM_TYPE = ['S18'];

    /** The 27 ids added by this plan. */
    private const NEW_IDS = [
        'S04', 'S05', 'S06', 'S07', 'S09', 'S11', 'S13', 'S14', 'S15', 'S16', 'S17', 'S19', 'S20', 'S21', 'S23', 'S24',
        'S27', 'S28', 'S29', 'S30', 'S32', 'S42', 'S43', 'S45', 'S46', 'S47', 'S48',
    ];

    /**
     * Status the engine fixture asserts (expect.s) for every dropdown scenario of the workbook. Where this differs from
     * the workbook text (S05, S06, S22, S27 ...) the fixture is what OmniSyn answers; the live run compares to it.
     *
     * @var array<string, string>
     */
    private const FIXTURE_STATUS = [
        'S01' => 'CLEARED', 'S02' => 'BLOCKED', 'S03' => 'ADVISORY', 'S04' => 'CLEARED', 'S05' => 'CLEARED',
        'S06' => 'CLEARED', 'S07' => 'ADVISORY', 'S08' => 'BLOCKED', 'S09' => 'CLEARED', 'S10' => 'ADVISORY',
        'S11' => 'ADVISORY', 'S12' => 'CLEARED', 'S13' => 'ADVISORY', 'S14' => 'CLEARED', 'S15' => 'ADVISORY',
        'S16' => 'ADVISORY', 'S17' => 'ADVISORY', 'S18' => 'STATUTORY_OVERRIDE', 'S19' => 'CLEARED', 'S20' => 'ADVISORY',
        'S21' => 'ADVISORY', 'S22' => 'CLEARED', 'S23' => 'CLEARED', 'S24' => 'ADVISORY', 'S25' => 'ADVISORY',
        'S26' => 'CLEARED', 'S27' => 'CLEARED', 'S28' => 'ADVISORY', 'S29' => 'ADVISORY', 'S30' => 'ADVISORY',
        'S31' => 'ADVISORY', 'S32' => 'CLEARED', 'S33' => 'CLEARED', 'S34' => 'BLOCKED', 'S35' => 'CLEARED',
        'S36' => 'ADVISORY', 'S37' => 'ADVISORY', 'S38' => 'REFERRED', 'S39' => 'REFERRED', 'S40' => 'ADVISORY',
        'S42' => 'ADVISORY', 'S43' => 'CLEARED', 'S44' => 'CLEARED', 'S45' => 'ADVISORY', 'S46' => 'CLEARED',
        'S47' => 'ADVISORY', 'S48' => 'ADVISORY',
    ];

    /**
     * The fixture payload of every dropdown workbook scenario, as the module must reproduce it:
     * patient, tosp_codes (null: none), care_setting (null: the fixture sends none), claim_type (null: the fixture sends
     * none), gross_sgd (null: the fixture sends line items instead), and the clerk extras as typed text.
     * Payload keys the module cannot send (service_date, primary_diagnosis, drug_name, cancer_type) are left out.
     *
     * @var array<string, array{string, list<string>|null, string|null, string|null, string|null, array<string, string>}>
     */
    private const FIXTURE_PAYLOAD = [
        'S01' => ['SYN-P01', ['1B'], 'DAY_SURGERY', null, '2200', []],
        'S02' => ['SYN-P01', ['2C'], 'DAY_SURGERY', null, '1600', ['screening' => 'true']],
        'S03' => ['SYN-P01', ['2C', '3A'], 'DAY_SURGERY', null, '4800', []],
        'S04' => ['SYN-P01', ['4A'], 'DAY_SURGERY', null, '5500', []],
        'S05' => ['SYN-P01', ['3A'], 'INPATIENT', null, '6800', []],
        'S06' => ['SYN-P01', ['4A'], 'DAY_SURGERY', null, '8900', ['panel_specialist' => 'true']],
        'S07' => ['SYN-P01', ['MSP'], 'DAY_SURGERY', null, '1100', []],
        'S08' => ['SYN-P09', ['3B'], 'DAY_SURGERY', null, '6200', []],
        'S09' => ['SYN-P03', null, null, null, '135', ['scheme' => 'CDMP', 'cdmp_chronicity' => 'COMPLEX']],
        'S10' => ['SYN-P03', null, null, null, '110', ['scheme' => 'CDMP', 'cdmp_chronicity' => 'SINGLE', 'at_enrolled_clinic' => 'false']],
        'S11' => ['SYN-P03', null, null, null, '420', ['scheme' => 'CDMP', 'cdmp_chronicity' => 'COMPLEX']],
        'S12' => ['SYN-P05', null, null, 'SOC_OUTPATIENT', '580', ['referral' => 'POLYCLINIC', 'service' => 'SCAN']],
        'S13' => ['SYN-P02', null, null, 'SOC_OUTPATIENT', '85', ['referral' => 'POLYCLINIC', 'scan_type' => 'PLAIN_XRAY']],
        'S14' => ['SYN-P04', null, null, 'SOC_OUTPATIENT', '240', ['referral' => 'POLYCLINIC']],
        'S15' => ['SYN-P04', null, null, 'SOC_OUTPATIENT', '210', ['referral' => 'POLYCLINIC', 'named_doctor' => 'true']],
        'S16' => ['SYN-P07', null, null, 'SOC_OUTPATIENT', '210', ['referral' => 'PRIVATE_GP_NON_CHAS']],
        'S17' => ['SYN-P08', null, null, 'ACUTE_GP', '65', ['scheme' => 'CDMP']],
        'S18' => ['SYN-P06', ['5A'], 'DAY_SURGERY', null, '3800', []],
        'S19' => ['SYN-P01', null, null, 'PERSONAL_ACCIDENT', '480', ['accident_flag' => 'NON_WORKPLACE', 'days_since_accident' => '1']],
        'S20' => ['SYN-P01', null, null, 'PERSONAL_ACCIDENT', '350', ['accident_flag' => 'NON_WORKPLACE', 'days_since_accident' => '10']],
        'S21' => ['SYN-P03', ['3B', '2B'], 'DAY_SURGERY', null, '6500', []],
        'S22' => ['SYN-P01', ['2B'], 'DAY_SURGERY', null, '6200', []],
        'S23' => ['SYN-P12', ['3B'], 'INPATIENT', 'WORK_INJURY', '22000', ['accident_flag' => 'WORKPLACE', 'accident_status' => 'CONFIRMED']],
        'S24' => ['SYN-P11', null, null, 'SOC_OUTPATIENT', '240', ['referral' => 'POLYCLINIC']],
        'S25' => ['SYN-P03', ['4A'], 'DAY_SURGERY', null, '5200', ['exclusion' => 'true']],
        'S26' => ['SYN-P01', ['3B'], 'DAY_SURGERY', null, '8750', []],
        'S27' => ['SYN-P07', ['4A'], 'DAY_SURGERY', null, '5500', []],
        'S28' => ['SYN-P03', ['2B', '1B'], 'DAY_SURGERY', null, '4200', []],
        'S29' => ['SYN-P05', ['1C'], 'DAY_SURGERY', null, '1600', ['screening' => 'true']],
        'S30' => ['SYN-P13', ['5B'], 'DAY_SURGERY', null, '22000', []],
        'S31' => ['SYN-P14', null, 'OUTPATIENT', 'ONCOLOGY', null, []],
        'S32' => ['SYN-P14', null, null, 'COB', '5200', ['service_class' => 'SPECIALIST']],
        'S33' => ['SYN-P15', null, null, 'PRE_POST', '640', ['admission_token' => 'OMN-EP-ADM-2026-001']],
        'S34' => ['SYN-P06', null, null, 'WORK_INJURY', '450', ['accident_ref' => 'WICA-P06-WRIST', 'accident_status' => 'UNCONFIRMED']],
        'S35' => ['SYN-P06', null, null, 'WORK_INJURY', '450', ['accident_ref' => 'WICA-P06-WRIST', 'accident_status' => 'CONFIRMED', 'mc_days' => '5', 'light_duty_days' => '7']],
        'S36' => ['SYN-P06', null, null, 'WORK_INJURY', '5000', ['accident_ref' => 'WICA-P06-CAP', 'accident_status' => 'CONFIRMED']],
        'S37' => ['SYN-P06', null, null, 'WORK_INJURY', '3200', ['accident_ref' => 'WICA-P06-WINDOW', 'accident_status' => 'CONFIRMED']],
        'S38' => ['SYN-P06', null, null, 'WORK_INJURY', '800', ['accident_ref' => 'WICA-P06-DISPUTED']],
        'S39' => ['SYN-P06', null, null, 'WORK_INJURY', '250', ['accident_ref' => 'WICA-P06-CHRONIC']],
        'S40' => ['SYN-P06', null, null, 'WORK_INJURY', '180', ['accident_ref' => 'WICA-P06-LATE', 'accident_status' => 'CONFIRMED']],
        'S42' => ['SYN-P10', ['4A'], 'DAY_SURGERY', null, '5500', []],
        'S43' => ['SYN-P16', null, null, 'WORK_INJURY', '380', ['accident_ref' => 'WICA-P16-SCALD']],
        'S44' => ['SYN-P01', null, null, 'PERSONAL_ACCIDENT', '1350', ['accident_flag' => 'NON_WORKPLACE', 'days_since_accident' => '1', 'accident_ref' => 'PA-ACC-P01-S44', 'service_type' => 'CONSULT']],
        'S45' => ['SYN-P01', null, null, 'PERSONAL_ACCIDENT', '11000', ['accident_flag' => 'NON_WORKPLACE', 'days_since_accident' => '1', 'accident_ref' => 'PA-ACC-P01-S45', 'service_type' => 'CONSULT']],
        'S46' => ['SYN-P05', null, null, 'PERSONAL_ACCIDENT', '1200', ['accident_flag' => 'NON_WORKPLACE', 'days_since_accident' => '0.5', 'accident_ref' => 'PA-ACC-P05-S46', 'service_type' => 'PHYSIO']],
        'S47' => ['SYN-P05', null, null, 'PERSONAL_ACCIDENT', '480', ['accident_flag' => 'NON_WORKPLACE', 'days_since_accident' => '2', 'accident_ref' => 'PA-ACC-P05-S47', 'service_type' => 'CONSULT']],
        'S48' => ['SYN-P05', null, null, 'PERSONAL_ACCIDENT', '2400', ['accident_flag' => 'NON_WORKPLACE', 'days_since_accident' => '0.5', 'accident_ref' => 'PA-ACC-P05-S48', 'service_type' => 'PHYSIO']],
    ];

    /**
     * Plan section 2.4, the 27 new rows: patient, lines [type, code], claim type, care setting, gross, extras,
     * encounter date (null: none).
     *
     * @var array<string, array{string, list<array{string, string}>, string, string, string, array<string, string>, string|null}>
     */
    private const NEW_ROWS = [
        'S04' => ['SYN-P01', [['CPT4', 'SA705B']], 'DAY_SURGERY', 'DAY_SURGERY', '5500', [], null],
        'S05' => ['SYN-P01', [['CPT4', 'SA701B']], 'DAY_SURGERY', 'INPATIENT', '6800', [], null],
        'S06' => ['SYN-P01', [['CPT4', 'SA705B']], 'DAY_SURGERY', 'DAY_SURGERY', '8900', ['panel_specialist' => 'true'], null],
        'S07' => ['SYN-P01', [['CPT4', 'OSD-MSP-SKIN']], 'DAY_SURGERY', 'DAY_SURGERY', '1100', [], null],
        'S09' => ['SYN-P03', [['HCPCS', 'OS-CDMP-CX']], 'CDMP', 'OUTPATIENT', '135', ['scheme' => 'CDMP', 'cdmp_chronicity' => 'COMPLEX'], null],
        'S11' => ['SYN-P03', [['HCPCS', 'OS-CDMP-CX'], ['HCPCS', 'OS-LAB-CHR']], 'CDMP', 'OUTPATIENT', '420', ['scheme' => 'CDMP', 'cdmp_chronicity' => 'COMPLEX'], null],
        'S13' => ['SYN-P02', [['HCPCS', 'OS-XR-PLAIN']], 'SOC_OUTPATIENT', 'OUTPATIENT', '85', ['referral' => 'POLYCLINIC', 'scan_type' => 'PLAIN_XRAY'], null],
        'S14' => ['SYN-P04', [['HCPCS', 'OS-SOC-FU']], 'SOC_OUTPATIENT', 'OUTPATIENT', '240', ['referral' => 'POLYCLINIC'], null],
        'S15' => ['SYN-P04', [['HCPCS', 'OS-SOC-NEW']], 'SOC_OUTPATIENT', 'OUTPATIENT', '210', ['referral' => 'POLYCLINIC', 'named_doctor' => 'true'], null],
        'S16' => ['SYN-P07', [['HCPCS', 'OS-SOC-NEW']], 'SOC_OUTPATIENT', 'OUTPATIENT', '210', ['referral' => 'PRIVATE_GP_NON_CHAS'], null],
        'S17' => ['SYN-P08', [['HCPCS', 'OS-GP-ACUTE']], 'ACUTE_GP', 'OUTPATIENT', '65', ['scheme' => 'CDMP'], null],
        'S19' => ['SYN-P01', [['HCPCS', 'OS-ACC-CONS']], 'PERSONAL_ACCIDENT', 'OUTPATIENT', '480', ['accident_flag' => 'NON_WORKPLACE', 'days_since_accident' => '1'], null],
        'S20' => ['SYN-P01', [['HCPCS', 'OS-ACC-CONS']], 'PERSONAL_ACCIDENT', 'OUTPATIENT', '350', ['accident_flag' => 'NON_WORKPLACE', 'days_since_accident' => '10'], null],
        'S21' => ['SYN-P03', [['CPT4', 'SA711B'], ['CPT4', 'OSD-2B-UMBH']], 'DAY_SURGERY', 'DAY_SURGERY', '6500', [], null],
        'S23' => ['SYN-P12', [['CPT4', 'SA711B']], 'WORK_INJURY', 'INPATIENT', '22000', ['accident_flag' => 'WORKPLACE', 'accident_status' => 'CONFIRMED'], null],
        'S24' => ['SYN-P11', [['HCPCS', 'OS-SOC-FU']], 'SOC_OUTPATIENT', 'OUTPATIENT', '240', ['referral' => 'POLYCLINIC'], null],
        'S27' => ['SYN-P07', [['CPT4', 'SA705B']], 'DAY_SURGERY', 'DAY_SURGERY', '5500', [], null],
        'S28' => ['SYN-P03', [['CPT4', 'OSD-2B-POLYP'], ['CPT4', 'SA710B']], 'DAY_SURGERY', 'DAY_SURGERY', '4200', [], null],
        'S29' => ['SYN-P05', [['CPT4', 'OSD-1C-SCRCOL']], 'DAY_SURGERY', 'DAY_SURGERY', '1600', ['screening' => 'true'], self::AS_OF],
        'S30' => ['SYN-P13', [['CPT4', 'SA804B']], 'DAY_SURGERY', 'DAY_SURGERY', '22000', [], null],
        'S32' => ['SYN-P14', [['HCPCS', 'OS-SPEC-CI']], 'COB', 'OUTPATIENT', '5200', ['service_class' => 'SPECIALIST'], null],
        'S42' => ['SYN-P10', [['CPT4', 'SA705B']], 'DAY_SURGERY', 'DAY_SURGERY', '5500', [], null],
        'S43' => ['SYN-P16', [['HCPCS', 'OS-WI-CONS']], 'WORK_INJURY', 'OUTPATIENT', '380', ['accident_ref' => 'WICA-P16-SCALD'], null],
        'S45' => ['SYN-P01', [['HCPCS', 'OS-ACC-PROC']], 'PERSONAL_ACCIDENT', 'OUTPATIENT', '11000', ['accident_flag' => 'NON_WORKPLACE', 'days_since_accident' => '1', 'accident_ref' => 'PA-ACC-P01-S45', 'service_type' => 'CONSULT'], null],
        'S46' => ['SYN-P05', [['HCPCS', 'OS-ACC-PHYS']], 'PERSONAL_ACCIDENT', 'OUTPATIENT', '1200', ['accident_flag' => 'NON_WORKPLACE', 'days_since_accident' => '0.5', 'accident_ref' => 'PA-ACC-P05-S46', 'service_type' => 'PHYSIO'], self::AS_OF],
        'S47' => ['SYN-P05', [['HCPCS', 'OS-ACC-CONS']], 'PERSONAL_ACCIDENT', 'OUTPATIENT', '480', ['accident_flag' => 'NON_WORKPLACE', 'days_since_accident' => '2', 'accident_ref' => 'PA-ACC-P05-S47', 'service_type' => 'CONSULT'], null],
        'S48' => ['SYN-P05', [['HCPCS', 'OS-ACC-PHYS']], 'PERSONAL_ACCIDENT', 'OUTPATIENT', '2400', ['accident_flag' => 'NON_WORKPLACE', 'days_since_accident' => '0.5', 'accident_ref' => 'PA-ACC-P05-S48', 'service_type' => 'PHYSIO'], null],
    ];

    private static function root(): string
    {
        return dirname(__DIR__, 6);
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function arr(mixed $value): array
    {
        if (!is_array($value)) {
            throw new \UnexpectedValueException('Expected a JSON object or list');
        }
        return $value;
    }

    private static function str(mixed $value): string
    {
        if (!is_string($value)) {
            throw new \UnexpectedValueException('Expected a string');
        }
        return $value;
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function readJson(string $path): array
    {
        self::assertFileExists($path);
        return self::arr(json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR));
    }

    /**
     * @return list<array<array-key, mixed>> ids in file order
     */
    private static function dataList(): array
    {
        $file = self::readJson(self::root() . self::MODULE . '/data/demo_scenarios.json');
        $rows = [];
        foreach (self::arr($file['scenarios'] ?? null) as $entry) {
            $rows[] = self::arr($entry);
        }
        return $rows;
    }

    /**
     * @return array<string, array<array-key, mixed>>
     */
    private static function data(): array
    {
        $out = [];
        foreach (self::dataList() as $row) {
            $out[self::str($row['id'] ?? null)] = $row;
        }
        return $out;
    }

    /**
     * @return array<string, string> code => TOSP band
     */
    private static function bands(): array
    {
        $out = [];
        foreach (self::readJson(self::root() . self::MODULE . '/data/catalogue/tosp.json') as $row) {
            $r = self::arr($row);
            $short = self::str($r['short'] ?? null);
            $out[self::str($r['code'] ?? null)] = str_starts_with($short, 'TOSP ') ? substr($short, 5) : $short;
        }
        return $out;
    }

    /**
     * @return array<string, string> code => fee
     */
    private static function fees(): array
    {
        $out = [];
        foreach (self::readJson(self::root() . self::MODULE . '/data/catalogue/services.json') as $row) {
            $r = self::arr($row);
            $out[self::str($r['code'] ?? null)] = self::str($r['fee'] ?? null);
        }
        return $out;
    }

    /**
     * @return list<array{string, string}>
     */
    private static function pairs(mixed $codes): array
    {
        $pairs = [];
        foreach (self::arr($codes) as $code) {
            $row = self::arr($code);
            $pairs[] = [self::str($row['type'] ?? null), self::str($row['code'] ?? null)];
        }
        return $pairs;
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function workbookIds(): array
    {
        $out = [];
        foreach (array_keys(self::FIXTURE_PAYLOAD) as $id) {
            $out[$id] = [$id];
        }
        return $out;
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function newIds(): array
    {
        $out = [];
        foreach (self::NEW_IDS as $id) {
            $out[$id] = [$id];
        }
        return $out;
    }

    #[Test]
    public function theContractTablesAgreeWithThePlanCounts(): void
    {
        $this->assertCount(47, array_intersect(array_keys(self::FIXTURE_PAYLOAD), array_keys(self::data())), '48 workbook ids minus S41, all offered by the data file');
        $this->assertArrayNotHasKey(self::NOT_TESTABLE, self::FIXTURE_PAYLOAD);
        $this->assertCount(27, array_intersect(self::NEW_IDS, array_keys(self::data())), 'new ids present in the data file');
        $this->assertCount(27, array_intersect(array_keys(self::NEW_ROWS), array_keys(self::data())), 'new rows present in the data file');
        $this->assertEqualsCanonicalizing(self::NEW_IDS, array_keys(self::NEW_ROWS));
        $this->assertEqualsCanonicalizing(array_keys(self::FIXTURE_PAYLOAD), array_keys(self::FIXTURE_STATUS));
        foreach (self::FIXTURE_STATUS as $id => $status) {
            $this->assertContains($status, ['CLEARED', 'ADVISORY', 'BLOCKED', 'REFERRED', 'STATUTORY_OVERRIDE'], $id);
        }
    }

    #[Test]
    public function theFileOffersEveryTestableWorkbookScenarioAndTheFourPresetsAndNothingElse(): void
    {
        $ids = array_map(static fn(array $row): string => self::str($row['id'] ?? null), self::dataList());
        $this->assertSame(array_values(array_unique($ids)), $ids, 'no duplicate id');
        $this->assertCount(51, $ids, '24 existing plus 27 new');
        $this->assertEqualsCanonicalizing(
            [...array_keys(self::FIXTURE_PAYLOAD), ...self::PRESETS],
            $ids,
            '47 workbook ids plus the 4 presets',
        );
        $this->assertNotContains(self::NOT_TESTABLE, $ids, 'S41 is refused by design and must not be offered');
        foreach (self::NEW_IDS as $id) {
            $this->assertContains($id, $ids);
        }
    }

    #[Test]
    public function theLoaderKeepsAllFiftyOneAndLogsNothing(): void
    {
        $logger = new CollectingLogger();
        $loaded = DemoScenarios::fromFile(self::root() . self::MODULE . '/data/demo_scenarios.json', $logger);
        $this->assertSame([], $logger->entries, 'no "demo scenario dropped" entry');
        $seen = [];
        foreach (DemoPatients::pubpids() as $pubpid) {
            foreach ($loaded->forPatient($pubpid) as $scenario) {
                $seen[] = $scenario->id;
            }
        }
        $this->assertCount(51, $seen);
        $this->assertCount(51, array_unique($seen));
    }

    #[Test]
    public function everyPatientIsASeededDemoPatient(): void
    {
        foreach (self::data() as $id => $row) {
            $this->assertContains(self::str($row['patient'] ?? null), DemoPatients::pubpids(), $id);
        }
    }

    #[Test]
    #[DataProvider('workbookIds')]
    public function theEntryReproducesTheFixturePayload(string $id): void
    {
        [$patient, $tosp, $care, $claim, $gross, $extra] = self::FIXTURE_PAYLOAD[$id];
        $row = self::data()[$id] ?? null;
        $this->assertIsArray($row, $id . ' has an entry');
        $this->assertSame($patient, $row['patient'] ?? null, $id . ' patient');
        $panel = self::arr($row['panel'] ?? null);
        $bands = self::bands();
        $sent = [];
        foreach (self::pairs($row['codes'] ?? []) as [$type, $code]) {
            if ($type === 'CPT4') {
                $this->assertArrayHasKey($code, $bands, $id . ' ' . $code . ' is a TOSP code of tosp.json');
                $sent[] = $bands[$code];
            }
        }
        $this->assertSame($tosp ?? [], $sent, $id . ' tosp_codes (the TOSP bands of the CPT4 lines, in order)');
        if ($care !== null) {
            $this->assertSame($care, $panel['careSetting'] ?? null, $id . ' care_setting');
        }
        if ($claim !== null) {
            $this->assertSame($claim, $panel['claimType'] ?? null, $id . ' claim_type');
        }
        if ($gross !== null) {
            $this->assertSame($gross, $panel['gross'] ?? null, $id . ' gross_sgd');
        }
        $actual = array_map(self::str(...), self::arr($row['extra'] ?? []));
        $this->assertEquals($extra, $actual, $id . ' clerk extras as typed');
    }

    #[Test]
    #[DataProvider('workbookIds')]
    public function everyHcpcsAndIcd10LineIsInTheCatalogue(string $id): void
    {
        $fees = self::fees();
        $icd = [];
        foreach (self::readJson(self::root() . self::MODULE . '/data/catalogue/icd10.json') as $r) {
            $dx = self::arr($r);
            $icd[self::str($dx['dx_code'] ?? null)] = true;
            $icd[self::str($dx['formatted'] ?? null)] = true;
        }
        $row = self::data()[$id] ?? null;
        $this->assertIsArray($row, $id);
        foreach (self::pairs($row['codes'] ?? []) as [$type, $code]) {
            match ($type) {
                'HCPCS' => $this->assertArrayHasKey($code, $fees, $id . ' ' . $code . ' in services.json'),
                'ICD10' => $this->assertArrayHasKey($code, $icd, $id . ' ' . $code . ' in icd10.json'),
                'CPT4' => $this->assertArrayHasKey($code, self::bands(), $id . ' ' . $code . ' in tosp.json'),
                default => $this->fail($id . ' unknown code type ' . $type),
            };
        }
    }

    #[Test]
    #[DataProvider('newIds')]
    public function theNewEntryEqualsItsPlanRow(string $id): void
    {
        [$patient, $codes, $claim, $care, $gross, $extra, $date] = self::NEW_ROWS[$id];
        $row = self::data()[$id] ?? null;
        $this->assertIsArray($row, $id . ' has an entry');
        $this->assertSame($patient, $row['patient'] ?? null, $id . ' patient');
        $this->assertSame($codes, self::pairs($row['codes'] ?? null), $id . ' codes (type and code, same order)');
        $panel = self::arr($row['panel'] ?? null);
        $this->assertSame($claim, $panel['claimType'] ?? null, $id . ' claim type');
        $this->assertSame($care, $panel['careSetting'] ?? null, $id . ' care setting');
        $this->assertSame($gross, $panel['gross'] ?? null, $id . ' gross');
        $this->assertEquals($extra, array_map(self::str(...), self::arr($row['extra'] ?? [])), $id . ' extras');
        $this->assertSame([], self::arr($row['oncologyLines'] ?? []), $id . ' has no oncology rows');
        $actualDate = $row['encounterDate'] ?? null;
        // Live criterion 9: S45 and S48 are undated, S46 is dated (undated it answers ADVISORY, dated CLEARED).
        $this->assertSame($date, $row['encounterDate'] ?? null, $id . ' encounter date');
        $actualDate = $row['encounterDate'] ?? null;
        $title = self::str($row['title'] ?? null);
        $this->assertStringStartsWith($id . ': ', $title);
        if ($actualDate !== null) {
            $this->assertStringContainsString('dated ' . $actualDate, $title, $id . ' title says the visit must be dated');
        } else {
            $this->assertStringNotContainsString('dated', $title, $id . ' is undated and its title does not say dated');
        }
        $this->assertArrayNotHasKey('expected', $row);
        $this->assertArrayNotHasKey('slug', $row);
    }

    #[Test]
    public function s05TitleCallsTheClaimTypeAStandIn(): void
    {
        $this->assertStringContainsString('stand-in', self::str(self::data()['S05']['title'] ?? null));
    }

    #[Test]
    public function datedAndUndatedScenariosAreExactlyTheLiveResult(): void
    {
        $dated = [];
        foreach (self::data() as $id => $row) {
            if (($row['encounterDate'] ?? null) !== null) {
                $dated[$id] = $row['encounterDate'];
            }
        }
        ksort($dated);
        $this->assertSame(['S29' => self::AS_OF, 'S36' => self::AS_OF, 'S44' => self::AS_OF, 'S46' => self::AS_OF], $dated);
    }

    #[Test]
    public function theReadmeHasTheWorkbookVersusFixtureSection(): void
    {
        $this->assertSame(1, preg_match('/^#{2,4} Workbook v12 versus the engine fixture\n(.*?)(?=^#{1,4} |\z)/ms', self::readme(), $m), 'section heading');
        foreach (['S04', 'S05', 'S06', 'S22', 'S27'] as $id) {
            $this->assertStringContainsString($id, $m[1], $id);
        }
        $this->assertMatchesRegularExpression('/S41[^.\n]{0,160}not in the dropdown|not in the dropdown[^.\n]{0,160}S41/i', $m[1]);
    }

    #[Test]
    public function s29IsDatedAtTheFixtureServiceDate(): void
    {
        $this->assertSame(self::AS_OF, self::data()['S29']['encounterDate'] ?? null);
    }

    #[Test]
    public function s11GrossIsTheSumOfItsTwoLineFees(): void
    {
        $fees = self::fees();
        $sum = (float) $fees['OS-CDMP-CX'] + (float) $fees['OS-LAB-CHR'];
        $this->assertEqualsWithDelta(420.0, $sum, 0.001);
        $gross = self::str(self::arr(self::data()['S11']['panel'] ?? null)['gross'] ?? null);
        $this->assertEqualsWithDelta($sum, (float) $gross, 0.001);
    }

    #[Test]
    public function theBandsOfTheCptLinesMatchThePlanList(): void
    {
        $expected = [
            'S04' => '4A', 'S05' => '3A', 'S06' => '4A', 'S07' => 'MSP', 'S21' => '3B,2B', 'S23' => '3B', 'S27' => '4A',
            'S28' => '2B,1B', 'S29' => '1C', 'S30' => '5B', 'S42' => '4A',
        ];
        $bands = self::bands();
        foreach ($expected as $id => $joined) {
            $got = [];
            foreach (self::pairs(self::data()[$id]['codes'] ?? null) as [$type, $code]) {
                if ($type === 'CPT4') {
                    $got[] = $bands[$code] ?? '?';
                }
            }
            $this->assertSame($joined, implode(',', $got), $id);
        }
    }

    #[Test]
    public function everyExtraValueIsAcceptedByTheClerkFieldCatalogue(): void
    {
        foreach (self::data() as $id => $row) {
            foreach (self::arr($row['extra'] ?? []) as $key => $text) {
                $field = ClerkFieldCatalog::find((string) $key);
                $this->assertNotNull($field, $id . ' extra key ' . $key);
                $this->assertNotNull(ClerkFieldCatalog::parseText($field, self::str($text)), $id . ' ' . $key . '=' . self::str($text));
            }
        }
    }

    #[Test]
    public function everyEntryHasValidClaimTypeCareSettingAndGross(): void
    {
        foreach (self::data() as $id => $row) {
            $panel = self::arr($row['panel'] ?? null);
            if (in_array($id, self::BLANK_CLAIM_TYPE, true)) {
                $this->assertArrayNotHasKey('claimType', $panel, $id);
            } else {
                $this->assertContains($panel['claimType'] ?? null, ResultPresenter::CLAIM_TYPES, $id . ' claim type');
            }
            $this->assertContains($panel['careSetting'] ?? null, ResultPresenter::CARE_SETTINGS, $id . ' care setting');
            $gross = self::str($panel['gross'] ?? null);
            $this->assertMatchesRegularExpression('/^\d+(\.\d{1,2})?$/', $gross, $id);
            $this->assertGreaterThan(0.0, (float) $gross, $id);
        }
    }

    #[Test]
    public function s05AndS23UseTheInpatientCareSetting(): void
    {
        foreach (['S05', 'S23'] as $id) {
            $this->assertSame('INPATIENT', self::arr(self::data()[$id]['panel'] ?? null)['careSetting'] ?? null, $id);
        }
    }

    #[Test]
    public function theExistingTwentyFourEntriesKeepTheirPanelValues(): void
    {
        $kept = [
            'S01' => ['DAY_SURGERY', 'DAY_SURGERY', '2200'], 'S02' => ['DAY_SURGERY', 'DAY_SURGERY', '1600'],
            'S03' => ['DAY_SURGERY', 'DAY_SURGERY', '4800'], 'S08' => ['DAY_SURGERY', 'DAY_SURGERY', '6200'],
            'S10' => ['CDMP', 'OUTPATIENT', '110'], 'S12' => ['SOC_OUTPATIENT', 'OUTPATIENT', '580'],
            'S22' => ['DAY_SURGERY', 'DAY_SURGERY', '6200'], 'S25' => ['DAY_SURGERY', 'DAY_SURGERY', '5200'],
            'S26' => ['DAY_SURGERY', 'DAY_SURGERY', '8750'], 'S31' => ['ONCOLOGY', 'OUTPATIENT', '3500'],
            'S33' => ['PRE_POST', 'OUTPATIENT', '640'], 'S44' => ['PERSONAL_ACCIDENT', 'OUTPATIENT', '1350'],
        ];
        foreach ($kept as $id => [$claim, $care, $gross]) {
            $panel = self::arr(self::data()[$id]['panel'] ?? null);
            $this->assertSame([$claim, $care, $gross], [$panel['claimType'] ?? null, $panel['careSetting'] ?? null, $panel['gross'] ?? null], $id);
        }
    }

    // ---- README coverage (criterion 7) ----

    private static function readme(): string
    {
        return (string) file_get_contents(self::root() . '/docs/omnisyn/walkthrough/README.md');
    }

    #[Test]
    public function theReadmeCoverageTableHasTheNewPhraseForEachNewIdAndKeepsS41AsAGap(): void
    {
        $this->assertSame(1, preg_match('/<!-- BEGIN coverage -->(.*?)<!-- END coverage -->/s', self::readme(), $block));
        $rows = [];
        foreach (explode("\n", $block[1]) as $line) {
            if (preg_match('/^\| ([A-Z]+-?\d*) \| (SYN-P\d+) \| ([RPG]) \| (.*) \|$/', $line, $m) === 1) {
                $rows[$m[1]] = $m[4];
            }
        }
        $this->assertCount(57, $rows, 'one row per CLERK_PARITY.md id');
        $this->assertSame('Gap by design, step 20', $rows['S41'] ?? null);
        foreach (self::NEW_IDS as $id) {
            // PR #28 turned these dropdown-only ids into capture steps 41-67: the row names the step whose
            // "### Step NN: <id>:" heading is in the same README.
            $this->assertSame(1, preg_match('/^### Step (\d+): ' . preg_quote($id, '/') . ': (?!the insurer finds the claim)/m', self::readme(), $step), $id . ' has a capture step heading');
            $cell = $rows[$id] ?? '';
            $this->assertStringStartsWith('Captured, step ' . $step[1] . '. ', $cell, $id);
            $this->assertSame(1, preg_match("/ The insurer's view of the claim: step (\\d+)\$/", $cell, $view), $id . ' names its insurer view step');
            $this->assertGreaterThanOrEqual(79, (int) $view[1], $id);
            $this->assertLessThanOrEqual(131, (int) $view[1], $id);
            $this->assertSame(1, preg_match('/^### Step ' . $view[1] . ': ' . preg_quote($id, '/') . ': the insurer finds the claim/m', self::readme()), $id . ' insurer view step heading');
        }
    }

    #[Test]
    public function theFillSectionSaysTheDropdownOffersEveryScenarioExceptS41(): void
    {
        $this->assertSame(1, preg_match('/^### Fill a scenario from the fee sheet\n(.*?)(?=^#{2,3} )/ms', self::readme(), $section));
        $this->assertMatchesRegularExpression('/every scenario (of the workbook )?(except|but) S41|all scenarios (except|but) S41|except S41/i', $section[1]);
        $this->assertMatchesRegularExpression('/claim type[^.\n]{0,160}S18|S18[^.\n]{0,160}claim type/i', $section[1], 'names S18 as the empty-claim-type id');
    }
}
