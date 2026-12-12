<?php

/**
 * Shape-tolerant readers for module value objects whose property names the plan does not fix.
 *
 * Looks a field up as an array key or public property or getter, trying the name as given,
 * snake_case and camelCase, and unwraps backed enums to their string value.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use BackedEnum;
use OutOfBoundsException;

final class Probe
{
    /**
     * @return list<string>
     */
    private static function spellings(string $name): array
    {
        $snake = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $name));
        $camel = lcfirst(str_replace(' ', '', ucwords(str_replace('_', ' ', $snake))));
        return array_values(array_unique([$name, $snake, $camel]));
    }

    public static function has(mixed $subject, string $name): bool
    {
        try {
            self::lookup($subject, $name);
            return true;
        } catch (OutOfBoundsException) {
            return false;
        }
    }

    public static function get(mixed $subject, string $name): mixed
    {
        return self::unwrap(self::lookup($subject, $name));
    }

    private static function lookup(mixed $subject, string $name): mixed
    {
        foreach (self::spellings($name) as $spelling) {
            if (is_array($subject) && array_key_exists($spelling, $subject)) {
                return $subject[$spelling];
            }
            if (is_object($subject)) {
                if (property_exists($subject, $spelling)) {
                    $rp = new \ReflectionProperty($subject, $spelling);
                    if ($rp->isPublic()) {
                        return $rp->getValue($subject);
                    }
                }
                foreach ([$spelling, 'get' . ucfirst($spelling)] as $method) {
                    if (method_exists($subject, $method)) {
                        $rm = new \ReflectionMethod($subject, $method);
                        if ($rm->isPublic() && $rm->getNumberOfRequiredParameters() === 0) {
                            return $rm->invoke($subject);
                        }
                    }
                }
            }
        }
        throw new OutOfBoundsException('No field ' . $name . ' on ' . get_debug_type($subject));
    }

    private static function unwrap(mixed $value): mixed
    {
        return $value instanceof BackedEnum ? $value->value : $value;
    }

    /**
     * Calls the first method that exists.
     *
     * @param list<string> $methods
     * @param list<mixed> $args
     */
    public static function call(object $target, array $methods, array $args = []): mixed
    {
        foreach ($methods as $method) {
            if (method_exists($target, $method)) {
                return $target->{$method}(...$args);
            }
        }
        throw new OutOfBoundsException(get_debug_type($target) . ' has none of: ' . implode(', ', $methods));
    }

    /**
     * Short class name, e.g. "Checked" or "Skipped".
     */
    public static function kind(object $outcome): string
    {
        $parts = explode('\\', $outcome::class);
        return end($parts);
    }
}
