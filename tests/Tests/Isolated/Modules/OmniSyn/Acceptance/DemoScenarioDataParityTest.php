<?php

/**
 * Plan fee-sheet-scenario-dropdown, criteria 1, 2, 7, 8, 15, 16 (data half): the module's data/demo_scenarios.json agrees
 * with the walkthrough's capture/scenarios.json for every fee step, and every value it carries is accepted by the toolbar.
 *
 * The data file is an object holding the scenario list under "scenarios"; each scenario uses the same keys as the capture
 * file (id, title, patient, codes, panel, extra, oncologyLines, encounterDate).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance;

require_once dirname(__DIR__) . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Mapping\ClerkFieldCatalog;
use OpenEMR\Modules\OmniSyn\Provision\DemoPatients;
use OpenEMR\Modules\OmniSyn\Web\ResultPresenter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class DemoScenarioDataParityTest extends TestCase
{
    /**
     * Plan all-48-scenarios 2.7: dropdown-only scenarios. They are not steps of capture/scenarios.json (that would be 54
     * new screenshots and a full recapture); the live run checks them and AllScenariosDataTest pins their values.
     * Every other id of the data file must still be a capture fee step.
     */
    private const DROPDOWN_ONLY = [
        'S04', 'S05', 'S06', 'S07', 'S09', 'S11', 'S13', 'S14', 'S15', 'S16', 'S17', 'S19', 'S20', 'S21', 'S23', 'S24',
        'S27', 'S28', 'S29', 'S30', 'S32', 'S42', 'S43', 'S45', 'S46', 'S47', 'S48',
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
     * @return list<array{string, string}> type and code of every line, in order
     */
    private static function codePairs(mixed $codes): array
    {
        $pairs = [];
        foreach (self::arr($codes) as $code) {
            $row = self::arr($code);
            $pairs[] = [self::str($row['type'] ?? null), self::str($row['code'] ?? null)];
        }
        return $pairs;
    }

    /**
     * @return array<string, array<array-key, mixed>> fee steps of the capture file by id
     */
    private static function source(): array
    {
        $file = self::readJson(self::root() . '/docs/omnisyn/walkthrough/capture/scenarios.json');
        $out = [];
        foreach (self::arr($file['steps'] ?? null) as $step) {
            $row = self::arr($step);
            if (($row['kind'] ?? null) === 'fee') {
                $out[self::str($row['id'] ?? null)] = $row;
            }
        }
        return $out;
    }

    /**
     * @return array<string, array<array-key, mixed>> scenarios of the module data file by id
     */
    private static function data(): array
    {
        $file = self::readJson(self::root() . '/interface/modules/custom_modules/oe-module-omnisyn/data/demo_scenarios.json');
        $out = [];
        foreach (self::arr($file['scenarios'] ?? null) as $entry) {
            $row = self::arr($entry);
            $id = self::str($row['id'] ?? null);
            self::assertArrayNotHasKey($id, $out, 'duplicate scenario id ' . $id);
            $out[$id] = $row;
        }
        return $out;
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function feeStepIds(): array
    {
        $ids = [];
        foreach (array_keys(self::source()) as $id) {
            $ids[$id] = [$id];
        }
        return $ids;
    }

    #[Test]
    #[DataProvider('feeStepIds')]
    public function everyFeeStepIsListedAndAgreesWithTheCaptureFile(string $id): void
    {
        $source = self::source()[$id];
        $data = self::data();
        $this->assertArrayHasKey($id, $data);
        $row = $data[$id];
        $this->assertSame($source['patient'], $row['patient'], $id . ' patient');
        $this->assertSame($source['title'], $row['title'], $id . ' title');
        $this->assertSame(self::codePairs($source['codes'] ?? null), self::codePairs($row['codes'] ?? null), $id . ' codes (same order)');
        $this->assertEquals($source['panel'] ?? [], $row['panel'] ?? [], $id . ' panel');
        $this->assertEquals($source['extra'] ?? [], $row['extra'] ?? [], $id . ' extra');
        $this->assertEquals($source['oncologyLines'] ?? [], $row['oncologyLines'] ?? [], $id . ' oncologyLines');
        $this->assertSame($source['encounterDate'] ?? null, $row['encounterDate'] ?? null, $id . ' encounterDate');
    }

    #[Test]
    public function dataFileListsNothingThatIsNotAFeeStep(): void
    {
        $source = self::source();
        $this->assertCount(27, array_intersect(self::DROPDOWN_ONLY, array_keys(self::data())), 'dropdown-only ids present in the data file');
        foreach (self::DROPDOWN_ONLY as $id) {
            $this->assertArrayNotHasKey($id, $source, $id . ' is on the allowlist but is a capture step: remove it from the list');
        }
        foreach (array_keys(self::data()) as $id) {
            if (in_array($id, self::DROPDOWN_ONLY, true)) {
                continue;
            }
            $this->assertArrayHasKey($id, $source, $id . ' is not a kind "fee" step of capture/scenarios.json');
        }
    }

    #[Test]
    public function dataFileCarriesNoScreenshotOrExpectationFields(): void
    {
        foreach (self::data() as $id => $row) {
            $this->assertArrayNotHasKey('expected', $row, $id);
            $this->assertArrayNotHasKey('slug', $row, $id);
        }
    }

    #[Test]
    public function everyScenarioBelongsToADemoPatient(): void
    {
        foreach (self::data() as $id => $row) {
            $this->assertContains(self::str($row['patient'] ?? null), DemoPatients::pubpids(), $id);
        }
    }

    /**
     * Criteria 1 and 2: the list a patient sees is that patient's fee steps and no one else's.
     */
    #[Test]
    public function perPatientListsEqualTheCaptureFileGroupedByPatient(): void
    {
        $expected = [];
        foreach (self::source() as $id => $step) {
            $expected[self::str($step['patient'] ?? null)][] = $id;
        }
        $actual = [];
        foreach (self::data() as $id => $row) {
            if (in_array($id, self::DROPDOWN_ONLY, true)) {
                continue;
            }
            $actual[self::str($row['patient'] ?? null)][] = $id;
        }
        ksort($expected);
        ksort($actual);
        $this->assertSame($expected, $actual);
        $this->assertNotContains('S18', $actual['SYN-P01']);
        $this->assertNotContains('S01', $actual['SYN-P06']);
    }

    #[Test]
    public function fillValuesOfTheNamedScenariosAreTheWalkthroughValues(): void
    {
        $data = self::data();
        $this->assertSame([['CPT4', 'SA710B']], self::codePairs($data['S01']['codes'] ?? null));
        $s01Panel = self::arr($data['S01']['panel'] ?? null);
        $this->assertSame('DAY_SURGERY', $s01Panel['careSetting'] ?? null);
        $this->assertSame('2200', self::str($s01Panel['gross'] ?? null));
        $this->assertSame('DAY_SURGERY', $s01Panel['claimType'] ?? null);
        $this->assertSame([['CPT4', 'SA706B'], ['CPT4', 'SA701B']], self::codePairs($data['S03']['codes'] ?? null));
        $this->assertSame(
            [['HCPCS', 'OS-ONC-PEMB'], ['HCPCS', 'OS-ONC-PALB'], ['HCPCS', 'OS-ONC-SVC']],
            self::codePairs($data['S31']['codes'] ?? null),
        );
        $s31Panel = self::arr($data['S31']['panel'] ?? null);
        $this->assertSame('ONCOLOGY', $s31Panel['claimType'] ?? null);
        $this->assertSame('OUTPATIENT', $s31Panel['careSetting'] ?? null);
        $this->assertSame('3500', $s31Panel['gross'] ?? null);
        $lines = [];
        foreach (self::arr($data['S31']['oncologyLines'] ?? null) as $line) {
            $row = self::arr($line);
            $lines[] = [self::str($row['type'] ?? null), self::str($row['amount'] ?? null)];
        }
        $this->assertSame([['CDL_DRUG', '2000'], ['CDL_DRUG', '800'], ['SERVICE', '700']], $lines);
        $this->assertSame('SOC_OUTPATIENT', self::arr($data['S12']['panel'] ?? null)['claimType'] ?? null);
        $this->assertSame(['referral' => 'POLYCLINIC', 'service' => 'SCAN'], $data['S12']['extra'] ?? null);
        $this->assertSame('2026-11-27', $data['S44']['encounterDate'] ?? null);
        $this->assertSame('2026-11-27', $data['S36']['encounterDate'] ?? null);
    }

    /**
     * Criterion 16, data half.
     */
    #[Test]
    public function everyExtraKeyClaimTypeAndCareSettingIsAccepted(): void
    {
        foreach (self::data() as $id => $row) {
            foreach (array_keys(self::arr($row['extra'] ?? [])) as $key) {
                $this->assertNotNull(ClerkFieldCatalog::find((string) $key), $id . ' extra key ' . $key);
            }
            $panel = self::arr($row['panel'] ?? []);
            if ($id === 'S18') {
                // The only scenario that keeps the claim type empty: a claim type changes its live answer to ADVISORY.
                $this->assertArrayNotHasKey('claimType', $panel, $id);
            } else {
                $this->assertContains($panel['claimType'] ?? null, ResultPresenter::CLAIM_TYPES, $id);
            }
            $this->assertContains($panel['careSetting'] ?? null, ResultPresenter::CARE_SETTINGS, $id);
            foreach (self::arr($row['oncologyLines'] ?? []) as $line) {
                $this->assertContains(self::arr($line)['type'] ?? null, ClerkFieldCatalog::LINE_ITEM_TYPES, $id);
            }
        }
    }
}
