<?php

/**
 * Plan scenario-toolbar-autofill, criteria 1 to 4 and 6: every demo scenario sets claim type, care setting and Gross SGD,
 * each equal to the plan's value table, and the walkthrough README names the same three values per scenario.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Demo;

require_once dirname(__DIR__) . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Demo\DemoScenarios;
use OpenEMR\Modules\OmniSyn\Web\ResultPresenter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class DemoScenarioPanelValuesTest extends TestCase
{
    private const MODULE = '/interface/modules/custom_modules/oe-module-omnisyn';

    /**
     * The contract of the plan: id => [claim type, care setting, gross].
     *
     * An empty claim type string means "left empty on purpose" (see BLANK_CLAIM_TYPE).
     *
     * @var array<string, array{string, string, string}>
     */
    private const TABLE = [
        'S01' => ['DAY_SURGERY', 'DAY_SURGERY', '2200'],
        'S02' => ['DAY_SURGERY', 'DAY_SURGERY', '1600'],
        'S03' => ['DAY_SURGERY', 'DAY_SURGERY', '4800'],
        'S18' => ['', 'DAY_SURGERY', '3800'],
        'S08' => ['DAY_SURGERY', 'DAY_SURGERY', '6200'],
        'ERR-15' => ['DAY_SURGERY', 'DAY_SURGERY', '210'],
        'ERR-18' => ['DAY_SURGERY', 'DAY_SURGERY', '6200'],
        'S10' => ['CDMP', 'OUTPATIENT', '110'],
        'S12' => ['SOC_OUTPATIENT', 'OUTPATIENT', '580'],
        'S25' => ['DAY_SURGERY', 'DAY_SURGERY', '5200'],
        'S31' => ['ONCOLOGY', 'OUTPATIENT', '3500'],
        'S44' => ['PERSONAL_ACCIDENT', 'OUTPATIENT', '1350'],
        'S33' => ['PRE_POST', 'OUTPATIENT', '640'],
        'ERR-25' => ['COB', 'OUTPATIENT', '5200'],
        'UNPRICED' => ['DAY_SURGERY', 'DAY_SURGERY', '4800'],
        'S34' => ['WORK_INJURY', 'OUTPATIENT', '450'],
        'S35' => ['WORK_INJURY', 'OUTPATIENT', '450'],
        'S36' => ['WORK_INJURY', 'OUTPATIENT', '5000'],
        'S37' => ['WORK_INJURY', 'OUTPATIENT', '3200'],
        'S38' => ['WORK_INJURY', 'OUTPATIENT', '800'],
        'S39' => ['WORK_INJURY', 'OUTPATIENT', '250'],
        'S40' => ['WORK_INJURY', 'OUTPATIENT', '180'],
        'S22' => ['DAY_SURGERY', 'DAY_SURGERY', '6200'],
        'S26' => ['DAY_SURGERY', 'DAY_SURGERY', '8750'],
        'S04' => ['DAY_SURGERY', 'DAY_SURGERY', '5500'],
        'S05' => ['DAY_SURGERY', 'INPATIENT', '6800'],
        'S06' => ['DAY_SURGERY', 'DAY_SURGERY', '8900'],
        'S07' => ['DAY_SURGERY', 'DAY_SURGERY', '1100'],
        'S09' => ['CDMP', 'OUTPATIENT', '135'],
        'S11' => ['CDMP', 'OUTPATIENT', '420'],
        'S13' => ['SOC_OUTPATIENT', 'OUTPATIENT', '85'],
        'S14' => ['SOC_OUTPATIENT', 'OUTPATIENT', '240'],
        'S15' => ['SOC_OUTPATIENT', 'OUTPATIENT', '210'],
        'S16' => ['SOC_OUTPATIENT', 'OUTPATIENT', '210'],
        'S17' => ['ACUTE_GP', 'OUTPATIENT', '65'],
        'S19' => ['PERSONAL_ACCIDENT', 'OUTPATIENT', '480'],
        'S20' => ['PERSONAL_ACCIDENT', 'OUTPATIENT', '350'],
        'S21' => ['DAY_SURGERY', 'DAY_SURGERY', '6500'],
        'S23' => ['WORK_INJURY', 'INPATIENT', '22000'],
        'S24' => ['SOC_OUTPATIENT', 'OUTPATIENT', '240'],
        'S27' => ['DAY_SURGERY', 'DAY_SURGERY', '5500'],
        'S28' => ['DAY_SURGERY', 'DAY_SURGERY', '4200'],
        'S29' => ['DAY_SURGERY', 'DAY_SURGERY', '1600'],
        'S30' => ['DAY_SURGERY', 'DAY_SURGERY', '22000'],
        'S32' => ['COB', 'OUTPATIENT', '5200'],
        'S42' => ['DAY_SURGERY', 'DAY_SURGERY', '5500'],
        'S43' => ['WORK_INJURY', 'OUTPATIENT', '380'],
        'S45' => ['PERSONAL_ACCIDENT', 'OUTPATIENT', '11000'],
        'S46' => ['PERSONAL_ACCIDENT', 'OUTPATIENT', '1200'],
        'S47' => ['PERSONAL_ACCIDENT', 'OUTPATIENT', '480'],
        'S48' => ['PERSONAL_ACCIDENT', 'OUTPATIENT', '2400'],
    ];

    /**
     * The only scenarios allowed to leave the claim type empty. Live finding: sending claim type DAY_SURGERY changes the
     * answer of S18 from STATUTORY_OVERRIDE to ADVISORY on the real OmniSyn engine, which derives the override only when
     * no claim type is sent.
     */
    private const BLANK_CLAIM_TYPE = ['S18'];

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
     * @return array<string, array<array-key, mixed>> scenarios of the data file by id
     */
    private static function data(): array
    {
        $file = self::readJson(self::root() . self::MODULE . '/data/demo_scenarios.json');
        $out = [];
        foreach (self::arr($file['scenarios'] ?? null) as $entry) {
            $row = self::arr($entry);
            $out[self::str($row['id'] ?? null)] = $row;
        }
        return $out;
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function scenarioIds(): array
    {
        $ids = [];
        foreach (array_keys(self::data()) as $id) {
            $ids[$id] = [$id];
        }
        return $ids;
    }

    #[Test]
    public function theTableCoversExactlyTheScenariosOfTheDataFile(): void
    {
        $this->assertEqualsCanonicalizing(array_keys(self::TABLE), array_keys(self::data()));
        $this->assertCount(count(self::TABLE), self::data());
    }

    #[Test]
    #[DataProvider('scenarioIds')]
    public function everyScenarioSetsAllThreeValidPanelValues(string $id): void
    {
        $panel = self::arr(self::data()[$id]['panel'] ?? null);
        $this->assertArrayHasKey('careSetting', $panel, $id);
        $this->assertArrayHasKey('gross', $panel, $id);
        if (in_array($id, self::BLANK_CLAIM_TYPE, true)) {
            $this->assertArrayNotHasKey('claimType', $panel, $id . ' keeps the claim type empty');
        } else {
            $this->assertArrayHasKey('claimType', $panel, $id);
            $this->assertContains($panel['claimType'], ResultPresenter::CLAIM_TYPES, $id . ' claim type');
        }
        $this->assertContains($panel['careSetting'], ResultPresenter::CARE_SETTINGS, $id . ' care setting');
        $gross = self::str($panel['gross']);
        $this->assertMatchesRegularExpression('/^\d+(\.\d{1,2})?$/', $gross, $id . ' gross is a plain number with at most two decimals');
        $this->assertGreaterThan(0.0, (float) $gross, $id . ' gross');
    }

    #[Test]
    #[DataProvider('scenarioIds')]
    public function everyScenarioPanelEqualsThePlanTable(string $id): void
    {
        $this->assertArrayHasKey($id, self::TABLE, $id . ' is missing from the plan table');
        $panel = self::arr(self::data()[$id]['panel'] ?? null);
        [$claim, $care, $gross] = self::TABLE[$id];
        $this->assertSame($claim === '' ? null : $claim, $panel['claimType'] ?? null, $id . ' claim type');
        $this->assertSame($care, $panel['careSetting'] ?? null, $id . ' care setting');
        $this->assertSame($gross, $panel['gross'] ?? null, $id . ' gross');
    }

    #[Test]
    public function s18IsTheOnlyScenarioAllowedAnEmptyClaimType(): void
    {
        $blank = [];
        foreach (self::data() as $id => $row) {
            $claim = self::arr($row['panel'] ?? null)['claimType'] ?? '';
            if ($claim === '') {
                $blank[] = $id;
            }
        }
        $this->assertSame(self::BLANK_CLAIM_TYPE, $blank, 'only S18 may have an empty claim type');
        $this->assertSame(['S18'], array_values(array_intersect(array_keys(self::data()), self::BLANK_CLAIM_TYPE)), 'the allowance is for S18 alone and S18 is in the data file');
    }

    #[Test]
    public function theLoaderDropsNoScenarioAndFillDataCarriesAllThreeValues(): void
    {
        $logger = new CollectingLogger();
        $loaded = DemoScenarios::fromFile(self::root() . self::MODULE . '/data/demo_scenarios.json', $logger);
        $this->assertSame([], $logger->entries, 'nothing is dropped or logged');
        $patients = [];
        foreach (self::data() as $row) {
            $patients[self::str($row['patient'] ?? null)] = true;
        }
        $fills = [];
        foreach (array_keys($patients) as $pubpid) {
            foreach ($loaded->forPatient($pubpid) as $scenario) {
                $fills[$scenario->id] = $scenario->fillData();
            }
        }
        $this->assertCount(count(self::data()), $fills, 'the loader returns as many scenarios as the file has');
        foreach ($fills as $id => $fill) {
            if (!in_array($id, self::BLANK_CLAIM_TYPE, true)) {
                $this->assertNotSame('', $fill['claimType'], $id . ' claimType');
            }
            $this->assertNotSame('', $fill['careSetting'], $id . ' careSetting');
            $this->assertNotSame('', $fill['gross'], $id . ' gross');
            $this->assertSame(self::TABLE[$id][0], $fill['claimType'], $id);
            $this->assertSame(self::TABLE[$id][1], $fill['careSetting'], $id);
            $this->assertSame(self::TABLE[$id][2], $fill['gross'], $id);
        }
    }

    #[Test]
    public function s31GrossIsTheSumOfItsThreeLineFeesAndOfItsOncologyLines(): void
    {
        $s31 = self::data()['S31'];
        $this->assertSame('3500', self::arr($s31['panel'] ?? null)['gross'] ?? null);
        $fees = [];
        foreach (self::readJsonList(self::root() . self::MODULE . '/data/catalogue/services.json') as $svc) {
            $fees[self::str($svc['code'] ?? null)] = self::str($svc['fee'] ?? null);
        }
        $feeSum = 0.0;
        $codes = self::arr($s31['codes'] ?? null);
        $this->assertCount(3, $codes);
        foreach ($codes as $code) {
            $codeName = self::str(self::arr($code)['code'] ?? null);
            $this->assertArrayHasKey($codeName, $fees);
            $feeSum += (float) $fees[$codeName];
        }
        $lineSum = 0.0;
        foreach (self::arr($s31['oncologyLines'] ?? null) as $line) {
            $lineSum += (float) self::str(self::arr($line)['amount'] ?? null);
        }
        $gross = (float) self::str(self::arr($s31['panel'] ?? null)['gross'] ?? null);
        $this->assertEqualsWithDelta($feeSum, $gross, 0.001, 'sum of the fees of the three codes');
        $this->assertEqualsWithDelta($lineSum, $gross, 0.001, 'sum of the oncology line amounts');
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private static function readJsonList(string $path): array
    {
        $rows = [];
        foreach (self::readJson($path) as $row) {
            $rows[] = self::arr($row);
        }
        return $rows;
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function readmeScenarioIds(): array
    {
        // Plan all-48-scenarios 2.7: the dropdown-only scenarios are not capture steps, so the README has no step block
        // for them (their coverage row is checked by AllScenariosDataTest). Every capture step keeps its check.
        $capture = self::readJson(self::root() . '/docs/omnisyn/walkthrough/capture/scenarios.json');
        $fee = [];
        foreach (self::arr($capture['steps'] ?? null) as $step) {
            $row = self::arr($step);
            if (($row['kind'] ?? null) === 'fee') {
                $fee[self::str($row['id'] ?? null)] = true;
            }
        }
        return array_intersect_key(self::scenarioIds(), $fee);
    }

    #[Test]
    #[DataProvider('readmeScenarioIds')]
    public function theReadmePanelSentenceNamesTheThreeValues(string $id): void
    {
        $readme = (string) file_get_contents(self::root() . '/docs/omnisyn/walkthrough/README.md');
        $this->assertSame(
            1,
            preg_match('/<!-- BEGIN step:' . preg_quote($id, '/') . ' -->(.*?)<!-- END step:' . preg_quote($id, '/') . ' -->/s', $readme, $section),
            $id . ' has a README step marker',
        );
        $this->assertSame(1, preg_match('/Panel: (.*?)(?= "More OmniSyn fields"| Press \*\*|\n)/s', $section[1], $panel), $id . ' has a Panel sentence');
        [$claim, $care, $gross] = self::TABLE[$id];
        if ($claim === '') {
            $this->assertStringNotContainsString('Claim type `', $panel[1], $id . ' README names no claim type value');
            $this->assertMatchesRegularExpression(
                '/claim type[^.\n]{0,120}left empty on purpose|left empty on purpose[^.\n]{0,120}claim type/i',
                $section[1],
                $id . ' step block says the claim type is left empty on purpose',
            );
        } else {
            $this->assertStringContainsString('Claim type `' . $claim . '`', $panel[1], $id . ' claim type in README');
        }
        $this->assertStringContainsString('Care setting `' . $care . '`', $panel[1], $id . ' care setting in README');
        $this->assertStringContainsString('Gross SGD `' . $gross . '`', $panel[1], $id . ' gross in README');
    }

    #[Test]
    public function theFillSectionSaysClaimTypeCareSettingAndGrossAreFilled(): void
    {
        $readme = (string) file_get_contents(self::root() . '/docs/omnisyn/walkthrough/README.md');
        $this->assertSame(1, preg_match('/^### Fill a scenario from the fee sheet\n(.*?)(?=^#{2,3} )/ms', $readme, $section));
        $this->assertMatchesRegularExpression('/claim type, care setting,? (and )?gross/i', $section[1]);
        $this->assertDoesNotMatchRegularExpression('/(stay|stays|left|leaves|leave)( \w+)? (empty|blank)|not filled/i', $section[1]);
    }
}
