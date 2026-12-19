<?php

/**
 * Tests the label a clerk sees for the demo scenarios of the OmniSyn module.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Demo;

use OpenEMR\Modules\OmniSyn\Demo\DemoScenario;
use OpenEMR\Modules\OmniSyn\Demo\DemoScenarios;
use OpenEMR\Modules\OmniSyn\Demo\DemoScenarioSelector;
use OpenEMR\Modules\OmniSyn\Demo\PubpidReader;
use OpenEMR\Modules\OmniSyn\Provision\Catalogue\CodeEntry;
use OpenEMR\Modules\OmniSyn\Provision\CodeStore;
use OpenEMR\Modules\OmniSyn\Provision\DemoPatients;
use OpenEMR\Modules\OmniSyn\Provision\DemoResetMode;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class DemoScenarioLabelTest extends TestCase
{
    private const FILE = __DIR__ . '/../../../../../../interface/modules/custom_modules/oe-module-omnisyn/data/demo_scenarios.json';

    #[Test]
    public function theClerkSeesThatS18LeavesTheClaimTypeEmptyOnPurpose(): void
    {
        $s18 = $this->offeredScenarios()['S18'] ?? null;
        $this->assertInstanceOf(DemoScenario::class, $s18, 'S18 is offered for its demo patient');
        $title = strtolower($s18->title);
        $this->assertStringStartsWith('s18', $title);
        $this->assertStringContainsString('claim type', $title);
        $this->assertStringContainsString('on purpose', $title);
        $this->assertStringContainsString('empty', $title);
    }

    #[Test]
    public function noOtherScenarioCarriesTheEmptyClaimTypeNote(): void
    {
        $scenarios = $this->offeredScenarios();
        $this->assertGreaterThan(10, count($scenarios));
        foreach ($scenarios as $id => $scenario) {
            if ($id === 'S18') {
                continue;
            }
            $title = strtolower($scenario->title);
            $this->assertStringNotContainsString('on purpose', $title, $id);
            $this->assertStringNotContainsString('stays empty', $title, $id);
        }
    }

    /**
     * Every scenario the selector offers on a demo stack, keyed by id.
     *
     * @return array<string, DemoScenario>
     */
    private function offeredScenarios(): array
    {
        $scenarios = DemoScenarios::fromFile(self::FILE, new CollectingLogger());
        $pubpids = DemoPatients::pubpids();
        $reader = new class ($pubpids) implements PubpidReader {
            /** @param list<string> $pubpids */
            public function __construct(private readonly array $pubpids)
            {
            }

            public function pubpid(int $pid): ?string
            {
                return $this->pubpids[$pid - 1] ?? null;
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
        $selector = new DemoScenarioSelector(DemoResetMode::On, $scenarios, $reader, $codes);
        $offered = [];
        foreach (array_keys($pubpids) as $index) {
            foreach ($selector->forPatient($index + 1) as $scenario) {
                $offered[$scenario->id] = $scenario;
            }
        }
        return $offered;
    }
}
