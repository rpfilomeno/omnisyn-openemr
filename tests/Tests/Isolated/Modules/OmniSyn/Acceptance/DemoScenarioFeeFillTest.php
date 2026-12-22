<?php

/**
 * Plan demo-gross-fee-desync, criterion 5: the optional per-code fee loads, is validated, reaches fillData() as a string
 * (empty when none) and survives the selector that adds diagnosis descriptions.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance;

require_once dirname(__DIR__) . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Demo\DemoScenario;
use OpenEMR\Modules\OmniSyn\Demo\DemoScenarioCode;
use OpenEMR\Modules\OmniSyn\Demo\DemoScenarios;
use OpenEMR\Modules\OmniSyn\Demo\DemoScenarioSelector;
use OpenEMR\Modules\OmniSyn\Demo\DiagnosisDescriptions;
use OpenEMR\Modules\OmniSyn\Demo\PubpidReader;
use OpenEMR\Modules\OmniSyn\Provision\Catalogue\CodeEntry;
use OpenEMR\Modules\OmniSyn\Provision\CodeStore;
use OpenEMR\Modules\OmniSyn\Provision\DemoPatients;
use OpenEMR\Modules\OmniSyn\Provision\DemoResetMode;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Demo\CollectingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class DemoScenarioFeeFillTest extends TestCase
{
    private static function file(): string
    {
        return dirname(__DIR__, 6) . '/interface/modules/custom_modules/oe-module-omnisyn/data/demo_scenarios.json';
    }

    /**
     * @param list<array<string, mixed>> $scenarios
     */
    private static function json(array $scenarios): string
    {
        return json_encode(['demoProvider' => 'Doctor, Demo', 'scenarios' => $scenarios], JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, array<mixed>>
     */
    private static function fileEntries(): array
    {
        $decoded = json_decode((string) file_get_contents(self::file()), true, 512, JSON_THROW_ON_ERROR);
        $out = [];
        if (is_array($decoded) && is_array($decoded['scenarios'] ?? null)) {
            foreach ($decoded['scenarios'] as $entry) {
                if (is_array($entry) && is_string($entry['id'] ?? null)) {
                    $out[$entry['id']] = $entry;
                }
            }
        }
        return $out;
    }

    /**
     * @return list<DemoScenario>
     */
    private static function allScenarios(): array
    {
        $scenarios = DemoScenarios::fromFile(self::file(), new CollectingLogger());
        $all = [];
        foreach (DemoPatients::pubpids() as $pubpid) {
            foreach ($scenarios->forPatient($pubpid) as $scenario) {
                $all[$scenario->id] = $scenario;
            }
        }
        return array_values($all);
    }

    #[Test]
    public function theShippedFileLoadsAllFiftyOneScenariosWithNoLogEntry(): void
    {
        $logger = new CollectingLogger();
        $scenarios = DemoScenarios::fromFile(self::file(), $logger);
        $this->assertSame([], $logger->entries);
        $ids = [];
        foreach (DemoPatients::pubpids() as $pubpid) {
            foreach ($scenarios->forPatient($pubpid) as $scenario) {
                $ids[] = $scenario->id;
            }
        }
        $this->assertCount(51, array_unique($ids));
    }

    #[Test]
    public function fillDataCarriesTheFileFeeOrAnEmptyStringForEveryCodeOfEveryScenario(): void
    {
        $entries = self::fileEntries();
        $withFee = 0;
        foreach (self::allScenarios() as $scenario) {
            $fill = $scenario->fillData();
            $fileCodes = $entries[$scenario->id]['codes'] ?? null;
            $this->assertIsArray($fileCodes);
            $this->assertCount(count($fileCodes), $fill['codes'], $scenario->id);
            foreach ($fill['codes'] as $i => $code) {
                $this->assertIsArray($fileCodes[$i]);
                $expected = $fileCodes[$i]['fee'] ?? '';
                $this->assertSame($expected, $code['fee'], $scenario->id . ' ' . $code['code']);
                $this->assertSame($fileCodes[$i]['code'], $code['code']);
                if ($code['fee'] !== '') {
                    $withFee++;
                }
            }
        }
        $this->assertSame(17, $withFee, '16 single-code scenarios plus the S28 line');
    }

    #[Test]
    public function theCodeModelHoldsTheFeeAndDefaultsToEmpty(): void
    {
        $this->assertSame('', (new DemoScenarioCode('CPT4', 'X'))->fee);
        $code = new DemoScenarioCode('CPT4', 'X', false, '', '450');
        $this->assertSame('450', $code->fee);
        $this->assertSame('450', $code->withDescription('text')->fee);
        $this->assertSame('text', $code->withDescription('text')->description);
    }

    /**
     * @return array<string, array{mixed}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function badFeeProvider(): array
    {
        return [
            'letters' => ['abc'],
            'negative' => ['-5'],
            'zero' => ['0'],
            'zero with decimals' => ['0.00'],
            'int type' => [450],
            'float type' => [450.5],
            'three decimals' => ['1.234'],
            'thousands comma' => ['1,200'],
            'null' => [null],
            'list' => [['450']],
        ];
    }

    #[Test]
    #[DataProvider('badFeeProvider')]
    public function aMalformedFeeDropsOnlyThatScenarioWithOneLogEntry(mixed $fee): void
    {
        $json = self::json([
            ['id' => 'T1', 'title' => 'T1: good', 'patient' => 'SYN-P01', 'codes' => [['type' => 'CPT4', 'code' => 'SA710B', 'fee' => '450']]],
            ['id' => 'T2', 'title' => 'T2: bad fee', 'patient' => 'SYN-P01', 'codes' => [['type' => 'CPT4', 'code' => 'SA710B', 'fee' => $fee]]],
            ['id' => 'T3', 'title' => 'T3: no fee', 'patient' => 'SYN-P01', 'codes' => [['type' => 'CPT4', 'code' => 'SA710B']]],
        ]);
        $logger = new CollectingLogger();
        $list = DemoScenarios::fromJson($json, $logger)->forPatient('SYN-P01');
        $this->assertSame(['T1', 'T3'], array_map(static fn (DemoScenario $s): string => $s->id, $list));
        $this->assertCount(1, $logger->entries);
        $this->assertSame('450', $list[0]->fillData()['codes'][0]['fee']);
        $this->assertSame('', $list[1]->fillData()['codes'][0]['fee']);
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function goodFeeProvider(): array
    {
        return [
            'integer' => ['450'],
            'one decimal' => ['450.5'],
            'two decimals' => ['11000.00'],
            'small' => ['0.01'],
        ];
    }

    #[Test]
    #[DataProvider('goodFeeProvider')]
    public function aWellFormedFeeIsKeptVerbatim(string $fee): void
    {
        $json = self::json([
            ['id' => 'T1', 'title' => 'T1', 'patient' => 'SYN-P01', 'codes' => [['type' => 'CPT4', 'code' => 'SA710B', 'fee' => $fee]]],
        ]);
        $logger = new CollectingLogger();
        $list = DemoScenarios::fromJson($json, $logger)->forPatient('SYN-P01');
        $this->assertSame([], $logger->entries);
        $this->assertSame($fee, $list[0]->fillData()['codes'][0]['fee']);
    }

    #[Test]
    public function theFeeSurvivesTheSelectorThatAddsDescriptions(): void
    {
        $scenarios = DemoScenarios::fromFile(self::file(), new CollectingLogger());
        $reader = new class implements PubpidReader {
            public function pubpid(int $pid): string
            {
                return 'SYN-P01';
            }
        };
        $codes = new class implements CodeStore {
            public function typeId(string $typeKey): int
            {
                return 1;
            }

            public function exists(string $code, int $typeId): bool
            {
                return true;
            }

            public function existingCodes(int $typeId): array
            {
                return [];
            }

            public function insertEntry(CodeEntry $entry, int $typeId): int
            {
                return 0;
            }
        };
        $descriptions = new class implements DiagnosisDescriptions {
            public function describe(string $type, string $code): string
            {
                return $type === 'ICD10' ? 'Described ' . $code : '';
            }
        };
        $plain = (new DemoScenarioSelector(DemoResetMode::On, $scenarios, $reader, $codes))->forPatient(1);
        $described = (new DemoScenarioSelector(DemoResetMode::On, $scenarios, $reader, $codes, $descriptions))->forPatient(1);
        $this->assertNotSame([], $described);
        $this->assertCount(count($plain), $described);
        $fees = 0;
        foreach ($described as $i => $scenario) {
            $this->assertSame($plain[$i]->id, $scenario->id);
            foreach ($scenario->fillData()['codes'] as $j => $code) {
                $this->assertSame($plain[$i]->fillData()['codes'][$j]['fee'], $code['fee'], $scenario->id);
                if ($code['fee'] !== '') {
                    $fees++;
                }
            }
        }
        $this->assertGreaterThan(0, $fees);
        $ids = array_map(static fn (DemoScenario $s): string => $s->id, $described);
        $this->assertContains('S05', $ids);
        foreach ($described as $scenario) {
            if ($scenario->id === 'S05') {
                $this->assertSame('6800', $scenario->fillData()['codes'][0]['fee']);
            }
        }
    }
}
