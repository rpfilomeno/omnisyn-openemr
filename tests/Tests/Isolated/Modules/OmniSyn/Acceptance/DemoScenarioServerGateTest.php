<?php

/**
 * Plan fee-sheet-scenario-dropdown, criteria 3, 4, 5 and 9 (server side): what the init response of the check endpoint
 * offers, for the real data file, by stack mode and patient.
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
use OpenEMR\Modules\OmniSyn\Demo\DemoScenarioSelector;
use OpenEMR\Modules\OmniSyn\Demo\PubpidReader;
use OpenEMR\Modules\OmniSyn\Provision\Catalogue\CodeEntry;
use OpenEMR\Modules\OmniSyn\Provision\DemoResetMode;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Demo\CollectingLogger;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Provision\Catalogue\MemoryCodeStore;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ControllerRig;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class DemoScenarioServerGateTest extends TestCase
{
    private const MODULE = '/interface/modules/custom_modules/oe-module-omnisyn';

    private static function pubpids(?string $pubpid): PubpidReader
    {
        return new class ($pubpid) implements PubpidReader {
            public function __construct(private readonly ?string $pubpid)
            {
            }

            public function pubpid(int $pid): ?string
            {
                return $this->pubpid;
            }
        };
    }

    private static function selector(DemoResetMode $mode, ?string $pubpid, bool $siteLocalCodeExists): DemoScenarioSelector
    {
        $store = new MemoryCodeStore(['CPT4' => 1]);
        if ($siteLocalCodeExists) {
            $store->insertEntry(new CodeEntry('CPT4', 'SITE-LOCAL-1', 'Site-local procedure', 'Site-local', '4800', 'Other'), 1);
        }
        $scenarios = DemoScenarios::fromFile(dirname(__DIR__, 6) . self::MODULE . '/data/demo_scenarios.json', new CollectingLogger());
        return new DemoScenarioSelector($mode, $scenarios, self::pubpids($pubpid), $store);
    }

    /**
     * @return list<string> the fee step ids of the capture file for one patient, in file order
     */
    private static function captureIds(string $pubpid): array
    {
        $file = json_decode((string) file_get_contents(dirname(__DIR__, 6) . '/docs/omnisyn/walkthrough/capture/scenarios.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($file);
        $steps = $file['steps'] ?? null;
        self::assertIsArray($steps);
        $ids = [];
        foreach ($steps as $step) {
            if (is_array($step) && ($step['kind'] ?? null) === 'fee' && ($step['patient'] ?? null) === $pubpid && is_string($step['id'] ?? null)) {
                $ids[] = $step['id'];
            }
        }
        return $ids;
    }

    /**
     * @return list<string> the option values of the dropdown in the init response
     */
    private function offered(DemoScenarioSelector $selector): array
    {
        $rig = new ControllerRig($this);
        $response = $rig->check($selector)->handle($rig->post(['action' => 'init']));
        $payload = ControllerRig::decode($response);
        $this->assertSame('init', $payload['state']);
        $html = $payload['html'];
        $this->assertIsString($html);
        $this->assertStringContainsString('id="omnisyn-toolbar"', $html);
        preg_match_all('/<option value="([^"]+)" data-fill=/', $html, $m);
        return $m[1];
    }

    #[Test]
    public function demoModeOffOffersNothingEvenForADemoPatient(): void
    {
        $selector = self::selector(DemoResetMode::Off, 'SYN-P01', true);
        $this->assertSame([], $selector->forPatient(ControllerRig::PID));
        $rig = new ControllerRig($this);
        $html = ControllerRig::decode($rig->check($selector)->handle($rig->post(['action' => 'init'])))['html'];
        $this->assertIsString($html);
        $this->assertStringNotContainsString('omnisyn-demo-scenario', $html);
        $this->assertSame([], $this->offered($selector));
    }

    #[Test]
    public function aPatientThatIsNotASyntheticDemoPatientGetsNothing(): void
    {
        foreach (['PUB-123', 'syn-p01', 'SYN-P99', ''] as $pubpid) {
            $selector = self::selector(DemoResetMode::On, $pubpid, true);
            $this->assertSame([], $selector->forPatient(ControllerRig::PID), $pubpid);
            $this->assertSame([], $this->offered($selector), $pubpid);
        }
        $this->assertSame([], self::selector(DemoResetMode::On, null, true)->forPatient(ControllerRig::PID));
        $this->assertSame([], self::selector(DemoResetMode::On, 'SYN-P01', true)->forPatient(0));
    }

    #[Test]
    public function syntheticPatientOneGetsExactlyItsFeeStepsFromTheCaptureFile(): void
    {
        $selector = self::selector(DemoResetMode::On, 'SYN-P01', true);
        $expected = self::captureIds('SYN-P01');
        $this->assertNotContains('S18', $expected);
        // Plan all-48-scenarios: the capture steps come first and unchanged; the dropdown-only scenarios of this patient
        // (plan 2.4: S04, S05, S06, S07, S19, S20, S45) follow, in any order.
        $dropdownOnly = ['S04', 'S05', 'S06', 'S07', 'S19', 'S20', 'S45'];
        foreach ([array_map(static fn ($s): string => $s->id, $selector->forPatient(ControllerRig::PID)), $this->offered($selector)] as $actual) {
            $this->assertSame($expected, array_slice($actual, 0, count($expected)));
            $this->assertEqualsCanonicalizing($dropdownOnly, array_slice($actual, count($expected)));
        }
    }

    #[Test]
    public function syntheticPatientSixGetsExactlyItsFeeStepsFromTheCaptureFile(): void
    {
        $expected = self::captureIds('SYN-P06');
        $this->assertContains('S18', $expected);
        $this->assertNotContains('S01', $expected);
        $this->assertSame($expected, $this->offered(self::selector(DemoResetMode::On, 'SYN-P06', true)));
    }

    #[Test]
    public function siteLocalScenarioIsOmittedWhenItsCodeIsAbsent(): void
    {
        $with = $this->offered(self::selector(DemoResetMode::On, 'SYN-P01', true));
        $without = $this->offered(self::selector(DemoResetMode::On, 'SYN-P01', false));
        $this->assertContains('UNPRICED', $with);
        $this->assertNotContains('UNPRICED', $without);
        $this->assertSame(array_values(array_diff($with, ['UNPRICED'])), $without);
    }

    #[Test]
    public function responseCarriesCodesAndAmountsButNoPatientData(): void
    {
        $rig = new ControllerRig($this);
        $html = ControllerRig::decode($rig->check(self::selector(DemoResetMode::On, 'SYN-P01', true))->handle($rig->post(['action' => 'init'])))['html'];
        $this->assertIsString($html);
        $this->assertStringContainsString('SA710B', $html);
        $this->assertStringNotContainsString('SYN-P01', $html);
        $this->assertStringNotContainsString('"patient"', html_entity_decode($html));
    }
}
