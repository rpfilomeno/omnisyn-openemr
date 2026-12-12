<?php

/**
 * The integration key, bearer tokens, request bodies and response bodies never reach a log record,
 * an exception message, or a dumped/serialised object.
 *
 * Covers plan acceptance criterion 21 and the secrets invariant. Sentinel values only, none is a real credential.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use LogicException;
use OpenEMR\Modules\OmniSyn\Auth\ActingUser;
use OpenEMR\Modules\OmniSyn\Settings\OmniSynSettings;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeHttpClient;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Fixtures;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Harness;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Wire;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class LoggingAndSecretsTest extends TestCase
{
    private const RESPONSE_SENTINEL = 'RESPONSE-BODY-SENTINEL-do-not-log';
    private const REQUEST_SENTINEL = 'REQUEST-BODY-SENTINEL-do-not-log';
    private const ALLOWED_CONTEXT_KEYS = ['method', 'route', 'status', 'claim_ref', 'elapsed_ms', 'skip_reason'];

    /**
     * Drives every outcome so the logger sees every code path.
     */
    private function exerciseEverything(Harness $h): void
    {
        $req = new Request('POST', 'https://omnisyn.invalid.example/integration/v1/claims/validate');
        $h->http->enqueue(
            FakeHttpClient::json(200, Fixtures::claim('BLOCKED', [
                'blocking' => [Fixtures::clerkItem('ERR-03', self::RESPONSE_SENTINEL, self::RESPONSE_SENTINEL, 'BLOCK', 1)],
                'provenance' => self::RESPONSE_SENTINEL,
            ])),
            FakeHttpClient::json(503, ['error' => self::RESPONSE_SENTINEL]),
            FakeHttpClient::json(401, ['error' => self::RESPONSE_SENTINEL]),
            FakeHttpClient::json(403, ['error' => self::RESPONSE_SENTINEL]),
            FakeHttpClient::json(422, ['error' => self::RESPONSE_SENTINEL, 'code' => 'UNKNOWN_FIELD', 'field' => 'x']),
            FakeHttpClient::json(200, ['status' => self::RESPONSE_SENTINEL]),
            new ConnectException('cURL error 28: Operation timed out ' . self::RESPONSE_SENTINEL, $req, null, ['errno' => 28]),
            new ConnectException('cURL error 6: Could not resolve host ' . self::RESPONSE_SENTINEL, $req, null, ['errno' => 6]),
            FakeHttpClient::json(200, Fixtures::claim()),
            FakeHttpClient::json(200, ['claim_ref' => 'CLM-DEMO-0001', 'tasks' => []]),
            FakeHttpClient::json(201, ['recorded' => true, 'event_id' => '1']),
            FakeHttpClient::json(201, ['patient_token' => 'OEMR-0001', 'created' => true]),
        );
        for ($i = 0; $i < 8; $i++) {
            // Distinct bodies so each call is a fresh check; the sentinel is a valid Code value.
            $code = $i === 0 ? self::REQUEST_SENTINEL : 'REQ' . $i;
            $h->validate([...Fixtures::validateBody(), 'tosp_codes' => [$code]]);
        }
        $h->getClaim('CLM-DEMO-0001');
        $h->getTasks('CLM-DEMO-0001');
        $h->postEvent(Fixtures::eventBody(), 'oe-skip:0123456789abcdef');
        $h->putPatient('OEMR-0001', Fixtures::patientBody());
    }

    #[Test]
    public function logRecordsCarryOnlyTheDocumentedContextKeys(): void
    {
        $h = new Harness($this, ['circuitFailureThreshold' => 1000, 'failureThreshold' => 1000, 'threshold' => 1000]);
        $this->exerciseEverything($h);

        $this->assertNotSame([], $h->logger->records, 'the client logs nothing at all, so the contract is untestable');
        foreach ($h->logger->records as $record) {
            foreach (array_keys($record['context']) as $key) {
                $this->assertContains($key, self::ALLOWED_CONTEXT_KEYS, 'unexpected log context key: ' . $key);
            }
            foreach ($record['context'] as $value) {
                $this->assertTrue(is_scalar($value) || $value === null, 'context values are scalars, never bodies or objects');
            }
        }
    }

    #[Test]
    public function noSecretTokenOrBodyAppearsInAnyLogRecord(): void
    {
        $h = new Harness($this, ['circuitFailureThreshold' => 1000, 'failureThreshold' => 1000, 'threshold' => 1000]);
        $this->exerciseEverything($h);
        $dump = $h->logger->dump();

        $this->assertStringNotContainsString(Wire::FAKE_KEY, $dump);
        $this->assertStringNotContainsString(Wire::FAKE_SALT, $dump);
        $this->assertStringNotContainsString('Bearer', $dump);
        $this->assertStringNotContainsString(self::RESPONSE_SENTINEL, $dump);
        $this->assertStringNotContainsString(self::REQUEST_SENTINEL, $dump);

        foreach ($h->http->requests() as $request) {
            $bearer = $request->bearer();
            $this->assertNotNull($bearer);
            $this->assertStringNotContainsString($bearer, $dump, 'a minted token reached the log');
            foreach (explode('.', $bearer) as $segment) {
                $this->assertStringNotContainsString($segment, $dump);
            }
            if ($request->body !== '') {
                $this->assertStringNotContainsString($request->body, $dump, 'a request body reached the log');
            }
            $idempotencyKey = (string) $request->header('idempotency-key');
            if ($idempotencyKey !== '') {
                $this->assertStringNotContainsString($idempotencyKey, $dump, 'the idempotency key is not part of the log contract');
            }
        }
        foreach ($h->http->responseBodies() as $responseBody) {
            $this->assertStringNotContainsString($responseBody, $dump, 'a response body reached the log');
        }
    }

    #[Test]
    public function theRouteInLogsIsATemplateNotTheConcreteTokenOrRef(): void
    {
        $h = new Harness($this);
        $h->http->enqueue(FakeHttpClient::json(200, Fixtures::claim()), FakeHttpClient::json(201, ['patient_token' => 'OEMR-0001', 'created' => true]));
        $h->getClaim('CLM-DEMO-0001');
        $h->putPatient('OEMR-0001', Fixtures::patientBody());
        foreach ($h->logger->records as $record) {
            $rawRoute = $record['context']['route'] ?? '';
            $route = is_string($rawRoute) ? $rawRoute : '';
            $this->assertStringNotContainsString('CLM-DEMO-0001', $route);
            $this->assertStringNotContainsString('OEMR-0001', $route);
        }
    }

    #[Test]
    public function theGuardExceptionAndTheOutcomeNeverContainTheKey(): void
    {
        $h = new Harness($this);
        $h->http->setDefault(FakeHttpClient::json(503, ['error' => 'down']));
        $message = '';
        try {
            $h->validate([...Fixtures::validateBody(), 'nric' => 'x']);
        } catch (LogicException $e) {
            $message = $e->getMessage() . $e->getTraceAsString();
        }
        $this->assertStringNotContainsString(Wire::FAKE_KEY, $message);

        $outcome = $h->validate(Fixtures::validateBody());
        $this->assertStringNotContainsString(Wire::FAKE_KEY, serialize($outcome));
        $this->assertStringNotContainsString(Wire::FAKE_KEY, (string) json_encode($outcome));
        $this->assertStringNotContainsString(Wire::FAKE_KEY, print_r($outcome, true));
    }

    #[Test]
    public function dumpingTheSettingsOrTheClientDoesNotRevealTheKeyOrSalt(): void
    {
        $h = new Harness($this);
        $settings = $h->wire->make(OmniSynSettings::class);
        $client = $h->clientInstance();
        $user = $h->user();

        foreach ([$settings, $client, $user] as $object) {
            $printed = print_r($object, true);
            ob_start();
            var_dump($object);
            $dumped = (string) ob_get_clean();
            foreach ([$printed, $dumped] as $text) {
                $this->assertStringNotContainsString(Wire::FAKE_KEY, $text, get_debug_type($object) . ' leaks the key when dumped');
                $this->assertStringNotContainsString(Wire::FAKE_SALT, $text, get_debug_type($object) . ' leaks the salt when dumped');
            }
        }
    }

    #[Test]
    public function settingsAndActingUserCannotBeCastToAString(): void
    {
        foreach ([OmniSynSettings::class, ActingUser::class] as $class) {
            $reflection = new \ReflectionClass($class);
            $this->assertFalse($reflection->hasMethod('__toString'), $class);
            $this->assertFalse($reflection->implementsInterface(\Stringable::class), $class);
        }
    }

    #[Test]
    public function theMintedTokenDoesNotContainTheKeyOrTheSalt(): void
    {
        $h = new Harness($this);
        $h->http->setDefault(FakeHttpClient::json(200, Fixtures::claim()));
        $h->validate(Fixtures::validateBody());
        $request = $h->http->requests()[0];
        $this->assertStringNotContainsString(Wire::FAKE_KEY, (string) $request->header('authorization'));
        $this->assertStringNotContainsString(base64_encode(Wire::FAKE_KEY), (string) $request->header('authorization'));
        $this->assertStringNotContainsString(Wire::FAKE_KEY, $request->body . $request->path . $request->query);
        $this->assertStringNotContainsString(Wire::FAKE_SALT, $request->body . $request->path . $request->query);
    }
}
