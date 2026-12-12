<?php

/**
 * Idempotency-Key derivation, reuse on retry, and the 422 IDEMPOTENCY_KEY_REUSED path.
 *
 * Covers plan acceptance criteria 19 and 20 (and 2.7/2.9).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';

use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeHttpClient;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Fixtures;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Harness;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\OutcomeReader;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Probe;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class IdempotencyTest extends TestCase
{
    private const KEY_PATTERN = '/^[A-Za-z0-9._:-]{8,128}$/';

    /**
     * @return list<string>
     */
    private function keysSent(Harness $h): array
    {
        return array_map(static fn ($r): string => (string) $r->header('idempotency-key'), $h->http->requests());
    }

    #[Test]
    public function theKeyMatchesTheContractPatternAndIsBoundToTheEncounterRef(): void
    {
        $h = new Harness($this);
        $h->http->setDefault(FakeHttpClient::json(200, Fixtures::claim()));
        $h->validate(Fixtures::validateBody());
        [$key] = $this->keysSent($h);
        $this->assertMatchesRegularExpression(self::KEY_PATTERN, $key);
        $this->assertStringContainsString(Fixtures::ENCOUNTER_REF, $key, 'key is derived from the encounter_ref');
    }

    #[Test]
    public function sameCheckSameKeyAcrossCallsAndAcrossTime(): void
    {
        $h = new Harness($this);
        $h->http->setDefault(FakeHttpClient::json(200, Fixtures::claim()));
        $h->validate(Fixtures::validateBody());
        $h->clock->advance(3600);
        $h->validate(Fixtures::validateBody());
        $h->validate(Fixtures::validateBody());
        $keys = $this->keysSent($h);
        $this->assertCount(3, $keys);
        $this->assertSame([$keys[0]], array_values(array_unique($keys)));
    }

    #[Test]
    public function keyOrderInTheBodyDoesNotChangeTheKey(): void
    {
        $h = new Harness($this);
        $h->http->setDefault(FakeHttpClient::json(200, Fixtures::claim()));
        $body = Fixtures::validateBody();
        $h->validate($body);
        $h->validate(array_reverse($body, true));
        $keys = $this->keysSent($h);
        $this->assertSame($keys[0], $keys[1], 'canonical JSON: same logical body, same key');
    }

    #[Test]
    public function aChangedBodyGivesADifferentKey(): void
    {
        $h = new Harness($this);
        $h->http->setDefault(FakeHttpClient::json(200, Fixtures::claim()));
        $base = Fixtures::validateBody();
        $variants = [
            $base,
            [...$base, 'tosp_codes' => ['1B', '2C']],
            [...$base, 'tosp_codes' => ['2C']],
            [...$base, 'service_date' => '2026-11-28'],
            [...$base, 'gross_sgd' => 2200],
            [...$base, 'gross_sgd' => 2200.5],
        ];
        foreach ($variants as $body) {
            $h->validate($body);
        }
        $keys = $this->keysSent($h);
        $this->assertCount(count($variants), array_unique($keys), 'every distinct body needs its own key');
        foreach ($keys as $key) {
            $this->assertMatchesRegularExpression(self::KEY_PATTERN, $key);
        }
    }

    #[Test]
    public function aListOrderChangeIsADifferentBody(): void
    {
        $h = new Harness($this);
        $h->http->setDefault(FakeHttpClient::json(200, Fixtures::claim()));
        $h->validate([...Fixtures::validateBody(), 'tosp_codes' => ['1B', '2C']]);
        $h->validate([...Fixtures::validateBody(), 'tosp_codes' => ['2C', '1B']]);
        $keys = $this->keysSent($h);
        $this->assertNotSame($keys[0], $keys[1]);
    }

    #[Test]
    public function aDifferentEncounterGivesADifferentKeyEvenWithTheSameLines(): void
    {
        $h = new Harness($this);
        $h->http->setDefault(FakeHttpClient::json(200, Fixtures::claim()));
        $h->validate(Fixtures::validateBody());
        $h->validate([...Fixtures::validateBody(), 'encounter_ref' => 'ENC-fedcba9876543210fedcba98']);
        $keys = $this->keysSent($h);
        $this->assertNotSame($keys[0], $keys[1]);
    }

    #[Test]
    public function aWholeNumberTypedAsAFloatIsSentWithItsZeroFractionAndKeepsTheSameKeyOnRetry(): void
    {
        $h = new Harness($this);
        $h->http->enqueue(FakeHttpClient::json(503, ['error' => 'down']), FakeHttpClient::json(200, Fixtures::claim()));
        $body = [...Fixtures::validateBody(), 'gross_sgd' => 12.0];

        $h->validate($body);
        $h->validate($body);

        $requests = $h->http->requests();
        $this->assertCount(2, $requests);
        foreach ($requests as $request) {
            $this->assertStringContainsString('"gross_sgd":12.0', $request->body);
            $this->assertStringNotContainsString('"gross_sgd":12,', $request->body);
            $this->assertStringNotContainsString('"gross_sgd":12}', $request->body);
        }
        $keys = $this->keysSent($h);
        $this->assertSame($keys[0], $keys[1]);
    }

    #[Test]
    public function theCanonicalJsonKeepsAZeroFractionAndSortsKeys(): void
    {
        $factory = new \OpenEMR\Modules\OmniSyn\Client\IdempotencyKeyFactory();

        $this->assertSame('{"a":2,"gross_sgd":12.0}', $factory->canonicalJson(['gross_sgd' => 12.0, 'a' => 2]));
        $this->assertNotSame(
            $factory->forValidate('ENC-aaaaaaaaaaaaaaaaaaaaaaaa', ['gross_sgd' => 12.0]),
            $factory->forValidate('ENC-aaaaaaaaaaaaaaaaaaaaaaaa', ['gross_sgd' => 12.5]),
        );
    }

    #[Test]
    public function twelvePointZeroAndTwelvePointFiveGiveDifferentKeys(): void
    {
        $h = new Harness($this);
        $h->http->setDefault(FakeHttpClient::json(200, Fixtures::claim()));
        $h->validate([...Fixtures::validateBody(), 'gross_sgd' => 12.0]);
        $h->validate([...Fixtures::validateBody(), 'gross_sgd' => 12.5]);

        $keys = $this->keysSent($h);
        $this->assertCount(2, $keys);
        $this->assertNotSame($keys[0], $keys[1]);
        $this->assertStringContainsString('"gross_sgd":12.5', $h->http->requests()[1]->body);
    }

    #[Test]
    public function aRetryAfterASkipReusesTheSameKey(): void
    {
        $h = new Harness($this);
        $h->http->enqueue(FakeHttpClient::json(503, ['error' => 'down']), FakeHttpClient::json(200, Fixtures::claim()));
        $first = $h->validate(Fixtures::validateBody());
        $second = $h->validate(Fixtures::validateBody());

        $this->assertSame('Skipped', Probe::kind($first));
        $this->assertSame('Checked', Probe::kind($second));
        $keys = $this->keysSent($h);
        $this->assertSame($keys[0], $keys[1]);
    }

    #[Test]
    public function idempotencyKeyReusedIsRetriedOnceWithADifferentKeyAndTheSameBody(): void
    {
        $h = new Harness($this);
        $h->http->enqueue(
            FakeHttpClient::json(422, ['error' => 'key reused', 'code' => 'IDEMPOTENCY_KEY_REUSED']),
            FakeHttpClient::json(200, Fixtures::claim()),
        );
        $outcome = $h->validate(Fixtures::validateBody());

        $this->assertSame('Checked', Probe::kind($outcome));
        $this->assertSame(2, $h->http->count(), 'exactly one more request');
        $keys = $this->keysSent($h);
        $this->assertNotSame($keys[0], $keys[1]);
        $this->assertMatchesRegularExpression(self::KEY_PATTERN, $keys[1]);
        $this->assertSame($h->http->requests()[0]->body, $h->http->requests()[1]->body, 'body is unchanged on the retry');
    }

    #[Test]
    public function aSecondIdempotencyKeyReusedBecomesSchemaMismatchWithNoThirdRequest(): void
    {
        $h = new Harness($this);
        $h->http->setDefault(FakeHttpClient::json(422, ['error' => 'key reused', 'code' => 'IDEMPOTENCY_KEY_REUSED']));
        $outcome = $h->validate(Fixtures::validateBody());

        $this->assertSame('Skipped', Probe::kind($outcome));
        $this->assertSame('SCHEMA_MISMATCH', OutcomeReader::reason($outcome));
        $this->assertSame(2, $h->http->count());
        $keys = $this->keysSent($h);
        $this->assertNotSame($keys[0], $keys[1]);
    }

    #[Test]
    public function otherUnprocessableCodesAreNotRetried(): void
    {
        $h = new Harness($this);
        $h->http->setDefault(FakeHttpClient::json(422, ['error' => 'unknown field in body: x', 'code' => 'UNKNOWN_FIELD', 'field' => 'x']));
        $outcome = $h->validate(Fixtures::validateBody());
        $this->assertSame('SCHEMA_MISMATCH', OutcomeReader::reason($outcome));
        $this->assertSame(1, $h->http->count());
    }
}
