<?php

/**
 * Plan omnisyn-clerk-passthrough, criteria 6 and 7: identical input gives an identical body and Idempotency-Key, the
 * unknown-patient retry sends an equal body, the skipped-check event never carries a pass-through value, and the API
 * answer is shown the same whether or not the request carried pass-through fields.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance;

require_once dirname(__DIR__) . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Client\IdempotencyKeyFactory;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ClerkChain;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ControllerRig;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeHttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class ClerkPassThroughRetryTest extends TestCase
{
    private const VALIDATE = 'POST /integration/v1/claims/validate';
    private const EXTRA = [
        'screening' => 'true',
        'exclusion' => 'false',
        'scheme' => 'CDMP',
        'referral' => 'POLYCLINIC',
        'accident_ref' => 'WICA-P06-WRIST',
        'admission_token' => 'OMN-EP-ADM-2026-001',
        'days_since_accident' => '0.5',
        'mc_days' => '5',
        'other_payer_paid_sgd' => '5200',
    ];
    private const LINES = [['type' => 'CDL_DRUG', 'amount' => '2000'], ['type' => 'SERVICE', 'amount' => '700.5', 'code' => 'ONC-1']];

    /**
     * @param array<string, string> $extra
     * @param list<array<string, string>> $lines
     * @return array<string, mixed>
     */
    private function fields(array $extra = self::EXTRA, array $lines = self::LINES): array
    {
        return [
            'source' => 'post',
            'bill' => [['code_type' => 'TOSP', 'code' => '1B', 'units' => '1']],
            'omnisyn_claim_type' => 'ONCOLOGY',
            'omnisyn_gross_sgd' => '2700',
            'omnisyn_extra' => $extra,
            'omnisyn_lines' => $lines,
        ];
    }

    /**
     * @param array<string, mixed> $fields
     * @return array{rig: ControllerRig, response: array<string, mixed>}
     */
    private function runOnce(array $fields, string $status = 'CLEARED'): array
    {
        $rig = new ControllerRig($this);
        $rig->h->http->enqueue($rig->putOk(), FakeHttpClient::json(200, $rig->claim($status)));
        $response = ControllerRig::decode($rig->check()->handle($rig->post($fields)));
        return ['rig' => $rig, 'response' => $response];
    }

    #[Test]
    public function identicalInputGivesTheIdenticalBodyAndIdempotencyKeyOnTwoRuns(): void
    {
        $first = $this->runOnce($this->fields());
        $second = $this->runOnce($this->fields());

        $a = $first['rig']->h->http->requests()[1];
        $b = $second['rig']->h->http->requests()[1];
        $this->assertSame(self::VALIDATE, $a->method . ' ' . $a->path);
        $this->assertSame($a->body, $b->body, 'the canonical body is stable');
        $this->assertNotNull($a->header('idempotency-key'));
        $this->assertSame($a->header('idempotency-key'), $b->header('idempotency-key'));
        $json = $a->json();
        $this->assertIsArray($json);
        $this->assertTrue($json['screening'] ?? null, 'the pass-through values really are in the body');
        $this->assertFalse($json['exclusion'] ?? null);
        $this->assertSame(5200, $json['other_payer_paid_sgd'] ?? null);
        $this->assertCount(2, (array) ($json['line_items'] ?? []));

        $keys = new IdempotencyKeyFactory();
        $chainA = ClerkChain::run($this->fields());
        $chainB = ClerkChain::run($this->fields());
        $ref = $chainA['body']['encounter_ref'] ?? null;
        $this->assertIsString($ref);
        $this->assertSame($keys->canonicalJson($chainA['body']), $keys->canonicalJson($chainB['body']));
        $this->assertSame($keys->forValidate($ref, $chainA['body']), $keys->forValidate($ref, $chainB['body']));
    }

    /**
     * @return iterable<string, array{string, string}> key, a different valid value
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function changedValueProvider(): iterable
    {
        yield 'tri-state flipped' => ['screening', 'false'];
        yield 'enum changed' => ['scheme', 'CDL'];
        yield 'pick-list changed' => ['referral', 'CHAS_GP'];
        yield 'token changed' => ['accident_ref', 'WICA-P06-CAP'];
        yield 'number changed' => ['days_since_accident', '1'];
        yield 'whole number changed' => ['mc_days', '6'];
        yield 'amount changed' => ['other_payer_paid_sgd', '5201'];
    }

    #[Test]
    #[DataProvider('changedValueProvider')]
    public function changingAnyOnePassThroughValueChangesTheIdempotencyKey(string $key, string $other): void
    {
        $keys = new IdempotencyKeyFactory();
        $base = ClerkChain::run($this->fields());
        $extra = self::EXTRA;
        $extra[$key] = $other;
        $changed = ClerkChain::run($this->fields($extra));

        $ref = $base['body']['encounter_ref'] ?? null;
        $this->assertIsString($ref);
        $this->assertNotSame($keys->forValidate($ref, $base['body']), $keys->forValidate($ref, $changed['body']), $key);

        $first = $this->runOnce($this->fields());
        $second = $this->runOnce($this->fields($extra));
        $this->assertNotSame(
            $first['rig']->h->http->requests()[1]->header('idempotency-key'),
            $second['rig']->h->http->requests()[1]->header('idempotency-key'),
            $key . ' changes the header sent',
        );
    }

    #[Test]
    public function aChangedRowChangesTheIdempotencyKey(): void
    {
        $first = $this->runOnce($this->fields());
        $lines = self::LINES;
        $lines[1]['amount'] = '701';
        $second = $this->runOnce($this->fields(self::EXTRA, $lines));

        $this->assertNotSame(
            $first['rig']->h->http->requests()[1]->header('idempotency-key'),
            $second['rig']->h->http->requests()[1]->header('idempotency-key'),
        );
    }

    #[Test]
    public function theUnknownPatientRetrySendsAnEqualBodyWithThePassThroughValuesAndTheSameKey(): void
    {
        $rig = new ControllerRig($this);
        $notFound = FakeHttpClient::json(404, ['error' => 'unknown patient', 'code' => 'NOT_FOUND']);
        $rig->h->http->enqueue($rig->putOk(), $notFound, $rig->putOk(), FakeHttpClient::json(200, $rig->claim('CLEARED')));

        ControllerRig::decode($rig->check()->handle($rig->post($this->fields())));

        $requests = $rig->h->http->requests();
        $this->assertCount(4, $requests);
        $this->assertSame(self::VALIDATE, $requests[1]->method . ' ' . $requests[1]->path);
        $this->assertSame(self::VALIDATE, $requests[3]->method . ' ' . $requests[3]->path);
        $this->assertSame($requests[1]->body, $requests[3]->body, 'both validate calls receive an equal body');
        $this->assertSame($requests[1]->json(), $requests[3]->json());
        $this->assertSame($requests[1]->header('idempotency-key'), $requests[3]->header('idempotency-key'));
        $json = $requests[3]->json();
        $this->assertIsArray($json);
        $this->assertSame('WICA-P06-WRIST', $json['accident_ref'] ?? null, 'the retry still carries the typed values');
        $this->assertSame(5200, $json['other_payer_paid_sgd'] ?? null);
    }

    #[Test]
    public function theSkippedCheckEventHasExactlyFourKeysAndNoPassThroughValue(): void
    {
        $rig = new ControllerRig($this);
        $rig->h->http->enqueue($rig->putOk(), FakeHttpClient::json(500, ['error' => 'down']), ControllerRig::eventOk());

        $response = ControllerRig::decode($rig->check()->handle($rig->post($this->fields())));

        $this->assertSame('skipped', $response['state']);
        $requests = $rig->h->http->requests();
        $this->assertCount(3, $requests);
        $this->assertSame('POST /integration/v1/events', $requests[2]->method . ' ' . $requests[2]->path);
        $event = $requests[2]->json();
        $this->assertIsArray($event);
        $keys = array_keys($event);
        sort($keys);
        $this->assertSame(['encounter_ref', 'kind', 'occurred_at', 'reason'], $keys);
        $this->assertSame('CHECK_SKIPPED', $event['kind'] ?? null);

        $stored = print_r($rig->outboxRepo->events(), true);
        foreach ([$requests[2]->body, $stored] as $haystack) {
            foreach (['WICA-P06-WRIST', 'OMN-EP-ADM-2026-001', 'POLYCLINIC', 'CDMP', 'ONCOLOGY', 'CDL_DRUG', 'ONC-1', '5200'] as $value) {
                $this->assertStringNotContainsString($value, $haystack, $value . ' must not leak into the skipped event');
            }
        }
    }

    // ---- criterion 7 -------------------------------------------------------------------------------------------

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function statusProvider(): iterable
    {
        foreach (['CLEARED', 'ADVISORY', 'BLOCKED', 'REFERRED'] as $status) {
            yield $status => [$status];
        }
    }

    #[Test]
    #[DataProvider('statusProvider')]
    public function theAnswerIsShownTheSameWhetherOrNotTheRequestCarriedPassThroughFields(string $status): void
    {
        $with = $this->runOnce($this->fields(), $status);
        $without = $this->runOnce($this->fields([], []), $status);

        $this->assertSame($without['response']['state'] ?? null, $with['response']['state'] ?? null);
        $this->assertSame($without['response']['blocks'] ?? null, $with['response']['blocks'] ?? null);
        $this->assertSame($without['response']['needs_confirm'] ?? null, $with['response']['needs_confirm'] ?? null);
        $this->assertSame($without['response']['html'] ?? null, $with['response']['html'] ?? null, 'the shown fragment is identical');
        $html = $with['response']['html'] ?? null;
        $this->assertIsString($html);
        foreach (['WICA-P06-WRIST', 'POLYCLINIC', 'CDMP'] as $value) {
            $this->assertStringNotContainsString($value, $html, 'the typed values are not echoed into the answer');
        }
    }
}
