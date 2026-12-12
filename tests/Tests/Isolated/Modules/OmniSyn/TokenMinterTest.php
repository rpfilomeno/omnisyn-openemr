<?php

/**
 * Acting-user token: checked against an independent HS256 reference implementation.
 *
 * Covers plan acceptance criteria 10 to 14 (header bytes, exact claim set, signature, jti, per-request token).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Auth\ActingRole;
use OpenEMR\Modules\OmniSyn\Auth\TokenMinter;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeClock;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeHttpClient;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Harness;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ReferenceJwt;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Wire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class TokenMinterTest extends TestCase
{
    /**
     * @param array<string, mixed> $named
     */
    private function mint(array $named = [], string $role = 'CLINIC_CLERK', int $userId = 42, ?FakeClock $clock = null): string
    {
        $h = new Harness($this, $named);
        if ($clock !== null) {
            $h->wire->with($clock);
        }
        $user = $h->user($role, $userId);
        $minter = $h->wire->make(TokenMinter::class);
        $token = $h->wire->invoke($minter, 'mint', [$user]);
        $this->assertIsString($token);
        return $token;
    }

    #[Test]
    public function referenceImplementationMatchesPublishedVector(): void
    {
        // The widely published HS256 example token (key "your-256-bit-secret").
        $input = 'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJzdWIiOiIxMjM0NTY3ODkwIiwibmFtZSI6IkpvaG4gRG9lIiwiaWF0IjoxNTE2MjM5MDIyfQ';
        $this->assertSame('SflKxwRJSMeKKF2QT4fwpMeJf36POk6yJV_adQssw5c', ReferenceJwt::sign($input, 'your-256-bit-secret'));
    }

    #[Test]
    public function headerIsExactlyTheContractBytes(): void
    {
        $token = $this->mint();
        $parsed = ReferenceJwt::parse($token);
        $this->assertSame('{"alg":"HS256","typ":"JWT"}', $parsed['header_raw']);
        $this->assertSame('eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9', explode('.', $token)[0]);
    }

    #[Test]
    public function noSegmentHasPaddingOrStandardBase64Characters(): void
    {
        for ($i = 0; $i < 25; $i++) {
            $token = $this->mint(userId: 1000 + $i);
            $this->assertCount(3, explode('.', $token));
            $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/', $token);
            $this->assertStringNotContainsString('=', $token);
            $this->assertStringNotContainsString('+', $token);
            $this->assertStringNotContainsString('/', $token);
        }
    }

    #[Test]
    public function claimSetIsExactlyTheSevenContractClaims(): void
    {
        $clock = new FakeClock(1_800_000_000);
        $token = $this->mint(clock: $clock);
        $claims = ReferenceJwt::parse($token)['claims'];

        $keys = array_keys($claims);
        sort($keys);
        $this->assertSame(['exp', 'facility', 'iat', 'iss', 'jti', 'role', 'sub'], $keys);

        $this->assertSame(Wire::INTEGRATION_ID, $claims['iss']);
        $this->assertSame('42', $claims['sub']);
        $this->assertSame('CLINIC_CLERK', $claims['role']);
        $this->assertSame(Wire::FACILITY_TOKEN, $claims['facility']);
        $this->assertIsInt($claims['iat']);
        $this->assertIsInt($claims['exp']);
        $this->assertIsString($claims['jti']);
    }

    #[Test]
    public function lifetimeIsAtMostSixtySecondsAndIatIsNotInTheFuture(): void
    {
        $clock = new FakeClock(1_800_000_000);
        $token = $this->mint(clock: $clock);
        $iat = ReferenceJwt::claimInt($token, 'iat');
        $exp = ReferenceJwt::claimInt($token, 'exp');

        $this->assertGreaterThan(0, $exp - $iat);
        $this->assertLessThanOrEqual(60, $exp - $iat);
        $this->assertLessThanOrEqual($clock->timestamp(), $iat, 'iat must not be in the future');
        $this->assertGreaterThanOrEqual($clock->timestamp() - 30, $iat, 'iat is the injected clock time, backdated by seconds at most');
        $this->assertGreaterThan($clock->timestamp(), $exp, 'token must not be expired when minted');
    }

    #[Test]
    public function iatFollowsTheInjectedClock(): void
    {
        $clock = new FakeClock(1_800_000_000);
        $first = ReferenceJwt::claimInt($this->mint(clock: $clock), 'iat');
        $clock->advance(3600);
        $second = ReferenceJwt::claimInt($this->mint(clock: $clock), 'iat');
        $this->assertSame(3600, $second - $first);
    }

    #[Test]
    public function jtiIsEightToSixtyFourCharactersAndUniquePerCall(): void
    {
        $seen = [];
        for ($i = 0; $i < 60; $i++) {
            $jti = ReferenceJwt::claimString($this->mint(), 'jti');
            $this->assertGreaterThanOrEqual(8, strlen($jti));
            $this->assertLessThanOrEqual(64, strlen($jti));
            $seen[$jti] = true;
        }
        $this->assertCount(60, $seen, 'jti repeated across calls');
    }

    #[Test]
    public function backToBackTokensDifferEvenWithAFrozenClock(): void
    {
        $h = new Harness($this);
        $user = $h->user();
        $minter = $h->wire->make(TokenMinter::class);
        $a = $h->wire->invoke($minter, 'mint', [$user]);
        $b = $h->wire->invoke($minter, 'mint', [$user]);
        $this->assertIsString($a);
        $this->assertIsString($b);
        $this->assertNotSame($a, $b);
        $this->assertNotSame(ReferenceJwt::claimString($a, 'jti'), ReferenceJwt::claimString($b, 'jti'));
    }

    /**
     * @return iterable<string, array{string, string, int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function signatureCasesProvider(): iterable
    {
        yield 'short key, clerk' => ['k', 'CLINIC_CLERK', 7];
        yield 'fake key, doctor' => ['unit-test-fake-key-not-real', 'CLINIC_DOCTOR', 42];
        yield 'long key, clerk' => [str_repeat('a-fake-test-key-', 8), 'CLINIC_CLERK', 123456];
        yield 'symbols key, doctor' => ['k3y/+=with~odd chars!', 'CLINIC_DOCTOR', 9];
        yield 'unicode key, clerk' => ["cl\u{e9}-fake-\u{4e2d}", 'CLINIC_CLERK', 5];
    }

    #[Test]
    #[DataProvider('signatureCasesProvider')]
    public function signatureEqualsTheIndependentReferenceImplementation(string $key, string $role, int $userId): void
    {
        $token = $this->mint(['integrationKey' => $key, 'key' => $key, 'secret' => $key, 'apiKey' => $key, 'integrationSecret' => $key], $role, $userId);

        $this->assertTrue(ReferenceJwt::verify($token, $key), 'reference HS256 rejects the minted signature');
        $this->assertFalse(ReferenceJwt::verify($token, $key . 'x'), 'a different key must not verify');

        $parts = explode('.', $token);
        $this->assertSame(ReferenceJwt::sign($parts[0] . '.' . $parts[1], $key), $parts[2]);

        // Re-mint the same claims in the reference and compare the signed bytes byte for byte.
        $claims = ReferenceJwt::parse($token)['claims'];
        $this->assertSame($role, $claims['role']);
        $this->assertSame((string) $userId, $claims['sub']);
    }

    #[Test]
    public function aTamperedClaimFailsReferenceVerification(): void
    {
        $token = $this->mint();
        $parts = explode('.', $token);
        $claims = ReferenceJwt::parse($token)['claims'];
        $claims['role'] = 'CLINIC_DOCTOR';
        $tampered = $parts[0] . '.' . ReferenceJwt::b64(json_encode($claims, JSON_THROW_ON_ERROR)) . '.' . $parts[2];

        $this->assertTrue(ReferenceJwt::verify($token, Wire::FAKE_KEY));
        $this->assertFalse(ReferenceJwt::verify($tampered, Wire::FAKE_KEY));
    }

    #[Test]
    public function aTokenFromTheReferenceWithTheSameClaimsHasTheSameSignatureScheme(): void
    {
        $token = $this->mint();
        $parsed = ReferenceJwt::parse($token);
        $parts = explode('.', $token);
        $rebuilt = ReferenceJwt::b64($parsed['header_raw']) . '.' . ReferenceJwt::b64($parsed['claims_raw']);
        $this->assertSame($parts[0] . '.' . $parts[1], $rebuilt, 'segments are plain base64url of the raw bytes');
        $this->assertSame($parts[2], ReferenceJwt::sign($rebuilt, Wire::FAKE_KEY));
    }

    #[Test]
    public function onlyTheTwoClinicRolesExist(): void
    {
        $values = array_map(static fn (ActingRole $r): string => $r->value, ActingRole::cases());
        sort($values);
        $this->assertSame(['CLINIC_CLERK', 'CLINIC_DOCTOR'], $values);
    }

    #[Test]
    public function everyRequestCarriesTheIntegrationHeaderAndAFreshBearerToken(): void
    {
        $h = new Harness($this);
        $h->http->setDefault(FakeHttpClient::json(200, [
            'ok' => true,
            'integration' => Wire::INTEGRATION_ID,
            'server_time' => '2026-11-27T09:30:00.000Z',
            'rule_year' => '2026-11-27',
        ]));
        for ($i = 0; $i < 10; $i++) {
            $h->ping();
        }
        $requests = $h->http->requests();
        $this->assertCount(10, $requests);

        $bearers = [];
        $jtis = [];
        foreach ($requests as $request) {
            $this->assertSame(Wire::INTEGRATION_ID, $request->header('x-omnisyn-integration'));
            $bearer = $request->bearer();
            $this->assertNotNull($bearer, 'Authorization: Bearer <token> missing');
            $this->assertTrue(ReferenceJwt::verify($bearer, Wire::FAKE_KEY));
            $bearers[$bearer] = true;
            $jtis[ReferenceJwt::claimString($bearer, 'jti')] = true;
        }
        $this->assertCount(10, $bearers, 'each request needs its own token');
        $this->assertCount(10, $jtis);
    }
}
