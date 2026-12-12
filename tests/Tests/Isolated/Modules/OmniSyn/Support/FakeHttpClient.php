<?php

/**
 * Scripted PSR-18 client: replays queued responses or throwables and records every request.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use GuzzleHttp\Psr7\Response;
use LogicException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

final class FakeHttpClient implements ClientInterface
{
    /** @var list<ResponseInterface|Throwable> */
    private array $queue = [];

    private ResponseInterface|Throwable|null $default = null;

    /** @var list<RecordedRequest> */
    private array $requests = [];

    /** @var list<string> */
    private array $responseBodies = [];

    /** @var (\Closure(int, RecordedRequest): void)|null called after each request is recorded, with its 1-based number */
    public ?\Closure $afterRequest = null;

    public function enqueue(ResponseInterface|Throwable ...$items): self
    {
        foreach ($items as $item) {
            $this->queue[] = $item;
        }
        return $this;
    }

    public function setDefault(ResponseInterface|Throwable $item): self
    {
        $this->default = $item;
        return $this;
    }

    /**
     * @param array<string, mixed>|string $body
     */
    public static function json(int $status, array|string $body): Response
    {
        $payload = is_string($body) ? $body : json_encode($body, JSON_THROW_ON_ERROR);
        return new Response($status, ['Content-Type' => 'application/json'], $payload);
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $headers = [];
        foreach ($request->getHeaders() as $name => $values) {
            $headers[strtolower((string) $name)] = implode(', ', $values);
        }
        $stream = $request->getBody();
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        $this->requests[] = new RecordedRequest(
            $request->getMethod(),
            $request->getUri()->getPath(),
            $request->getUri()->getQuery(),
            $headers,
            (string) $stream,
        );
        if ($this->afterRequest !== null) {
            ($this->afterRequest)(count($this->requests), $this->requests[count($this->requests) - 1]);
        }

        $next = array_shift($this->queue) ?? $this->default;
        if ($next === null) {
            throw new LogicException('FakeHttpClient has no scripted response left for ' . $request->getMethod() . ' ' . $request->getUri()->getPath());
        }
        if ($next instanceof Throwable) {
            throw $next;
        }
        $body = (string) $next->getBody();
        if ($next->getBody()->isSeekable()) {
            $next->getBody()->rewind();
        }
        $this->responseBodies[] = $body;
        return $next;
    }

    /**
     * @return list<RecordedRequest>
     */
    public function requests(): array
    {
        return $this->requests;
    }

    public function count(): int
    {
        return count($this->requests);
    }

    /**
     * @return list<string>
     */
    public function responseBodies(): array
    {
        return $this->responseBodies;
    }
}
