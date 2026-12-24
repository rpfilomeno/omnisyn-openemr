<?php

/**
 * HTTP client for the OmniSyn integration API: auth, circuit breaker, idempotency, skip mapping.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Client;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use OpenEMR\Modules\OmniSyn\Auth\ActingUser;
use OpenEMR\Modules\OmniSyn\Auth\TokenMinter;
use OpenEMR\Modules\OmniSyn\Client\Dto\Checked;
use OpenEMR\Modules\OmniSyn\Client\Dto\CheckOutcome;
use OpenEMR\Modules\OmniSyn\Client\Dto\ClaimResult;
use OpenEMR\Modules\OmniSyn\Client\Dto\EventResult;
use OpenEMR\Modules\OmniSyn\Client\Dto\NeedsInput;
use OpenEMR\Modules\OmniSyn\Client\Dto\PatientPutResult;
use OpenEMR\Modules\OmniSyn\Client\Dto\PingResult;
use OpenEMR\Modules\OmniSyn\Client\Dto\Skipped;
use OpenEMR\Modules\OmniSyn\Client\Dto\TasksResult;
use OpenEMR\Modules\OmniSyn\Mapping\BodyAllowList;
use OpenEMR\Modules\OmniSyn\Settings\OmniSynSettings;
use Psr\Clock\ClockInterface;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

final readonly class OmniSynClient implements OmniSynClientInterface
{
    private const PREFIX = '/integration/v1/';
    private const TOKEN_PATTERN = '/^(SYN|OEMR)-[A-Za-z0-9-]{2,40}$/D';
    public const MAX_SERVER_MESSAGE = 300;
    public const GROSS_FIELD = 'gross_sgd';
    private const REF_PATTERN = '/^[A-Za-z0-9_-]{1,64}$/D';

    public function __construct(
        private ClientInterface $http,
        private RequestFactoryInterface $requests,
        private StreamFactoryInterface $streams,
        private TokenMinter $minter,
        private CircuitBreaker $breaker,
        private IdempotencyKeyFactory $keys,
        private RequestLogger $logger,
        private ResponseDecoder $decoder,
        private BodyAllowList $allowList,
        private ClockInterface $clock,
        private OmniSynSettings $settings,
    ) {
    }

    public function ping(ActingUser $user): PingResult|Skipped
    {
        return $this->execute('GET', 'ping', 'ping', $user, null, null, false, [200], $this->decoder->ping(...));
    }

    public function putPatient(ActingUser $user, string $patientToken, array $body): PatientPutResult|Skipped
    {
        if (preg_match(self::TOKEN_PATTERN, $patientToken) !== 1) {
            throw new \InvalidArgumentException('Patient token does not match the contract pattern.');
        }
        $this->allowList->assertPatient($body);
        return $this->execute('PUT', 'patients/{token}', 'patients/' . $patientToken, $user, $body, null, true, [200, 201], $this->decoder->patient(...));
    }

    public function validate(ActingUser $user, array $body): CheckOutcome
    {
        $this->allowList->assertValidate($body);
        $encounterRef = $body['encounter_ref'] ?? 'none';
        $key = $this->keys->forValidate(is_string($encounterRef) ? $encounterRef : 'none', $body);
        $result = $this->execute('POST', 'claims/validate', 'claims/validate', $user, $body, $key, true, [200], $this->decoder->claim(...), requiredField: self::GROSS_FIELD);
        return $result instanceof Skipped || $result instanceof NeedsInput ? $result : new Checked($result);
    }

    public function getClaim(ActingUser $user, string $claimRef): ClaimResult|Skipped
    {
        $this->assertRef($claimRef);
        return $this->execute('GET', 'claims/{ref}', 'claims/' . $claimRef, $user, null, null, true, [200], $this->decoder->claim(...));
    }

    public function getTasks(ActingUser $user, string $claimRef): TasksResult|Skipped
    {
        $this->assertRef($claimRef);
        return $this->execute('GET', 'tasks', 'tasks?claim_ref=' . $claimRef, $user, null, null, true, [200], $this->decoder->tasks(...));
    }

    public function postSkippedEvent(ActingUser $user, array $body, string $idempotencyKey): EventResult|Skipped
    {
        $this->allowList->assertEvent($body);
        return $this->execute('POST', 'events', 'events', $user, $body, $idempotencyKey, true, [201], $this->decoder->event(...), false, true);
    }

    /**
     * @template T of object
     * @param array<string, mixed>|null $body
     * @param list<int> $okStatuses
     * @param callable(array<string, mixed>): T $decode
     * @param bool $isolated the call honours an open circuit and ends a half-open probe, but its
     *                       own failures never open the circuit that guards the check itself
     * @param ?string $requiredField when set, a 400 that names this field as missing is returned as NeedsInput
     * @return ($requiredField is null ? T|Skipped : T|Skipped|NeedsInput)
     */
    private function execute(
        string $method,
        string $route,
        string $path,
        ActingUser $user,
        ?array $body,
        ?string $idempotencyKey,
        bool $useBreaker,
        array $okStatuses,
        callable $decode,
        bool $isRetry = false,
        bool $isolated = false,
        ?string $requiredField = null,
    ): object {
        $started = $this->clock->now();
        if ($useBreaker && !$isRetry && !$this->breaker->allowRequest()) {
            return $this->skip(SkipReason::CircuitOpen, $method, $route, 0, $started);
        }

        $request = $this->requests->createRequest($method, rtrim($this->settings->baseUrl, '/') . self::PREFIX . $path)
            ->withHeader('x-omnisyn-integration', $this->settings->integrationId)
            ->withHeader('Authorization', 'Bearer ' . $this->minter->mint($user, $this->settings))
            ->withHeader('Accept', 'application/json');
        if ($idempotencyKey !== null) {
            $request = $request->withHeader('Idempotency-Key', $idempotencyKey);
        }
        if ($body !== null) {
            $request = $request
                ->withHeader('Content-Type', 'application/json')
                ->withBody($this->streams->createStream(json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION)));
        }

        try {
            $response = $this->http->sendRequest($request);
        } catch (ClientExceptionInterface $e) {
            $reason = $this->isTimeout($e) ? SkipReason::Timeout : SkipReason::NetworkError;
            return $this->skip($reason, $method, $route, 0, $started, $useBreaker, null, $isolated);
        }

        $status = $response->getStatusCode();
        $raw = (string) $response->getBody();

        if (in_array($status, $okStatuses, true)) {
            try {
                $value = $decode($this->decoder->parseJson($raw));
            } catch (ResponseDecodeException) {
                return $this->skip(SkipReason::SchemaMismatch, $method, $route, $status, $started, $useBreaker, new Skipped(SkipReason::SchemaMismatch, $status, true), $isolated);
            }
            if ($useBreaker && $isolated) {
                $this->breaker->recordReachable();
            } elseif ($useBreaker) {
                $this->breaker->recordSuccess();
            }
            $claimRef = $value instanceof ClaimResult ? $value->claimRef : null;
            $this->logger->log($method, $route, $status, $claimRef, $this->elapsedMs($started), null);
            return $value;
        }

        if ($status >= 500) {
            return $this->skip(SkipReason::Http5xx, $method, $route, $status, $started, $useBreaker, null, $isolated);
        }
        if ($useBreaker && ($status === 401 || $status === 403 || $status === 400 || $status === 404 || $status === 422)) {
            // The server answered: that ends a half-open probe. The refusal is still reported below.
            $this->breaker->recordReachable();
        }
        if ($status === 401) {
            return $this->skip(SkipReason::Http401, $method, $route, $status, $started, false);
        }
        if ($status === 403) {
            return $this->skip(SkipReason::Http403, $method, $route, $status, $started, false);
        }
        if ($status === 422 && $idempotencyKey !== null && $this->errorCode($raw) === 'IDEMPOTENCY_KEY_REUSED') {
            if (!$isRetry) {
                $this->logger->log($method, $route, $status, null, $this->elapsedMs($started), null);
                return $this->execute($method, $route, $path, $user, $body, $this->keys->withRetrySuffix($idempotencyKey), $useBreaker, $okStatuses, $decode, true, $isolated);
            }
            return $this->skip(SkipReason::SchemaMismatch, $method, $route, $status, $started, false, new Skipped(SkipReason::SchemaMismatch, $status, true));
        }
        if ($status === 400 && $requiredField !== null && $this->isMissingField($raw, $requiredField)) {
            // The clerk left a required value out: the server was reached and nothing failed, so nothing is queued.
            $this->logger->log($method, $route, $status, null, $this->elapsedMs($started), null);
            return new NeedsInput($requiredField);
        }
        if ($status === 400 || $status === 404 || $status === 422) {
            $message = $status === 400 ? $this->errorMessage($raw) : null;
            return $this->skip(SkipReason::SchemaMismatch, $method, $route, $status, $started, false, new Skipped(SkipReason::SchemaMismatch, $status, true, $status === 404, $message));
        }
        // 429, other 4xx and unexpected statuses have no enum value of their own.
        return $this->skip(SkipReason::NetworkError, $method, $route, $status, $started, $useBreaker, null, $isolated);
    }

    /**
     * Logs the skip and counts outage-type failures against the circuit breaker.
     */
    private function skip(
        SkipReason $reason,
        string $method,
        string $route,
        int $status,
        \DateTimeInterface $started,
        bool $trip = false,
        ?Skipped $override = null,
        bool $isolated = false,
    ): Skipped {
        $this->logger->log($method, $route, $status, null, $this->elapsedMs($started), $reason);
        if ($trip && $isolated) {
            $this->breaker->recordProbeFailure();
        } elseif ($trip) {
            $this->breaker->recordFailure();
        }
        return $override ?? new Skipped($reason, $status === 0 ? null : $status);
    }

    private function elapsedMs(\DateTimeInterface $started): int
    {
        $delta = (float) $this->clock->now()->format('U.u') - (float) $started->format('U.u');
        return max(0, (int) round($delta * 1000));
    }

    private function isMissingField(string $raw, string $field): bool
    {
        try {
            $data = $this->decoder->parseJson($raw);
        } catch (ResponseDecodeException) {
            return false;
        }
        $missing = $data['missing'] ?? null;
        return ($data['code'] ?? null) === 'VALIDATION' && is_array($missing) && in_array($field, $missing, true);
    }

    private function errorCode(string $raw): ?string
    {
        try {
            $data = $this->decoder->parseJson($raw);
        } catch (ResponseDecodeException) {
            return null;
        }
        $code = $data['code'] ?? null;
        return is_string($code) ? $code : null;
    }

    /**
     * OmniSyn's own `error` text of a 400, for the clerk. It is taken for a 400 only. Format characters (\p{Cf}) are
     * removed entirely, so a zero-width space inside a word does not split it. Runs of control characters and
     * whitespace become one blank, the text is trimmed, capped at MAX_SERVER_MESSAGE characters and trimmed again after
     * the cut. Null when nothing is left. The caller shows it escaped
     * and it is never logged or stored. The module cannot know whether OmniSyn echoes entered values in this text, so
     * it is treated as untrusted text.
     */
    private function errorMessage(string $raw): ?string
    {
        try {
            $data = $this->decoder->parseJson($raw);
        } catch (ResponseDecodeException) {
            return null;
        }
        $error = $data['error'] ?? null;
        if (!is_string($error)) {
            return null;
        }
        $withoutFormat = preg_replace('/\p{Cf}+/u', '', $error);
        if ($withoutFormat === null) {
            return null;
        }
        $collapsed = preg_replace('/[\p{Cc}\s]+/u', ' ', $withoutFormat);
        if ($collapsed === null) {
            return null;
        }
        $clean = trim(mb_substr(trim($collapsed), 0, self::MAX_SERVER_MESSAGE));
        return $clean === '' ? null : $clean;
    }

    /**
     * The exception text is read only to classify a timeout; it is never logged or shown.
     */
    private function isTimeout(ClientExceptionInterface $e): bool
    {
        if (($e instanceof ConnectException || $e instanceof RequestException) && ($e->getHandlerContext()['errno'] ?? null) === 28) {
            return true;
        }
        $text = strtolower($e->getMessage());
        return str_contains($text, 'timed out') || str_contains($text, 'timeout') || str_contains($text, 'curl error 28');
    }

    private function assertRef(string $ref): void
    {
        if (preg_match(self::REF_PATTERN, $ref) !== 1) {
            throw new \InvalidArgumentException('Reference does not match the contract pattern.');
        }
    }
}
