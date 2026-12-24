<?php

/**
 * Plan omnisyn-print-token: the token printed on the estimate is the token OmniSyn receives. For the same pid and the
 * same token source, the printout (PrintController), the validate request body (FeeSheetMapper through
 * CheckController) and the patient sync path (CheckController) all carry the same string. Hashed and override tokens.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\AcceptancePrintToken;

require_once dirname(__DIR__, 2) . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Mapping\BodyAllowList;
use OpenEMR\Modules\OmniSyn\Mapping\EncounterHeader;
use OpenEMR\Modules\OmniSyn\Mapping\FacilityTokenFactory;
use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetMapper;
use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetPostParser;
use OpenEMR\Modules\OmniSyn\Mapping\PatientAttributeMapper;
use OpenEMR\Modules\OmniSyn\Mapping\PatientTokenFactory;
use OpenEMR\Modules\OmniSyn\Mapping\SnapshotFactory;
use OpenEMR\Modules\OmniSyn\Patient\AgeCalculator;
use OpenEMR\Modules\OmniSyn\Patient\PatientSyncService;
use OpenEMR\Modules\OmniSyn\Web\CheckController;
use OpenEMR\Modules\OmniSyn\Web\PrintController;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ControllerRig;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeHttpClient;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\InMemoryPatientSyncRepository;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\PanelDom;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\PrintRig;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Wire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class PrintedTokenMatchesSentTokenTest extends TestCase
{
    /**
     * @return iterable<string, array{int, array<int, string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function sourceProvider(): iterable
    {
        yield 'pid 5 hashed' => [5, []];
        yield 'pid 9 hashed' => [9, []];
        yield 'pid 123456 hashed' => [123456, []];
        yield 'pid 5 SYN override' => [5, [5 => 'SYN-DEMO-01']];
        yield 'pid 9 OEMR override' => [9, [9 => 'OEMR-abc-DEF-0123']];
        yield 'pid 9 with an override for another pid only' => [9, [5 => 'SYN-DEMO-01']];
        yield 'pid 9 invalid override falls back to hash' => [9, [9 => 'bad token']];
    }

    /**
     * @param array<int, string> $overrides
     */
    private function printedToken(int $pid, array $overrides): string
    {
        $print = new PrintRig($this, mayReadName: true);
        $rig = $print->rig;
        $rig->gate->pid = $pid;
        $rig->encounters->add($pid, ControllerRig::ENCOUNTER, new EncounterHeader('2026-12-15', ControllerRig::FACILITY));
        $tokens = new PatientTokenFactory(Wire::FAKE_SALT, 'default', $overrides);
        $rig->h->http->enqueue(FakeHttpClient::json(200, $rig->claim('CLEARED', [
            'settlement' => PrintRig::settlement(3500, 0, 2000, 1120, 361, 19),
            'encounter_ref' => $rig->refs->forEncounter($pid, ControllerRig::ENCOUNTER),
        ])));
        $controller = new PrintController(
            $rig->guard,
            $rig->gate,
            $rig->actingUsers,
            $rig->encounters,
            $rig->refs,
            $rig->client,
            $tokens,
            $print->names,
            $print->facilities,
            $print->billing,
            $print->auditor,
            $rig->twig,
            $rig->h->clock,
            '/css/omnisyn-print.css',
            $print->nameAccess,
            $print->refusals,
        );
        $response = $controller->handle($rig->post(['action' => 'print', 'claim_ref' => ControllerRig::CLAIM_REF]));
        self::assertSame(200, $response->getStatusCode());
        $elements = PanelDom::byClass($print->html($response), 'omnisyn-est-token-value');
        self::assertCount(1, $elements);
        return $elements[0]->textContent;
    }

    /**
     * Runs the real CheckController on the given token source and returns the recorded requests.
     *
     * @param array<int, string> $overrides
     * @return array{validate: array<string, mixed>, putPath: string}
     */
    private function sentToOmniSyn(int $pid, array $overrides): array
    {
        $rig = new ControllerRig($this);
        $rig->gate->pid = $pid;
        $rig->encounters->add($pid, ControllerRig::ENCOUNTER, new EncounterHeader('2026-11-27', ControllerRig::FACILITY));
        $tokens = new PatientTokenFactory(Wire::FAKE_SALT, 'default', $overrides);
        $mapper = new FeeSheetMapper(
            $tokens,
            $rig->refs,
            new FacilityTokenFactory(Wire::FAKE_SALT, 'default'),
            new BodyAllowList(),
            ['TOSP'],
        );
        $patients = new PatientSyncService(
            $rig->facts,
            new PatientAttributeMapper(new AgeCalculator($rig->h->clock), new BodyAllowList(), 'residency', ['Singaporean' => 'SC']),
            $tokens,
            new InMemoryPatientSyncRepository(),
            $rig->client,
            $rig->keys,
            'residency',
        );
        $controller = new CheckController(
            $rig->guard,
            $rig->gate,
            $rig->actingUsers,
            $rig->encounters,
            $rig->refs,
            new SnapshotFactory($rig->encounters, new FeeSheetPostParser()),
            $mapper,
            $patients,
            $rig->client,
            $rig->outbox,
            $rig->budget,
            $rig->presenter,
            new \OpenEMR\Modules\OmniSyn\Mapping\ClerkFieldParser(),
            null,
            $tokens,
        );
        $rig->h->http->enqueue(
            FakeHttpClient::json(200, ['patient_token' => $tokens->forPid($pid), 'created' => true]),
            FakeHttpClient::json(200, $rig->claim('CLEARED', ['encounter_ref' => $rig->refs->forEncounter($pid, ControllerRig::ENCOUNTER)])),
        );
        $controller->handle($rig->checkPost(['source' => 'saved']));

        $requests = $rig->h->http->requests();
        self::assertSame(['PUT', 'POST'], array_map(static fn ($r): string => $r->method, array_slice($requests, 0, 2)));
        self::assertSame('/integration/v1/claims/validate', $requests[1]->path);
        $body = $requests[1]->json();
        self::assertIsArray($body);
        return ['validate' => $body, 'putPath' => $requests[0]->path];
    }

    /**
     * @param array<int, string> $overrides
     */
    #[Test]
    #[DataProvider('sourceProvider')]
    public function theTokenPrintedIsTheTokenInTheValidateBodyAndInThePatientSyncPath(int $pid, array $overrides): void
    {
        $expected = (new PatientTokenFactory(Wire::FAKE_SALT, 'default', $overrides))->forPid($pid);
        $printed = $this->printedToken($pid, $overrides);
        $sent = $this->sentToOmniSyn($pid, $overrides);

        $this->assertNotSame('', $printed);
        $this->assertSame($expected, $printed, 'printed token');
        $this->assertSame($printed, $sent['validate']['patient_token'], 'validate request body patient_token');
        $this->assertSame('/integration/v1/patients/' . $printed, $sent['putPath'], 'patient sync path');
    }

    #[Test]
    public function differentPatientsPrintDifferentTokensAndAnOverrideAppliesOnlyToItsPid(): void
    {
        $five = $this->printedToken(5, [5 => 'SYN-DEMO-01']);
        $nine = $this->printedToken(9, [5 => 'SYN-DEMO-01']);

        $this->assertSame('SYN-DEMO-01', $five);
        $this->assertMatchesRegularExpression('/^OEMR-[0-9a-f]{24}$/D', $nine);
        $this->assertNotSame($this->printedToken(5, []), $this->printedToken(9, []));
    }

    #[Test]
    public function everyServiceFactoryCallSiteBuildsTheTokenFactoryFromTheSameSettings(): void
    {
        $source = file_get_contents(dirname(__DIR__, 7) . '/interface/modules/custom_modules/oe-module-omnisyn/src/ServiceFactory.php');
        $this->assertIsString($source);
        $count = preg_match_all('/new PatientTokenFactory\(([^)]*)\)/', $source, $m);
        $this->assertGreaterThanOrEqual(2, $count);
        $this->assertSame([], array_values(array_filter($m[1], static fn (string $a): bool => $a !== '$settings->salt, $settings->siteId, $settings->patientTokenOverrides')));
    }
}
