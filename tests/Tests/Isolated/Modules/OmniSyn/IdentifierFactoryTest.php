<?php

/**
 * Salted opaque identifiers: patient token, encounter ref, facility token.
 *
 * Covers plan acceptance criteria 23 and 24 and the formulas fixed in plan 2.7.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Mapping\EncounterRefFactory;
use OpenEMR\Modules\OmniSyn\Mapping\FacilityTokenFactory;
use OpenEMR\Modules\OmniSyn\Mapping\PatientTokenFactory;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\OpenApi;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Wire;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class IdentifierFactoryTest extends TestCase
{
    private const METHODS = ['forPatient', 'forEncounter', 'forFacility', 'tokenFor', 'refFor', 'make', 'create', 'build', 'token', 'ref', 'forPid', 'for', 'fromPid', 'generate', '__invoke'];

    /**
     * @param class-string $class
     * @param array<string, mixed> $args
     */
    private function call(string $class, string $salt, array $args, string $site = 'default'): string
    {
        $wire = new Wire($this);
        $wire->named(['salt' => $salt, 'siteId' => $site]);
        $factory = $wire->make($class);
        foreach (self::METHODS as $method) {
            if (method_exists($factory, $method)) {
                $out = $wire->invoke($factory, $method, [], $args);
                $this->assertIsString($out);
                return $out;
            }
        }
        $this->fail($class . ' exposes none of ' . implode('/', self::METHODS));
    }

    /**
     * @return array<string, mixed>
     */
    private static function patient(int $pid): array
    {
        return ['pid' => $pid, 'patientId' => $pid, 'id' => $pid];
    }

    /**
     * @return array<string, mixed>
     */
    private static function encounter(int $pid, int $encounter): array
    {
        return ['pid' => $pid, 'patientId' => $pid, 'encounter' => $encounter, 'encounterId' => $encounter, 'id' => $encounter];
    }

    /**
     * @return array<string, mixed>
     */
    private static function facility(int $facility): array
    {
        return ['facilityId' => $facility, 'facility' => $facility, 'id' => $facility];
    }

    #[Test]
    public function patientTokenIsStableAndMatchesTheContractPattern(): void
    {
        $a = $this->call(PatientTokenFactory::class, Wire::FAKE_SALT, self::patient(987654321));
        $b = $this->call(PatientTokenFactory::class, Wire::FAKE_SALT, self::patient(987654321));
        $this->assertSame($a, $b);
        $this->assertMatchesRegularExpression('/^OEMR-[A-Za-z0-9-]{2,40}$/', $a);
        $this->assertSame(1, preg_match(OpenApi::regex('PatientToken'), $a));
        $this->assertStringNotContainsString('987654321', $a);
    }

    #[Test]
    public function patientTokenDiffersForDifferentPidsAndForDifferentSalts(): void
    {
        $base = $this->call(PatientTokenFactory::class, Wire::FAKE_SALT, self::patient(987654321));
        $otherPid = $this->call(PatientTokenFactory::class, Wire::FAKE_SALT, self::patient(987654322));
        $otherSalt = $this->call(PatientTokenFactory::class, 'another-fake-salt-not-real', self::patient(987654321));
        $otherSite = $this->call(PatientTokenFactory::class, Wire::FAKE_SALT, self::patient(987654321), 'othersite');

        $this->assertNotSame($base, $otherPid);
        $this->assertNotSame($base, $otherSalt, 'not reversible or recomputable without the salt');
        $this->assertNotSame($base, $otherSite);
    }

    #[Test]
    public function patientTokenFollowsTheHmacFormulaOfPlan27(): void
    {
        $expected = 'OEMR-' . substr(hash_hmac('sha256', 'patient|default|987654321', Wire::FAKE_SALT), 0, 24);
        $this->assertSame($expected, $this->call(PatientTokenFactory::class, Wire::FAKE_SALT, self::patient(987654321)));
    }

    #[Test]
    public function patientTokenNeverUsesTheSynPrefix(): void
    {
        $token = $this->call(PatientTokenFactory::class, Wire::FAKE_SALT, self::patient(1));
        $this->assertStringStartsNotWith('SYN-', $token);
    }

    #[Test]
    public function encounterRefIsStablePerPatientAndEncounterAndMatchesThePattern(): void
    {
        $a = $this->call(EncounterRefFactory::class, Wire::FAKE_SALT, self::encounter(987654321, 555000111));
        $b = $this->call(EncounterRefFactory::class, Wire::FAKE_SALT, self::encounter(987654321, 555000111));
        $c = $this->call(EncounterRefFactory::class, Wire::FAKE_SALT, self::encounter(987654321, 555000112));
        $d = $this->call(EncounterRefFactory::class, Wire::FAKE_SALT, self::encounter(987654322, 555000111));

        $this->assertSame($a, $b);
        $this->assertNotSame($a, $c);
        $this->assertNotSame($a, $d);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{1,64}$/', $a);
        $this->assertSame(1, preg_match(OpenApi::regex('Ref'), $a));
        $this->assertStringNotContainsString('555000111', $a);
        $this->assertStringNotContainsString('987654321', $a);
        $this->assertSame('ENC-' . substr(hash_hmac('sha256', 'encounter|default|987654321|555000111', Wire::FAKE_SALT), 0, 24), $a);
    }

    #[Test]
    public function facilityTokenIsAStableOpaqueCodeAndFollowsThePlanFormula(): void
    {
        $a = $this->call(FacilityTokenFactory::class, Wire::FAKE_SALT, self::facility(31415926));
        $b = $this->call(FacilityTokenFactory::class, Wire::FAKE_SALT, self::facility(31415926));
        $c = $this->call(FacilityTokenFactory::class, Wire::FAKE_SALT, self::facility(31415927));

        $this->assertSame($a, $b);
        $this->assertNotSame($a, $c);
        $this->assertSame(1, preg_match(OpenApi::regex('Code'), $a), 'usable as the body facility_id (a Code)');
        $this->assertStringNotContainsString('31415926', $a);
        $this->assertSame('FAC-' . substr(hash_hmac('sha256', 'facility|default|31415926', Wire::FAKE_SALT), 0, 24), $a);
    }
}
