<?php

/**
 * CHECK_SKIPPED events: skip-reason enum, event body, retry with the same Idempotency-Key and a fresh token.
 *
 * Covers the client side of plan acceptance criteria 39 and 40. The outbox table behaviour (one row per skip,
 * attempts, next_attempt_at, recorded_at, kill switch on the runner) is database-bound and not covered here.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Client\SkipReason;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeHttpClient;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Fixtures;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Harness;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\OpenApi;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ReferenceJwt;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class SkippedEventContractTest extends TestCase
{
    private const KEY = 'oe-skip:0123456789abcdef0123456789abcdef01234567';

    /**
     * @return list<string>
     */
    private static function contractReasons(): array
    {
        return array_values(array_filter(OpenApi::enumOf('CheckSkipReason'), static fn (string $r): bool => $r !== 'OUTAGE_SIMULATED'));
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function reasonProvider(): iterable
    {
        foreach (['TIMEOUT', 'NETWORK_ERROR', 'HTTP_401', 'HTTP_403', 'HTTP_5XX', 'CIRCUIT_OPEN', 'SCHEMA_MISMATCH'] as $reason) {
            yield $reason => [$reason];
        }
    }

    #[Test]
    public function theSkipReasonEnumIsTheContractEnumAndNeverEmitsOutageSimulated(): void
    {
        $values = array_map(static fn (SkipReason $r): string => $r->value, SkipReason::cases());
        $this->assertNotContains('OUTAGE_SIMULATED', $values);
        foreach (self::contractReasons() as $reason) {
            $this->assertContains($reason, $values);
        }
        foreach ($values as $value) {
            $this->assertContains($value, OpenApi::enumOf('CheckSkipReason'));
        }
    }

    #[Test]
    #[DataProvider('reasonProvider')]
    public function theEventBodyHasExactlyTheFourContractKeys(string $reason): void
    {
        $h = new Harness($this);
        $h->http->enqueue(FakeHttpClient::json(201, ['recorded' => true, 'event_id' => '1']));
        $h->postEvent(Fixtures::eventBody($reason), self::KEY);

        $request = $h->http->requests()[0];
        $this->assertSame('POST', $request->method);
        $this->assertSame('/integration/v1/events', $request->path);
        $body = $request->json();
        $this->assertNotNull($body);
        $keys = array_keys($body);
        sort($keys);
        $this->assertSame(['encounter_ref', 'kind', 'occurred_at', 'reason'], $keys);
        $this->assertSame('CHECK_SKIPPED', $body['kind']);
        $this->assertSame($reason, $body['reason']);
        $this->assertIsString($body['occurred_at']);
        $this->assertIsString($body['encounter_ref']);
        $this->assertSame(1, preg_match(OpenApi::regex('IsoDateTime'), $body['occurred_at']));
        $this->assertSame(1, preg_match(OpenApi::regex('Ref'), $body['encounter_ref']));
        $this->assertSame(self::KEY, $request->header('idempotency-key'));
        $h->assertAllRequestsContractClean($this);
    }

    #[Test]
    public function aRetryReusesTheKeyAndBodyWithAFreshToken(): void
    {
        $h = new Harness($this);
        $h->http->enqueue(
            FakeHttpClient::json(503, ['error' => 'down']),
            FakeHttpClient::json(503, ['error' => 'down']),
            FakeHttpClient::json(201, ['recorded' => true, 'event_id' => '1']),
        );
        for ($i = 0; $i < 3; $i++) {
            $h->clock->advance(300);
            $h->postEvent(Fixtures::eventBody(), self::KEY);
        }
        $requests = $h->http->requests();
        $this->assertCount(3, $requests);

        $jtis = [];
        foreach ($requests as $request) {
            $this->assertSame(self::KEY, $request->header('idempotency-key'));
            $this->assertSame($requests[0]->body, $request->body, 'the stored event body is replayed unchanged');
            $bearer = $request->bearer();
            $this->assertNotNull($bearer);
            $jtis[] = ReferenceJwt::claimString($bearer, 'jti');
        }
        $this->assertCount(3, array_unique($jtis), 'a new token (new jti) per attempt');
    }

    #[Test]
    public function aServerErrorOnAnEventDoesNotThrowAndDoesNotLoseTheRetry(): void
    {
        $h = new Harness($this);
        $h->http->setDefault(FakeHttpClient::json(500, ['error' => 'boom']));
        $h->postEvent(Fixtures::eventBody(), self::KEY);
        $h->postEvent(Fixtures::eventBody(), self::KEY);
        $this->assertSame(2, $h->http->count(), 'an event is retried by calling again; nothing is swallowed into a no-op');
    }
}
