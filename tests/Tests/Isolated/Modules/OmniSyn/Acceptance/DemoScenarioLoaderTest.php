<?php

/**
 * Plan fee-sheet-scenario-dropdown, criterion 16 (loader half): an unknown extra key drops that scenario, logs once, and
 * throws nothing; a missing file or invalid JSON gives no scenarios and one log entry.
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
use OpenEMR\Modules\OmniSyn\Demo\DemoScenarios;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Demo\CollectingLogger;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class DemoScenarioLoaderTest extends TestCase
{
    /**
     * @param list<array<string, mixed>> $scenarios
     */
    private static function json(array $scenarios): string
    {
        return json_encode(['demoProvider' => 'Doctor, Demo', 'scenarios' => $scenarios], JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<DemoScenario> $list
     * @return list<string>
     */
    private static function ids(array $list): array
    {
        return array_map(static fn (DemoScenario $s): string => $s->id, $list);
    }

    #[Test]
    public function unknownExtraKeyDropsOnlyThatScenarioAndLogsOnce(): void
    {
        $json = self::json([
            ['id' => 'T1', 'title' => 'T1: good', 'patient' => 'SYN-P01', 'codes' => [['type' => 'CPT4', 'code' => 'SA710B']], 'panel' => ['careSetting' => 'DAY_SURGERY', 'gross' => '2200']],
            ['id' => 'T2', 'title' => 'T2: bad key', 'patient' => 'SYN-P01', 'codes' => [['type' => 'CPT4', 'code' => 'SA710B']], 'extra' => ['no_such_key' => 'x']],
        ]);
        $logger = new CollectingLogger();
        $list = DemoScenarios::fromJson($json, $logger)->forPatient('SYN-P01');
        $this->assertSame(['T1'], self::ids($list));
        $this->assertSame('Doctor, Demo', $list[0]->provider);
        $this->assertCount(1, $logger->entries);
    }

    #[Test]
    public function otherPatientsGetNoScenariosOfThisOne(): void
    {
        $json = self::json([
            ['id' => 'T1', 'title' => 'T1', 'patient' => 'SYN-P01', 'codes' => [['type' => 'CPT4', 'code' => 'SA710B']]],
        ]);
        $logger = new CollectingLogger();
        $this->assertSame([], DemoScenarios::fromJson($json, $logger)->forPatient('SYN-P06'));
        $this->assertSame([], $logger->entries);
    }

    #[Test]
    public function invalidJsonGivesNoScenariosAndOneLogEntry(): void
    {
        $logger = new CollectingLogger();
        $this->assertSame([], DemoScenarios::fromJson('{not json', $logger)->forPatient('SYN-P01'));
        $this->assertCount(1, $logger->entries);
    }

    #[Test]
    public function missingFileGivesNoScenariosAndOneLogEntry(): void
    {
        $logger = new CollectingLogger();
        $scenarios = DemoScenarios::fromFile(__DIR__ . '/no-such-file.json', $logger);
        $this->assertSame([], $scenarios->forPatient('SYN-P01'));
        $this->assertCount(1, $logger->entries);
    }
}
