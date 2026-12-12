<?php

/**
 * One request captured by FakeHttpClient.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

final readonly class RecordedRequest
{
    /**
     * @param array<string, string> $headers lower-cased header name => joined value
     */
    public function __construct(
        public string $method,
        public string $path,
        public string $query,
        public array $headers,
        public string $body,
    ) {
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function json(): ?array
    {
        if ($this->body === '') {
            return null;
        }
        $decoded = json_decode($this->body, true);
        if (!is_array($decoded)) {
            return null;
        }
        $typed = [];
        foreach ($decoded as $key => $value) {
            $typed[(string) $key] = $value;
        }
        return $typed;
    }

    /**
     * The compact JWT with the "Bearer " prefix removed, or null.
     */
    public function bearer(): ?string
    {
        $auth = $this->header('authorization');
        if ($auth === null || !str_starts_with($auth, 'Bearer ')) {
            return null;
        }
        return substr($auth, 7);
    }
}
