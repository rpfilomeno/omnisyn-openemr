<?php

/**
 * Reads docs/omnisyn/openapi.json at test time and exposes the request allow-lists and value
 * patterns from it, so no key list or pattern is copied into a test by hand.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use RuntimeException;

final class OpenApi
{
    public const VALIDATE = ['/integration/v1/claims/validate', 'post'];
    public const PATIENT = ['/integration/v1/patients/{token}', 'put'];
    public const EVENT = ['/integration/v1/events', 'post'];

    /** @var array<string, mixed>|null */
    private static ?array $doc = null;

    /**
     * Narrows a decoded JSON value to an object-shaped array with string keys.
     *
     * @return array<string, mixed>
     */
    public static function obj(mixed $value, string $what = 'node'): array
    {
        if (!is_array($value)) {
            throw new RuntimeException($what . ' is not an object');
        }
        $out = [];
        foreach ($value as $key => $child) {
            $out[(string) $key] = $child;
        }
        return $out;
    }

    /**
     * Narrows a decoded JSON value to a list of strings (for enums and required lists).
     *
     * @return list<string>
     */
    public static function strings(mixed $value, string $what = 'node'): array
    {
        if (!is_array($value)) {
            throw new RuntimeException($what . ' is not a list');
        }
        $out = [];
        foreach ($value as $child) {
            if (!is_string($child)) {
                throw new RuntimeException($what . ' holds a non-string');
            }
            $out[] = $child;
        }
        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public static function doc(): array
    {
        if (self::$doc === null) {
            $path = dirname(__DIR__, 6) . '/docs/omnisyn/openapi.json';
            $raw = file_get_contents($path);
            if ($raw === false) {
                throw new RuntimeException('Cannot read ' . $path);
            }
            self::$doc = self::obj(json_decode($raw, true, 512, JSON_THROW_ON_ERROR), 'openapi.json');
        }
        return self::$doc;
    }

    /**
     * @param array<string, mixed> $node
     * @return array<string, mixed>
     */
    public static function resolve(array $node): array
    {
        while (isset($node['$ref']) && is_string($node['$ref'])) {
            $pointer = $node['$ref'];
            $cursor = self::doc();
            foreach (explode('/', ltrim($pointer, '#/')) as $segment) {
                $next = $cursor[$segment] ?? null;
                if (!is_array($next)) {
                    throw new RuntimeException('Unresolvable $ref ' . $pointer);
                }
                $cursor = self::obj($next);
            }
            $node = $cursor;
        }
        return $node;
    }

    /**
     * Follows a chain of object keys from a node, failing loudly when one is missing.
     *
     * @param array<string, mixed> $node
     * @return array<string, mixed>
     */
    public static function at(array $node, string ...$path): array
    {
        foreach ($path as $step) {
            if (!array_key_exists($step, $node)) {
                throw new RuntimeException('Schema has no ' . $step);
            }
            $node = self::obj($node[$step], $step);
        }
        return $node;
    }

    /**
     * The enum values of a named component schema.
     *
     * @return list<string>
     */
    public static function enumOf(string $schemaName): array
    {
        $schema = self::resolve(['$ref' => '#/components/schemas/' . $schemaName]);
        return self::strings($schema['enum'] ?? null, $schemaName . '.enum');
    }

    /**
     * @param array{0: string, 1: string} $operation
     * @return array<string, mixed>
     */
    public static function requestSchema(array $operation): array
    {
        try {
            $schema = self::at(self::doc(), 'paths', $operation[0], $operation[1], 'requestBody', 'content', 'application/json', 'schema');
        } catch (RuntimeException) {
            throw new RuntimeException('No request schema for ' . $operation[1] . ' ' . $operation[0]);
        }
        return self::resolve($schema);
    }

    /**
     * @param array{0: string, 1: string} $operation
     * @return list<string>
     */
    public static function topLevelKeys(array $operation): array
    {
        return array_keys(self::at(self::requestSchema($operation), 'properties'));
    }

    /**
     * @return list<string>
     */
    public static function lineItemKeys(): array
    {
        $items = self::resolve(self::at(self::requestSchema(self::VALIDATE), 'properties', 'line_items', 'items'));
        return array_keys(self::at($items, 'properties'));
    }

    /**
     * Pattern of a named component schema, as a ready-to-use preg expression.
     */
    public static function regex(string $schemaName): string
    {
        try {
            $schema = self::at(self::doc(), 'components', 'schemas', $schemaName);
        } catch (RuntimeException) {
            $schema = [];
        }
        if (!isset($schema['pattern']) || !is_string($schema['pattern'])) {
            throw new RuntimeException('No pattern on schema ' . $schemaName);
        }
        return '~' . str_replace('~', '\~', $schema['pattern']) . '~';
    }

    /**
     * Every way a body breaks its request schema: unknown keys (at any depth), failed patterns,
     * failed enums, failed consts. Empty list means the body is acceptable to the contract.
     *
     * @param array{0: string, 1: string} $operation
     * @param array<mixed> $body
     * @return list<string>
     */
    public static function violations(array $operation, array $body): array
    {
        return self::walkObject($body, self::requestSchema($operation), '$');
    }

    /**
     * @param array<mixed> $value
     * @param array<string, mixed> $schema
     * @return list<string>
     */
    private static function walkObject(array $value, array $schema, string $path): array
    {
        $out = [];
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        foreach ($value as $key => $child) {
            $keyName = (string) $key;
            if (!array_key_exists($keyName, $properties)) {
                $out[] = $path . '.' . $keyName . ' is not an allowed key';
                continue;
            }
            foreach (self::check($child, self::resolve(self::obj($properties[$keyName])), $path . '.' . $keyName) as $v) {
                $out[] = $v;
            }
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $schema
     * @return list<string>
     */
    private static function check(mixed $value, array $schema, string $path): array
    {
        if (isset($schema['anyOf']) && is_array($schema['anyOf'])) {
            $best = null;
            foreach ($schema['anyOf'] as $alt) {
                $problems = self::check($value, self::resolve(self::obj($alt)), $path);
                if ($problems === []) {
                    return [];
                }
                $best ??= $problems;
            }
            return $best ?? [];
        }
        $types = isset($schema['type']) ? (array) $schema['type'] : [];
        if ($value === null) {
            return in_array('null', $types, true) ? [] : [$path . ' is null but the schema does not allow null'];
        }
        $out = [];
        if (array_key_exists('const', $schema) && $schema['const'] !== $value) {
            $out[] = $path . ' does not equal the const';
        }
        if (isset($schema['enum']) && is_array($schema['enum']) && !in_array($value, $schema['enum'], true)) {
            $out[] = $path . ' is not in the enum';
        }
        if (isset($schema['pattern']) && is_string($schema['pattern'])) {
            if (!is_string($value) || preg_match('~' . str_replace('~', '\~', $schema['pattern']) . '~', $value) !== 1) {
                $out[] = $path . ' fails its pattern';
            }
        }
        if (is_array($value)) {
            if (isset($schema['properties'])) {
                foreach (self::walkObject($value, $schema, $path) as $v) {
                    $out[] = $v;
                }
            } elseif (isset($schema['items']) && is_array($schema['items'])) {
                if (isset($schema['maxItems']) && is_int($schema['maxItems']) && count($value) > $schema['maxItems']) {
                    $out[] = $path . ' has too many items';
                }
                $item = self::resolve(self::obj($schema['items']));
                foreach ($value as $i => $child) {
                    foreach (self::check($child, $item, $path . '[' . $i . ']') as $v) {
                        $out[] = $v;
                    }
                }
            }
        }
        return $out;
    }
}
