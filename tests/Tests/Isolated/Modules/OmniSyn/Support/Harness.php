<?php

/**
 * Builds the OmniSyn client stack on fakes: scripted HTTP, fixed clock, spy logger, in-memory breaker.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use GuzzleHttp\Psr7\HttpFactory;
use OpenEMR\Modules\OmniSyn\Auth\ActingUser;
use OpenEMR\Modules\OmniSyn\Client\CircuitStateStore;
use OpenEMR\Modules\OmniSyn\Client\OmniSynClient;
use PHPUnit\Framework\TestCase;

final class Harness
{
    public readonly FakeHttpClient $http;
    public readonly FakeClock $clock;
    public readonly SpyLogger $logger;
    public readonly Wire $wire;
    public readonly CircuitStateStore $store;

    /**
     * @param array<string, mixed> $named
     */
    public function __construct(TestCase $case, array $named = [])
    {
        $this->http = new FakeHttpClient();
        $this->clock = new FakeClock();
        $this->logger = new SpyLogger();
        $this->wire = new Wire($case);
        $this->wire->named($named);
        $this->store = CircuitStore::create();
        $this->wire->with($this->http)->with($this->clock)->with($this->logger)->with(new HttpFactory());
        $this->wire->with($this->store);
    }

    public function client(): OmniSynClient
    {
        return $this->wire->make(OmniSynClient::class);
    }

    public function user(string $role = 'CLINIC_CLERK', int $id = 42): ActingUser
    {
        return $this->wire->make(ActingUser::class, ['role' => $role, 'userId' => $id, 'id' => $id]);
    }

    /**
     * @param array<string, mixed> $body
     */
    public function validate(array $body, ?ActingUser $user = null): object
    {
        $user ??= $this->user();
        $this->wire->with($user);
        /** @var object $out */
        $out = $this->wire->invoke($this->clientInstance(), 'validate', [], $this->bodyNames($body));
        return $out;
    }

    /**
     * @param array<string, mixed> $body
     */
    public function putPatient(string $token, array $body, ?ActingUser $user = null): mixed
    {
        $user ??= $this->user();
        $this->wire->with($user);
        return $this->wire->invoke(
            $this->clientInstance(),
            'putPatient',
            [],
            $this->bodyNames($body) + ['token' => $token, 'patientToken' => $token],
        );
    }

    public function getClaim(string $ref, ?ActingUser $user = null): mixed
    {
        $user ??= $this->user();
        $this->wire->with($user);
        return $this->wire->invoke($this->clientInstance(), 'getClaim', [], ['ref' => $ref, 'claimRef' => $ref]);
    }

    public function getTasks(string $ref, ?ActingUser $user = null): mixed
    {
        $user ??= $this->user();
        $this->wire->with($user);
        return $this->wire->invoke($this->clientInstance(), 'getTasks', [], ['ref' => $ref, 'claimRef' => $ref]);
    }

    /**
     * @param array<string, mixed> $body
     */
    public function postEvent(array $body, string $idempotencyKey, ?ActingUser $user = null): object
    {
        $user ??= $this->user();
        $this->wire->with($user);
        $out = $this->wire->invoke(
            $this->clientInstance(),
            'postSkippedEvent',
            [],
            $this->bodyNames($body) + ['idempotencyKey' => $idempotencyKey, 'key' => $idempotencyKey],
        );
        if (!is_object($out)) {
            throw new \LogicException('postSkippedEvent did not return an outcome object');
        }
        return $out;
    }

    public function ping(?ActingUser $user = null): mixed
    {
        $user ??= $this->user();
        $this->wire->with($user);
        return $this->wire->invoke($this->clientInstance(), 'ping');
    }

    private ?OmniSynClient $client = null;

    /**
     * One client per harness so the breaker state, built once, persists across calls.
     */
    public function clientInstance(): OmniSynClient
    {
        return $this->client ??= $this->client();
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function bodyNames(array $body): array
    {
        $named = [];
        foreach (['body', 'payload', 'request', 'data', 'event', 'attributes', 'fields', 'claim', 'attrs'] as $name) {
            $named[$name] = $body;
        }
        return $named;
    }

    /**
     * Asserts every request recorded so far obeys the contract: only the six operations, bodies inside the
     * allow-list with valid patterns, never a decided_by, and no identity-shaped value.
     */
    public function assertAllRequestsContractClean(TestCase $case): void
    {
        $allowed = [
            ['GET', '#^/integration/v1/ping$#'],
            ['PUT', '#^/integration/v1/patients/(SYN|OEMR)-[A-Za-z0-9-]{2,40}$#'],
            ['POST', '#^/integration/v1/claims/validate$#'],
            ['GET', '#^/integration/v1/claims/[A-Za-z0-9_-]{1,64}$#'],
            ['GET', '#^/integration/v1/tasks$#'],
            ['POST', '#^/integration/v1/events$#'],
        ];
        foreach ($this->http->requests() as $request) {
            $matched = false;
            foreach ($allowed as [$method, $pattern]) {
                if ($request->method === $method && preg_match($pattern, $request->path) === 1) {
                    $matched = true;
                }
            }
            $case->assertTrue($matched, 'Request outside the six contract operations: ' . $request->method . ' ' . $request->path);
            $case->assertStringNotContainsString('decided_by', $request->body . $request->path . $request->query);
            $body = $request->json();
            if ($body === null) {
                continue;
            }
            $operation = match (true) {
                $request->path === '/integration/v1/claims/validate' => OpenApi::VALIDATE,
                $request->method === 'PUT' => OpenApi::PATIENT,
                default => OpenApi::EVENT,
            };
            $case->assertSame([], OpenApi::violations($operation, $body), 'Outgoing body violates the contract allow-list');
        }
    }
}
