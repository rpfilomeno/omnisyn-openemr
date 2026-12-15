<?php

/**
 * The code list seed against the real database (plan criteria 1 to 9, 13 and the resolver of 14): one flag,
 * exact rows, idempotent, never overwriting, refused and partial runs, one transaction.
 *
 * Expected counts and the spot rows come from the source dump through the fixture
 * tests/Tests/Isolated/Modules/OmniSyn/fixtures/dump_spot_rows.json (2,120 CPT4, 23 HCPCS, 50 ICD10, 41 prices, 2 categories).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\OmniSyn;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\OmniSyn\Mapping\QueryUtilsTospBandResolver;
use OpenEMR\Modules\OmniSyn\Provision\Catalogue\CatalogueDataset;
use OpenEMR\Modules\OmniSyn\Provision\Catalogue\CodeLists;
use OpenEMR\Modules\OmniSyn\Provision\Catalogue\QueryUtilsCatalogueExtras;
use OpenEMR\Modules\OmniSyn\Provision\DemoPatients;
use OpenEMR\Modules\OmniSyn\Provision\DemoPatientStore;
use OpenEMR\Modules\OmniSyn\Provision\DemoSeeder;
use OpenEMR\Modules\OmniSyn\Provision\Outcome;
use OpenEMR\Modules\OmniSyn\Provision\ProvisionReport;
use OpenEMR\Modules\OmniSyn\Provision\QueryUtilsCodeStore;
use OpenEMR\Modules\OmniSyn\Provision\QueryUtilsResetTransaction;
use OpenEMR\Modules\OmniSyn\Provision\Step;
use OpenEMR\Modules\OmniSyn\Settings\SettingsRepositoryInterface;
use OpenEMR\Modules\OmniSyn\Settings\SettingsRules;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\CountingCodeStore;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeClock;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\SpyLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

#[Group('omnisyn')]
#[Group('omnisyn-db')]
#[Group('omnisyn-acceptance')]
final class CodeListSeedDbTest extends ProvisionDbTestCase
{
    private const CODE_ITEMS = ['codes', 'codes.hcpcs', 'codes.prices', 'codes.icd10', 'codes.superbill', 'codes.activate.CPT4', 'codes.activate.HCPCS', 'codes.activate.ICD10'];

    /**
     * The scratch codes of these tests are saved and removed with the seeded ones.
     *
     * @return list<string>
     */
    protected function seededCodes(): array
    {
        return [...parent::seededCodes(), '99213', 'SITE-3A', 'SITE-LOW', 'SITE-9Z', 'SITE-OFF'];
    }

    protected function setUp(): void
    {
        parent::setUp();
        // Every test starts with no band, catalogue, price, diagnosis or category row: setUp saved what was there.
        $this->removeSeededCodeLists();
    }

    // ---- helpers ---------------------------------------------------------------------------------------------------

    private static function typeId(string $key): int
    {
        return self::asInt(QueryUtils::fetchSingleValue('SELECT ct_id FROM code_types WHERE ct_key = ?', 'ct_id', [$key]));
    }

    private static function table(string $table): int
    {
        return self::countRows($table);
    }

    /**
     * @return array<string, int> row counts of everything the code seed can write
     */
    private static function counts(): array
    {
        return [
            'codes' => self::table('codes'),
            'prices' => self::table('prices'),
            'icd10_dx_order_code' => QueryUtils::existsTable('icd10_dx_order_code') ? self::table('icd10_dx_order_code') : -1,
            'list_options' => self::table('list_options'),
            'valueset' => QueryUtils::existsTable('valueset') ? self::table('valueset') : -1,
            'valueset_oid' => QueryUtils::existsTable('valueset_oid') ? self::table('valueset_oid') : -1,
            'patient_data' => self::table('patient_data'),
            'users' => self::table('users'),
        ];
    }

    /**
     * @param array<string, string> $extra
     */
    private function runWith(?string $flag, array $extra = []): ProvisionReport
    {
        $env = self::trio($extra);
        if ($flag !== null) {
            $env['SEED_DEMO'] = $flag;
        }
        $this->setEnv($env);
        return self::provisioner()->run();
    }

    /**
     * @return list<string> the names of the codes* items of the report
     */
    private static function codeItems(ProvisionReport $report): array
    {
        $names = [];
        foreach ($report->entries() as $entry) {
            if ($entry->name === 'codes' || str_starts_with($entry->name, 'codes.')) {
                $names[] = $entry->name;
            }
        }
        sort($names);
        return $names;
    }

    /**
     * @return list<string>
     */
    private static function expectedItems(): array
    {
        $items = self::CODE_ITEMS;
        sort($items);
        return $items;
    }

    /**
     * @return array<string, mixed>
     */
    private static function fixture(): array
    {
        $decoded = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/Isolated/Modules/OmniSyn/fixtures/dump_spot_rows.json'), true, 16, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        $typed = [];
        foreach ($decoded as $key => $value) {
            $typed[(string) $key] = $value;
        }
        return $typed;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function codeRows(string $code, int $typeId): array
    {
        return self::fetchRows('SELECT * FROM codes WHERE code = ? AND code_type = ?', [$code, $typeId]);
    }

    private static function resolver(?SpyLogger $logger = null): QueryUtilsTospBandResolver
    {
        return new QueryUtilsTospBandResolver($logger ?? new SpyLogger(), self::moduleDir() . '/data/catalogue/manifest.json');
    }

    private function seedForReal(): void
    {
        $report = $this->runWith('1');
        $this->assertFalse($report->hasFailed());
    }

    // ---- 1: the flag -----------------------------------------------------------------------------------------------

    /**
     * @return array<string, array{?string, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function flagProvider(): array
    {
        return [
            'unset' => [null, false],
            'zero' => ['0', false],
            'true' => ['true', false],
            'yes' => ['yes', false],
            'empty' => ['', false],
            'exactly one' => ['1', true],
            'one padded' => [' 1 ', true],
        ];
    }

    #[Test]
    #[DataProvider('flagProvider')]
    public function onlyAnExactOneAfterTrimmingSeedsTheCodeLists(?string $flag, bool $seeds): void
    {
        $before = self::counts();
        $typesBefore = self::fetchRows('SELECT * FROM code_types ORDER BY ct_id');
        QueryUtils::sqlStatementThrowException("UPDATE code_types SET ct_active = 0 WHERE ct_key IN ('CPT4', 'HCPCS', 'ICD10')");
        $typesInactive = self::fetchRows('SELECT * FROM code_types ORDER BY ct_id');

        $report = $this->runWith($flag);

        $after = self::counts();
        if ($seeds) {
            $this->assertSame($before['codes'] + 11 + 2120 + 23, $after['codes']);
            $this->assertSame($before['prices'] + 41, $after['prices']);
            $this->assertSame($before['list_options'] + 2, $after['list_options']);
            $this->assertSame($before['icd10_dx_order_code'] + 50, $after['icd10_dx_order_code']);
            $this->assertSame(self::expectedItems(), self::codeItems($report));
            return;
        }
        $this->assertSame($before['codes'], $after['codes'], 'no code row');
        $this->assertSame($before['prices'], $after['prices'], 'no price row');
        $this->assertSame($before['icd10_dx_order_code'], $after['icd10_dx_order_code'], 'no diagnosis row');
        $this->assertSame($before['list_options'], $after['list_options'], 'no list option');
        $this->assertSame([], self::codeItems($report), 'the report has no codes entry');
        $this->assertSame($typesInactive, self::fetchRows('SELECT * FROM code_types ORDER BY ct_id'), 'no code type was switched on');
        $this->assertNotSame($typesBefore, $typesInactive, 'the fixture really changed the types');
    }

    // ---- 2 to 6: the rows ------------------------------------------------------------------------------------------

    #[Test]
    public function theRowCountsAreThoseOfTheDump(): void
    {
        $this->seedForReal();

        $cpt4 = self::typeId('CPT4');
        $hcpcs = self::typeId('HCPCS');
        $bands = implode(', ', array_fill(0, 11, '?'));
        $this->assertSame(2120, self::asInt(QueryUtils::fetchSingleValue(
            "SELECT COUNT(*) AS n FROM codes WHERE code_type = ? AND code NOT IN ($bands) AND code IN (" . implode(', ', array_fill(0, count(self::catalogueCodes()), '?')) . ')',
            'n',
            [$cpt4, ...self::DEMO_CODES, ...self::catalogueCodes()]
        )));
        $this->assertSame(23, self::asInt(QueryUtils::fetchSingleValue('SELECT COUNT(*) AS n FROM codes WHERE code_type = ? AND code LIKE ?', 'n', [$hcpcs, 'OS-%'])));
        $this->assertSame(50, self::asInt(QueryUtils::fetchSingleValue(
            'SELECT COUNT(*) AS n FROM icd10_dx_order_code WHERE active = 1 AND formatted_dx_code IN (' . implode(', ', array_fill(0, 50, '?')) . ')',
            'n',
            self::catalogueDiagnosisCodes()
        )));
        $this->assertSame(41, self::asInt(QueryUtils::fetchSingleValue(
            "SELECT COUNT(*) AS n FROM prices p JOIN codes c ON c.id = p.pr_id WHERE p.pr_level = 'standard' AND p.pr_selector = '' AND c.code IN (" . implode(', ', array_fill(0, count(self::catalogueCodes()), '?')) . ')',
            'n',
            self::catalogueCodes()
        )));
        $this->assertSame(0, self::asInt(QueryUtils::fetchSingleValue(
            'SELECT COUNT(*) AS n FROM prices p JOIN codes c ON c.id = p.pr_id WHERE c.code IN (' . $bands . ')',
            'n',
            self::DEMO_CODES
        )), 'no price for a band code');
    }

    #[Test]
    public function everySpotRowEqualsTheDumpRowInTheDatabase(): void
    {
        $this->seedForReal();

        $rows = self::fixture()['codes'] ?? null;
        $this->assertIsArray($rows);
        $this->assertGreaterThanOrEqual(60, count($rows));
        foreach ($rows as $row) {
            $this->assertIsArray($row);
            $code = self::asString($row['code']);
            $found = self::codeRows($code, self::typeId(self::asString($row['type'])));
            $this->assertCount(1, $found, $code);
            $this->assertSame($row['text'], $found[0]['code_text'], $code . ' code_text');
            $this->assertSame($row['short'], $found[0]['code_text_short'], $code . ' code_text_short');
            $this->assertSame($row['superbill'], $found[0]['superbill'], $code . ' superbill');
            $this->assertSame(1, self::asInt($found[0]['active']), $code . ' active');
            if ($row['fee'] === null) {
                $this->assertNull($found[0]['fee'], $code . ' fee');
                $this->assertSame(0, self::countPrices(self::asInt($found[0]['id'])), $code . ' has no price');
                continue;
            }
            $this->assertEquals($row['fee'], $found[0]['fee'], $code . ' fee');
            $prices = self::fetchRows('SELECT pr_selector, pr_level, pr_price FROM prices WHERE pr_id = ?', [self::asString($found[0]['id'])]);
            $this->assertCount(1, $prices, $code . ' has exactly one price');
            $this->assertSame('', $prices[0]['pr_selector']);
            $this->assertSame('standard', $prices[0]['pr_level']);
            $this->assertEquals($row['fee'], $prices[0]['pr_price'], $code . ' price = fee');
        }
    }

    private static function countPrices(int $codeId): int
    {
        return self::asInt(QueryUtils::fetchSingleValue('SELECT COUNT(*) AS n FROM prices WHERE pr_id = ?', 'n', [(string) $codeId]));
    }

    #[Test]
    public function everyDiagnosisEqualsTheDumpRowAndK8020HasItsFormattedCode(): void
    {
        $this->seedForReal();

        $diagnoses = self::fixture()['diagnoses'] ?? null;
        $this->assertIsArray($diagnoses);
        $this->assertCount(50, $diagnoses);
        foreach ($diagnoses as $row) {
            $this->assertIsArray($row);
            $found = self::fetchRows('SELECT * FROM icd10_dx_order_code WHERE formatted_dx_code = ? AND active = 1', [self::asString($row['formatted'])]);
            $this->assertCount(1, $found, self::asString($row['formatted']));
            $this->assertSame($row['dx'], $found[0]['dx_code']);
            $this->assertSame($row['short'], $found[0]['short_desc']);
            $this->assertSame($row['long'], $found[0]['long_desc']);
            $this->assertSame('1', self::asString($found[0]['valid_for_coding']));
            $this->assertSame(0, self::asInt($found[0]['revision']));
        }
    }

    #[Test]
    public function theElevenBandCodesExistExactlyOnceWithTheirTextAndNoFee(): void
    {
        $this->seedForReal();

        $cpt4 = self::typeId('CPT4');
        foreach (DemoPatients::CODES as $code) {
            $rows = self::codeRows($code, $cpt4);
            $this->assertCount(1, $rows, $code);
            $this->assertSame('OmniSyn demo code ' . $code, $rows[0]['code_text']);
            $this->assertSame(1, self::asInt($rows[0]['active']));
            $this->assertNull($rows[0]['fee']);
        }
    }

    #[Test]
    public function theSuperbillCategoriesAndFeeBearingCodesCarryTheirValues(): void
    {
        $this->seedForReal();

        $options = self::fetchRows("SELECT option_id, title, seq, activity FROM list_options WHERE list_id = 'superbill' AND option_id IN ('omn_tosp', 'omn_svc') ORDER BY option_id");
        $this->assertCount(2, $options);
        $this->assertSame('omn_svc', $options[0]['option_id']);
        $this->assertSame('OmniSyn - outpatient service codes', $options[0]['title']);
        $this->assertSame(91, self::asInt($options[0]['seq']));
        $this->assertSame('omn_tosp', $options[1]['option_id']);
        $this->assertSame('OmniSyn - surgical (TOSP) scenario codes', $options[1]['title']);
        $this->assertSame(90, self::asInt($options[1]['seq']));
        $this->assertSame(1, self::asInt($options[1]['activity']));
        $this->assertSame(
            23,
            self::asInt(QueryUtils::fetchSingleValue("SELECT COUNT(*) AS n FROM codes WHERE code LIKE 'OS-%' AND superbill = 'omn_svc'", 'n')),
        );
    }

    #[Test]
    public function onlyTheThreeCodeTypesAreSwitchedOnAndOnlyWhenTheyWereOff(): void
    {
        QueryUtils::sqlStatementThrowException("UPDATE code_types SET ct_active = 0 WHERE ct_key IN ('CPT4', 'ICD10', 'VALUESET', 'OID')");
        QueryUtils::sqlStatementThrowException("UPDATE code_types SET ct_active = 1 WHERE ct_key = 'HCPCS'");
        $before = self::fetchRows('SELECT * FROM code_types ORDER BY ct_id');

        $report = $this->runWith('1');

        $after = self::fetchRows('SELECT * FROM code_types ORDER BY ct_id');
        $this->assertCount(count($before), $after);
        foreach ($after as $i => $row) {
            $key = self::asString($row['ct_key']);
            $expected = $before[$i];
            if (in_array($key, ['CPT4', 'ICD10'], true)) {
                $this->assertSame(1, self::asInt($row['ct_active']), $key . ' switched on');
                $expected['ct_active'] = $row['ct_active'];
            }
            $this->assertEquals($expected, $row, $key . ': nothing but ct_active changed');
        }
        $this->assertSame(Outcome::Applied, $report->outcome(Step::Demo, 'codes.activate.CPT4'));
        $this->assertSame(Outcome::Applied, $report->outcome(Step::Demo, 'codes.activate.ICD10'));
        $this->assertSame(Outcome::AlreadyPresent, $report->outcome(Step::Demo, 'codes.activate.HCPCS'));
    }

    #[Test]
    public function noValueSetRowIsAdded(): void
    {
        $before = self::counts();

        $this->seedForReal();

        $this->assertSame($before['valueset'], self::counts()['valueset']);
        $this->assertSame($before['valueset_oid'], self::counts()['valueset_oid']);
    }

    // ---- 7: idempotency --------------------------------------------------------------------------------------------

    #[Test]
    public function aSecondRunChangesNoRowAndEveryCodeItemIsPresent(): void
    {
        $this->seedForReal();
        $before = self::counts();
        $rows = [
            'codes' => self::fetchRows('SELECT * FROM codes ORDER BY id'),
            'prices' => self::fetchRows('SELECT * FROM prices ORDER BY pr_id, pr_level'),
            'list_options' => self::fetchRows("SELECT * FROM list_options WHERE list_id = 'superbill' ORDER BY option_id"),
        ];

        $second = $this->runWith('1');

        $this->assertSame($before, self::counts());
        $this->assertSame($rows['codes'], self::fetchRows('SELECT * FROM codes ORDER BY id'));
        $this->assertSame($rows['prices'], self::fetchRows('SELECT * FROM prices ORDER BY pr_id, pr_level'));
        $this->assertSame($rows['list_options'], self::fetchRows("SELECT * FROM list_options WHERE list_id = 'superbill' ORDER BY option_id"));
        $this->assertSame(self::expectedItems(), self::codeItems($second));
        foreach (self::CODE_ITEMS as $item) {
            $this->assertSame(Outcome::AlreadyPresent, $second->outcome(Step::Demo, $item), $item);
        }
    }

    // ---- 8: never overwrite or delete ------------------------------------------------------------------------------

    #[Test]
    public function existingRowsAreNeverChangedOrDeletedAndEveryOtherRowIsAdded(): void
    {
        $cpt4 = self::typeId('CPT4');
        $hcpcs = self::typeId('HCPCS');
        $sa = QueryUtils::sqlInsert("INSERT INTO codes (code, code_type, code_text, fee, active) VALUES ('SA701B', ?, 'Admin text', 1.23, 1)", [$cpt4]);
        QueryUtils::sqlStatementThrowException("INSERT INTO prices (pr_id, pr_selector, pr_level, pr_price) VALUES (?, '', 'standard', 1.23)", [(string) $sa]);
        QueryUtils::sqlInsert("INSERT INTO codes (code, code_type, code_text, fee, active) VALUES ('OS-WI-CONS', ?, 'Other service text', 7.00, 1)", [$hcpcs]);
        QueryUtils::sqlInsert("INSERT INTO codes (code, code_type, code_text, active) VALUES ('1B', ?, 'Mine', 1)", [$cpt4]);
        QueryUtils::sqlInsert("INSERT INTO codes (code, code_type, code_text, fee, active) VALUES ('99213', ?, 'Office visit', 80.00, 1)", [$cpt4]);
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO icd10_dx_order_code (dx_code, formatted_dx_code, valid_for_coding, short_desc, long_desc, active, revision) VALUES ('K8020', 'K80.20', '1', 'Other short', 'Other long', 1, 5)"
        );
        QueryUtils::sqlStatementThrowException("INSERT INTO list_options (list_id, option_id, title, seq, activity) VALUES ('superbill', 'omn_tosp', 'Mine', 5, 1)");
        $watched = [
            'SA701B' => self::fetchRows("SELECT * FROM codes WHERE code = 'SA701B'"),
            'OS-WI-CONS' => self::fetchRows("SELECT * FROM codes WHERE code = 'OS-WI-CONS'"),
            '1B' => self::fetchRows("SELECT * FROM codes WHERE code = '1B'"),
            '99213' => self::fetchRows("SELECT * FROM codes WHERE code = '99213'"),
            'K80.20' => self::fetchRows("SELECT * FROM icd10_dx_order_code WHERE formatted_dx_code = 'K80.20'"),
            'omn_tosp' => self::fetchRows("SELECT * FROM list_options WHERE list_id = 'superbill' AND option_id = 'omn_tosp'"),
        ];

        $this->seedForReal();

        $this->assertSame($watched['SA701B'], self::fetchRows("SELECT * FROM codes WHERE code = 'SA701B'"));
        $this->assertSame($watched['OS-WI-CONS'], self::fetchRows("SELECT * FROM codes WHERE code = 'OS-WI-CONS'"));
        $this->assertSame($watched['1B'], self::fetchRows("SELECT * FROM codes WHERE code = '1B'"));
        $this->assertSame($watched['99213'], self::fetchRows("SELECT * FROM codes WHERE code = '99213'"));
        $this->assertSame($watched['K80.20'], self::fetchRows("SELECT * FROM icd10_dx_order_code WHERE formatted_dx_code = 'K80.20'"));
        $this->assertSame($watched['omn_tosp'], self::fetchRows("SELECT * FROM list_options WHERE list_id = 'superbill' AND option_id = 'omn_tosp'"));
        $this->assertSame(1, self::countPrices($sa), 'SA701B keeps exactly its one price row');
        $this->assertSame(
            0,
            self::countPrices(self::asInt($watched['OS-WI-CONS'][0]['id'])),
            'a price is written only for a row this run inserted: the existing OS-WI-CONS gets none'
        );
        $this->assertSame(2120 + 11 + 1, self::asInt(QueryUtils::fetchSingleValue(
            'SELECT COUNT(*) AS n FROM codes WHERE code_type = ? AND (code IN (' . implode(', ', array_fill(0, count(self::catalogueCodes()), '?')) . ") OR code IN ('99213', '1B', '2B', '1C', '2C', '3A', '3B', '4A', '5A', '5B', '7C', 'MSP'))",
            'n',
            [$cpt4, ...self::catalogueCodes()]
        )), 'every other catalogue and band row is present exactly once, next to the site code 99213');
        $this->assertSame(1, self::asInt(QueryUtils::fetchSingleValue("SELECT COUNT(*) AS n FROM codes WHERE code = 'SA701B'", 'n')));
        $this->assertSame(23, self::asInt(QueryUtils::fetchSingleValue("SELECT COUNT(*) AS n FROM codes WHERE code_type = ? AND code LIKE 'OS-%'", 'n', [$hcpcs])));
        $this->assertSame(50, self::asInt(QueryUtils::fetchSingleValue(
            'SELECT COUNT(*) AS n FROM icd10_dx_order_code WHERE active = 1 AND formatted_dx_code IN (' . implode(', ', array_fill(0, 50, '?')) . ')',
            'n',
            self::catalogueDiagnosisCodes()
        )));
        $this->assertSame('OmniSyn - outpatient service codes', self::fetchRows("SELECT title FROM list_options WHERE list_id = 'superbill' AND option_id = 'omn_svc'")[0]['title'], 'the missing category is added');
        $this->assertSame(41, self::asInt(QueryUtils::fetchSingleValue(
            'SELECT COUNT(*) AS n FROM prices p JOIN codes c ON c.id = p.pr_id WHERE c.code IN (' . implode(', ', array_fill(0, count(self::catalogueCodes()), '?')) . ')',
            'n',
            self::catalogueCodes()
        )), 'prices: 41 fee-bearing codes minus the existing OS-WI-CONS (40 new), plus the pre-existing SA701B price');
    }

    // ---- 9: refused and partial runs, one transaction -----------------------------------------------------------

    #[Test]
    public function aRefusedRunWritesNoCodePriceDiagnosisCategoryOrActivation(): void
    {
        QueryUtils::sqlStatementThrowException("UPDATE code_types SET ct_active = 0 WHERE ct_key IN ('CPT4', 'HCPCS', 'ICD10')");
        $before = self::counts();
        $types = self::fetchRows('SELECT * FROM code_types ORDER BY ct_id');

        $report = $this->runWith('1', ['RESIDENCY_FIELD' => 'fname']);

        $this->assertSame($before, self::counts());
        $this->assertSame($types, self::fetchRows('SELECT * FROM code_types ORDER BY ct_id'));
        $this->assertSame([], self::codeItems($report));
        $this->assertStringContainsString('patients_residency_field_is_reserved_column', print_r($report, true));
    }

    #[Test]
    public function aSiteWithoutACpt4TypeSkipsCodesAndStillSeedsServicesDiagnosesAndPatients(): void
    {
        QueryUtils::sqlStatementThrowException("DELETE FROM code_types WHERE ct_key = 'CPT4'");
        $before = self::counts();

        $report = $this->runWith('1');

        $after = self::counts();
        $this->assertSame(Outcome::Skipped, $report->outcome(Step::Demo, 'codes'));
        $this->assertSame(Outcome::Applied, $report->outcome(Step::Demo, 'codes.hcpcs'));
        $this->assertSame(Outcome::Applied, $report->outcome(Step::Demo, 'codes.icd10'));
        $this->assertSame($before['codes'] + 23, $after['codes']);
        $this->assertSame($before['icd10_dx_order_code'] + 50, $after['icd10_dx_order_code']);
        $this->assertSame($before['patient_data'] + 16, $after['patient_data'], 'the patients are still seeded');
        $this->assertSame($before['prices'] + 23, $after['prices'], 'only the HCPCS fees are priced');
    }

    #[Test]
    public function aSiteWithoutTheDiagnosisTableSkipsOnlyThatItem(): void
    {
        QueryUtils::sqlStatementThrowException('RENAME TABLE icd10_dx_order_code TO icd10_dx_order_code_tester_parked');
        QueryUtils::clearSchemaCache();
        try {
            $before = self::table('codes');
            $report = $this->runWith('1');
            $this->assertSame(Outcome::Skipped, $report->outcome(Step::Demo, 'codes.icd10'));
            $this->assertSame(Outcome::Applied, $report->outcome(Step::Demo, 'codes'));
            $this->assertSame($before + 11 + 2120 + 23, self::table('codes'));
        } finally {
            QueryUtils::sqlStatementThrowException('RENAME TABLE icd10_dx_order_code_tester_parked TO icd10_dx_order_code');
            QueryUtils::clearSchemaCache();
        }
    }

    #[Test]
    public function aStoreFailureInTheMiddleOfTheCodeStepRollsBackCodesPricesCategoriesAndActivation(): void
    {
        QueryUtils::sqlStatementThrowException("UPDATE code_types SET ct_active = 0 WHERE ct_key IN ('CPT4', 'HCPCS', 'ICD10')");
        $before = self::counts();
        $types = self::fetchRows('SELECT * FROM code_types ORDER BY ct_id');
        $store = new CountingCodeStore(new QueryUtilsCodeStore());
        $store->failAtInsert = 1500;
        $seeder = new DemoSeeder(
            $store,
            $this->createStub(DemoPatientStore::class),
            $this->createStub(SettingsRepositoryInterface::class),
            new SettingsRules(),
            new FakeClock(),
            new CodeLists(new CatalogueDataset(self::moduleDir() . '/data/catalogue'), new QueryUtilsCatalogueExtras()),
            new QueryUtilsResetTransaction(),
        );

        try {
            $seeder->seed(null);
            $this->fail('the injected failure must propagate');
        } catch (\RuntimeException $e) {
            $this->assertSame('Injected insert failure', $e->getMessage());
        }

        $this->assertSame(1499, $store->inserts, 'the failure really happened in the middle of the step');
        $this->assertSame($before, self::counts());
        $this->assertSame($types, self::fetchRows('SELECT * FROM code_types ORDER BY ct_id'));
    }

    // ---- 14: the real band resolver ----------------------------------------------------------------------------------

    #[Test]
    public function theQueryUtilsResolverMapsSeededProcedureCodesToTheirBand(): void
    {
        $this->seedForReal();
        $cpt4 = self::typeId('CPT4');
        QueryUtils::sqlInsert("INSERT INTO codes (code, code_type, code_text, code_text_short, active) VALUES ('SITE-3A', ?, 'x', 'TOSP 3A', 1)", [$cpt4]);
        QueryUtils::sqlInsert("INSERT INTO codes (code, code_type, code_text, code_text_short, active) VALUES ('SITE-LOW', ?, 'x', 'tosp 3A', 1)", [$cpt4]);
        QueryUtils::sqlInsert("INSERT INTO codes (code, code_type, code_text, code_text_short, active) VALUES ('SITE-9Z', ?, 'x', 'TOSP 9Z', 1)", [$cpt4]);
        QueryUtils::sqlInsert("INSERT INTO codes (code, code_type, code_text, code_text_short, active) VALUES ('SITE-OFF', ?, 'x', 'TOSP 2B', 0)", [$cpt4]);

        $bands = self::resolver()->bands(
            ['SA701B', 'OSD-2B-POLYP', 'OSD-MSP-SKIN', '1B', '99213', 'OS-WI-CONS', 'sa710b', 'SITE-3A', 'SITE-LOW', 'SITE-9Z', 'SITE-OFF', 'NOPE'],
            ['CPT4'],
        );

        $expected = ['SA701B' => '3A', 'OSD-2B-POLYP' => '2B', 'OSD-MSP-SKIN' => 'MSP', 'SA710B' => '1B', 'SITE-3A' => '3A'];
        ksort($expected);
        ksort($bands);
        $this->assertSame($expected, $bands);
    }

    #[Test]
    public function theResolverIgnoresACodeOfATypeThatIsNotATospType(): void
    {
        $this->seedForReal();

        $bands = self::resolver()->bands(['SA701B', 'OS-WI-CONS'], ['HCPCS']);

        $this->assertSame([], $bands, 'SA701B is CPT4 and OS-WI-CONS has no TOSP short text');
    }

    #[Test]
    public function theCatalogueFixtureBandsAreTheOnesTheDatabaseHolds(): void
    {
        $this->seedForReal();
        $bandOf = self::fixture()['band_of'] ?? null;
        $this->assertIsArray($bandOf);

        $resolved = self::resolver()->bands(array_map(strval(...), array_keys($bandOf)), ['CPT4']);

        ksort($bandOf);
        ksort($resolved);
        $this->assertSame($bandOf, $resolved);
    }

    #[Test]
    public function theBatchedResolverAnswersSeveralCodesInOneCallAndLeavesAnUnknownCodeOut(): void
    {
        $this->seedForReal();
        $logger = new SpyLogger();

        $bands = self::resolver($logger)->bands(['SA701B', 'SB802H', 'OSD-1C-SCRCOL', 'SA701B', 'ZZ-UNKNOWN', '99213'], ['CPT4']);

        ksort($bands);
        $this->assertSame(['OSD-1C-SCRCOL' => '1C', 'SA701B' => '3A', 'SB802H' => '5A'], $bands);
        $this->assertArrayNotHasKey('ZZ-UNKNOWN', $bands, 'an unknown code has no band, so the mapper sends it unchanged');
        $this->assertSame([], $logger->records, 'nothing was logged on the healthy path');
    }

    #[Test]
    public function anUnreadableManifestGivesNoBandsAndOneErrorRecordInsteadOfAnException(): void
    {
        $this->seedForReal();
        $logger = new SpyLogger();

        $bands = (new QueryUtilsTospBandResolver($logger, self::moduleDir() . '/data/catalogue/no-such.json'))->bands(['SA701B'], ['CPT4']);

        $this->assertSame([], $bands);
        $this->assertCount(1, $logger->records);
        $this->assertSame('error', $logger->records[0]['level']);
    }
}
