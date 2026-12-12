<?php

/**
 * Deterministic idempotency keys: the same logical body always gets the same key.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Client;

final class IdempotencyKeyFactory
{
    private const JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    /**
     * @param array<array-key, mixed> $body
     */
    public function forValidate(string $encounterRef, array $body): string
    {
        return 'oe:' . $this->safe($encounterRef) . ':' . substr(hash('sha256', $this->canonicalJson($body)), 0, 40);
    }

    public function forEvent(string $encounterRef, string $reason, string $occurredAt): string
    {
        return 'oe-skip:' . substr(hash('sha256', $encounterRef . '|' . $reason . '|' . $occurredAt), 0, 40);
    }

    public function withRetrySuffix(string $key): string
    {
        return $key . ':r1';
    }

    /**
     * Object keys sorted recursively; list order is kept.
     *
     * @param array<array-key, mixed> $value
     */
    public function canonicalJson(array $value): string
    {
        return json_encode($this->sorted($value), self::JSON_FLAGS);
    }

    private function safe(string $text): string
    {
        return substr((string) preg_replace('/[^A-Za-z0-9._-]/', '', $text), 0, 64);
    }

    /**
     * @param array<array-key, mixed> $value
     * @return array<array-key, mixed>
     */
    private function sorted(array $value): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->sorted($item);
            }
        }
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }
        return $value;
    }
}
