<?php

/**
 * The fee sheet scenario dropdown is the only thing that ticks Delete boxes of saved lines, so it must reach real
 * patients never: no dropdown or scenario data when the request guard refuses, when demo seeding is off, or when the
 * patient is not a synthetic demo patient; it is offered for an enabled synthetic patient.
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
use OpenEMR\Modules\OmniSyn\Provision\DemoPatients;
use OpenEMR\Modules\OmniSyn\Provision\DemoResetMode;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Demo\CollectingLogger;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Provision\Catalogue\MemoryCodeStore;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ControllerRig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class DemoScenarioGuardGateTest extends TestCase
{
    private static function selector(DemoResetMode $mode, ?string $pubpid): DemoScenarioSelector
    {
        $reader = new class ($pubpid) implements PubpidReader {
            public function __construct(private readonly ?string $pubpid)
            {
            }

            public function pubpid(int $pid): ?string
            {
                return $this->pubpid;
            }
        };
        $scenarios = DemoScenarios::fromFile(
            dirname(__DIR__, 6) . '/interface/modules/custom_modules/oe-module-omnisyn/data/demo_scenarios.json',
            new CollectingLogger(),
        );
        return new DemoScenarioSelector($mode, $scenarios, $reader, new MemoryCodeStore(['CPT4' => 1]));
    }

    private function assertNoScenarioMarkup(string $body): void
    {
        $this->assertStringNotContainsString('omnisyn-demo-scenario', $body);
        $this->assertStringNotContainsString('data-fill', $body);
        $this->assertStringNotContainsString('data-msg-confirm', $body);
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function realLookingPubpids(): array
    {
        return [
            'plain number' => ['10042'],
            'empty' => [''],
            'blank' => [' '],
            'prefix only' => ['SYN-'],
            'lowercase' => ['syn-p01'],
            'padded' => [' SYN-P01'],
            'suffix' => ['SYN-P01 '],
            'longer' => ['SYN-P011'],
            'beyond catalogue' => ['SYN-P17'],
            'zero' => ['SYN-P00'],
            'real with prefix inside' => ['MRN-SYN-P01'],
        ];
    }

    #[Test]
    #[DataProvider('realLookingPubpids')]
    public function noScenarioIsOfferedForANonDemoPubpid(string $pubpid): void
    {
        $this->assertSame([], self::selector(DemoResetMode::On, $pubpid)->forPatient(ControllerRig::PID));

        $rig = new ControllerRig($this);
        $payload = ControllerRig::decode($rig->check(self::selector(DemoResetMode::On, $pubpid))->handle($rig->post(['action' => 'init'])));
        $this->assertSame('init', $payload['state']);
        $this->assertIsString($payload['html']);
        $this->assertStringContainsString('id="omnisyn-toolbar"', $payload['html']);
        $this->assertNoScenarioMarkup($payload['html']);
    }

    #[Test]
    public function noScenarioIsOfferedForAnyCataloguePatientWhileSeedingIsOff(): void
    {
        foreach (DemoPatients::pubpids() as $pubpid) {
            $this->assertSame([], self::selector(DemoResetMode::Off, $pubpid)->forPatient(ControllerRig::PID), $pubpid);
        }
        $rig = new ControllerRig($this);
        $html = ControllerRig::decode($rig->check(self::selector(DemoResetMode::Off, 'SYN-P01'))->handle($rig->post(['action' => 'init'])))['html'];
        $this->assertIsString($html);
        $this->assertNoScenarioMarkup($html);
    }

    #[Test]
    public function noScenarioIsOfferedWithoutAPatientInTheSession(): void
    {
        $selector = self::selector(DemoResetMode::On, 'SYN-P01');
        $this->assertSame([], $selector->forPatient(0));
        $this->assertSame([], $selector->forPatient(-3));
    }

    #[Test]
    public function aToolbarBuiltWithoutASelectorHasNoDropdown(): void
    {
        $rig = new ControllerRig($this);
        $html = ControllerRig::decode($rig->check()->handle($rig->post(['action' => 'init'])))['html'];
        $this->assertIsString($html);
        $this->assertNoScenarioMarkup($html);
    }

    #[Test]
    public function anEnabledDemoPatientIsOfferedTheDropdown(): void
    {
        $selector = self::selector(DemoResetMode::On, 'SYN-P01');
        $this->assertNotSame([], $selector->forPatient(ControllerRig::PID));

        $rig = new ControllerRig($this);
        $html = ControllerRig::decode($rig->check($selector)->handle($rig->post(['action' => 'init'])))['html'];
        $this->assertIsString($html);
        $this->assertStringContainsString('omnisyn-demo-scenario', $html);
        $this->assertStringContainsString('data-fill', $html);
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function refusals(): array
    {
        return [
            'kill switch off' => ['disabled'],
            'no permission' => ['acl'],
            'no user' => ['nouser'],
            'bad csrf' => ['csrf'],
            'missing csrf' => ['nocsrf'],
            'GET request' => ['get'],
        ];
    }

    #[Test]
    #[DataProvider('refusals')]
    public function aRefusedRequestGetsNoToolbarAndNoScenarioData(string $how): void
    {
        $rig = new ControllerRig($this, $how !== 'disabled');
        $request = $rig->post(['action' => 'init']);
        switch ($how) {
            case 'acl':
                $rig->gate->mayCheck = false;
                break;
            case 'nouser':
                $rig->gate->user = null;
                break;
            case 'csrf':
                $request = $rig->post(['action' => 'init', 'csrf_token_form' => 'wrong']);
                break;
            case 'nocsrf':
                $request = $rig->post(['action' => 'init'], false);
                break;
            case 'get':
                $request = Request::create('/module.php', 'GET', ['action' => 'init', 'csrf_token_form' => ControllerRig::CSRF]);
                break;
        }

        $response = $rig->check(self::selector(DemoResetMode::On, 'SYN-P01'))->handle($request);

        $this->assertContains($response->getStatusCode(), [403, 404]);
        $payload = ControllerRig::decode($response);
        $this->assertContains($payload['state'], ['forbidden', 'disabled']);
        $this->assertArrayNotHasKey('html', $payload);
        $this->assertNoScenarioMarkup((string) $response->getContent());
        $this->assertSame([], $rig->sent());
    }

    #[Test]
    public function anUnconfiguredModuleGetsSetupStateAndNoScenarioData(): void
    {
        $rig = new ControllerRig($this, true, false);

        $response = $rig->check(self::selector(DemoResetMode::On, 'SYN-P01'))->handle($rig->post(['action' => 'init']));

        $this->assertNoScenarioMarkup((string) $response->getContent());
        $this->assertSame([], $rig->sent());
    }
}
