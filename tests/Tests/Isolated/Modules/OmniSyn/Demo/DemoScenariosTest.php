<?php

/**
 * Tests the demo scenario loader and selector of the OmniSyn module.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Demo;

use OpenEMR\Modules\OmniSyn\Demo\DemoScenarios;
use OpenEMR\Modules\OmniSyn\Demo\DemoScenarioSelector;
use OpenEMR\Modules\OmniSyn\Demo\PubpidReader;
use OpenEMR\Modules\OmniSyn\Provision\Catalogue\CodeEntry;
use OpenEMR\Modules\OmniSyn\Provision\CodeStore;
use OpenEMR\Modules\OmniSyn\Provision\DemoResetMode;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class DemoScenariosTest extends TestCase
{
    private const FILE = __DIR__ . '/../../../../../../interface/modules/custom_modules/oe-module-omnisyn/data/demo_scenarios.json';

    #[Test]
    public function theShippedFileLoadsEveryScenarioWithoutLogging(): void
    {
        $logger = $this->logger();
        $scenarios = DemoScenarios::fromFile(self::FILE, $logger);
        $this->assertSame([], $logger->entries);
        $ids = array_map(
            static fn ($scenario): string => $scenario->id,
            $scenarios->forPatient('SYN-P01'),
        );
        $this->assertSame(['S01', 'S02', 'S03', 'ERR-18', 'S44', 'UNPRICED', 'S22', 'S26'], array_slice($ids, 0, 8));
        // PR #28 made the former dropdown-only scenarios of SYN-P01 capture steps; they follow the first eight, in any order.
        $this->assertEqualsCanonicalizing(['S04', 'S05', 'S06', 'S07', 'S19', 'S20', 'S45'], array_slice($ids, 8));
    }

    #[Test]
    public function aScenarioWithAnUnknownExtraKeyIsDroppedWithOneLogEntry(): void
    {
        $logger = $this->logger();
        $json = json_encode(['demoProvider' => 'Doctor, Demo', 'scenarios' => [
            ['id' => 'A', 'title' => 'A', 'patient' => 'SYN-P01', 'codes' => [['type' => 'CPT4', 'code' => 'X']], 'extra' => ['nope' => '1']],
            ['id' => 'B', 'title' => 'B', 'patient' => 'SYN-P01', 'codes' => [['type' => 'CPT4', 'code' => 'Y']], 'panel' => ['claimType' => 'COB']],
        ]], JSON_THROW_ON_ERROR);
        $scenarios = DemoScenarios::fromJson($json, $logger);
        $this->assertCount(1, $logger->entries);
        $this->assertSame(['B'], array_map(static fn ($scenario): string => $scenario->id, $scenarios->forPatient('SYN-P01')));
    }

    #[Test]
    public function brokenJsonGivesNoScenarios(): void
    {
        $logger = $this->logger();
        $this->assertSame([], DemoScenarios::fromJson('{', $logger)->forPatient('SYN-P01'));
        $this->assertCount(1, $logger->entries);
    }

    #[Test]
    public function theSelectorOffersNothingOffDemoOrForARealPatient(): void
    {
        $scenarios = DemoScenarios::fromFile(self::FILE, $this->logger());
        $reader = new class implements PubpidReader {
            public function pubpid(int $pid): string
            {
                return $pid === 1 ? 'SYN-P01' : 'REAL-1';
            }
        };
        $codes = $this->codes(false);
        $this->assertSame([], (new DemoScenarioSelector(DemoResetMode::Off, $scenarios, $reader, $codes))->forPatient(1));
        $on = new DemoScenarioSelector(DemoResetMode::On, $scenarios, $reader, $codes);
        $this->assertSame([], $on->forPatient(2));
        $ids = array_map(static fn ($scenario): string => $scenario->id, $on->forPatient(1));
        $this->assertNotContains('UNPRICED', $ids, 'the site-local code is absent');
        $this->assertContains('S01', $ids);
        $withCode = new DemoScenarioSelector(DemoResetMode::On, $scenarios, $reader, $this->codes(true));
        $this->assertContains('UNPRICED', array_map(static fn ($scenario): string => $scenario->id, $withCode->forPatient(1)));
    }

    private function codes(bool $exists): CodeStore
    {
        return new class ($exists) implements CodeStore {
            public function __construct(private readonly bool $exists)
            {
            }

            public function typeId(string $typeKey): int
            {
                return 1;
            }

            public function exists(string $code, int $typeId): bool
            {
                return $this->exists;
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
    }

    private function logger(): CollectingLogger
    {
        return new CollectingLogger();
    }
}
