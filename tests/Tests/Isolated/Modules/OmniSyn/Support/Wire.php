<?php

/**
 * Minimal reflection auto-wirer for the OmniSyn tests.
 *
 * The module's constructors are not fixed by the plan, so tests build objects by type (registered
 * fakes first, then real concrete classes, then PHPUnit stubs for interfaces) and by normalised
 * parameter name for scalars. That keeps the tests tied to behaviour rather than to argument order.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use Closure;
use OpenEMR\Modules\OmniSyn\Auth\RandomJtiGenerator;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionEnum;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionUnionType;
use RuntimeException;

final class Wire
{
    /** Fake secret. It is not a credential and matches nothing real. */
    public const FAKE_KEY = 'unit-test-fake-key-not-real';
    public const FAKE_SALT = 'unit-test-fake-salt-not-real';
    public const INTEGRATION_ID = 'unit-test-integration';
    public const FACILITY_TOKEN = 'FAC-0123456789abcdef01234567';

    /** @var array<string, object> */
    private array $instances = [];

    /** @var array<string, mixed> */
    private array $named = [];

    public function __construct(private readonly TestCase $case)
    {
        $this->named = self::normalise(self::defaults());
        // The production JTI source, so tokens carry a real random jti and never an auto-stubbed empty string.
        $this->with(new RandomJtiGenerator());
    }

    /**
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        $roleMap = ['Clerks' => 'CLINIC_CLERK', 'Physicians' => 'CLINIC_DOCTOR'];
        return [
            'enabled' => true,
            'killswitch' => true,
            'baseUrl' => 'https://omnisyn.invalid.example',
            'baseUri' => 'https://omnisyn.invalid.example',
            'integrationId' => self::INTEGRATION_ID,
            'integrationKey' => self::FAKE_KEY,
            'integrationSecret' => self::FAKE_KEY,
            'apiKey' => self::FAKE_KEY,
            'key' => self::FAKE_KEY,
            'secret' => self::FAKE_KEY,
            'salt' => self::FAKE_SALT,
            'siteId' => 'default',
            'timeoutMs' => 3000,
            'timeout' => 3000,
            'circuitFailureThreshold' => 5,
            'failureThreshold' => 5,
            'threshold' => 5,
            'circuitCooldownSeconds' => 60,
            'cooldownSeconds' => 60,
            'cooldown' => 60,
            'roleMap' => $roleMap,
            'roles' => $roleMap,
            'tospCodeTypes' => ['TOSP'],
            'tospTypes' => ['TOSP'],
            'carePosMap' => [],
            'careSettingPosMap' => [],
            'residencyFieldId' => 'residency',
            'residencyField' => 'residency',
            'backoffCapSeconds' => 900,
            'backoffCap' => 900,
            'outboxIntervalMinutes' => 5,
            'userId' => 42,
            'id' => 42,
            'role' => 'CLINIC_CLERK',
            'actingRole' => 'CLINIC_CLERK',
            'facilityToken' => self::FACILITY_TOKEN,
            'facility' => self::FACILITY_TOKEN,
            'facilityId' => self::FACILITY_TOKEN,
            'username' => 'clinic_user',
            'user' => 'clinic_user',
        ];
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private static function normalise(array $values): array
    {
        $out = [];
        foreach ($values as $name => $value) {
            $out[self::norm((string) $name)] = $value;
        }
        return $out;
    }

    private static function norm(string $name): string
    {
        return strtolower((string) preg_replace('/[^a-zA-Z0-9]/', '', $name));
    }

    /**
     * @param array<string, mixed> $named
     */
    public function named(array $named): self
    {
        $this->named = array_merge($this->named, self::normalise($named));
        return $this;
    }

    /**
     * Registers an instance for its own class and every ancestor and interface.
     */
    public function with(object $instance): self
    {
        $types = array_merge([$instance::class], class_parents($instance) ?: [], class_implements($instance) ?: []);
        foreach ($types as $type) {
            $this->instances[$type] = $instance;
        }
        return $this;
    }

    /**
     * Drops cached instances of a class (so the next make() builds a fresh one with new named values).
     */
    public function forget(string $class): self
    {
        foreach (array_keys($this->instances) as $type) {
            if ($type === $class || is_subclass_of($this->instances[$type], $class)) {
                unset($this->instances[$type]);
            }
        }
        return $this;
    }

    /**
     * Builds a class, wiring each constructor parameter.
     *
     * @template T of object
     * @param class-string<T> $class
     * @param array<string, mixed> $named extra named overrides for this build only
     * @return T
     */
    public function make(string $class, array $named = []): object
    {
        $saved = $this->named;
        $this->named = array_merge($this->named, self::normalise($named));
        try {
            $instance = $this->build($class);
        } finally {
            $this->named = $saved;
        }
        $this->with($instance);
        return $instance;
    }

    /**
     * Invokes a method with parameters resolved the same way constructor parameters are.
     *
     * @param array<string, mixed> $named
     * @param array<int, mixed> $positional leading arguments the caller fixes itself
     */
    public function invoke(object $target, string $method, array $positional = [], array $named = []): mixed
    {
        $saved = $this->named;
        $this->named = array_merge($this->named, self::normalise($named));
        try {
            $ref = new ReflectionMethod($target, $method);
            $args = $positional;
            foreach ($ref->getParameters() as $i => $param) {
                if ($i < count($positional)) {
                    continue;
                }
                $args[] = $this->resolve($param);
            }
            return $ref->invokeArgs($target, $args);
        } finally {
            $this->named = $saved;
        }
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private function build(string $class): object
    {
        if (!class_exists($class)) {
            throw new RuntimeException('Class ' . $class . ' does not exist (module source missing or contract differs)');
        }
        $ref = new ReflectionClass($class);
        $ctor = $ref->getConstructor();
        if ($ctor === null) {
            return $ref->newInstance();
        }
        $args = [];
        foreach ($ctor->getParameters() as $param) {
            $args[] = $this->resolve($param);
        }
        return $ref->newInstanceArgs($args);
    }

    private function resolve(ReflectionParameter $param): mixed
    {
        $type = $param->getType();
        $classType = null;
        $builtin = null;
        $nullable = $type === null || $type->allowsNull();
        $candidates = [];
        if ($type instanceof ReflectionNamedType) {
            $candidates = [$type];
        } elseif ($type instanceof ReflectionUnionType) {
            $candidates = $type->getTypes();
        }
        foreach ($candidates as $candidate) {
            if (!$candidate instanceof ReflectionNamedType || $candidate->getName() === 'null') {
                continue;
            }
            $candidateName = $candidate->getName();
            if ($candidate->isBuiltin()) {
                $builtin ??= $candidateName;
            } elseif (class_exists($candidateName) || interface_exists($candidateName) || enum_exists($candidateName)) {
                $classType ??= $candidateName;
            }
        }

        $key = self::norm($param->getName());
        if ($classType !== null) {
            return $this->resolveClass($param, $classType, $key, $nullable);
        }
        if (array_key_exists($key, $this->named)) {
            return self::coerce($this->named[$key], $builtin);
        }
        if ($param->isDefaultValueAvailable()) {
            return $param->getDefaultValue();
        }
        if ($nullable) {
            return null;
        }
        return match ($builtin) {
            'string' => '',
            'int' => 0,
            'float' => 0.0,
            'bool' => false,
            'array', 'iterable' => [],
            'callable' => static fn (): array => [],
            default => null,
        };
    }

    /**
     * @param class-string $type
     */
    private function resolveClass(ReflectionParameter $param, string $type, string $key, bool $nullable): mixed
    {
        if (array_key_exists($key, $this->named) && is_object($this->named[$key]) && $this->named[$key] instanceof $type) {
            return $this->named[$key];
        }
        if (isset($this->instances[$type])) {
            return $this->instances[$type];
        }
        foreach ($this->instances as $instance) {
            if ($instance instanceof $type) {
                return $instance;
            }
        }
        if ($type === Closure::class) {
            return $this->named[$key] ?? static fn (): array => [];
        }
        if (enum_exists($type)) {
            $enum = new ReflectionEnum($type);
            if (array_key_exists($key, $this->named) && is_string($this->named[$key]) && $enum->isBacked() && is_subclass_of($type, \BackedEnum::class)) {
                $found = $type::tryFrom($this->named[$key]);
                if ($found !== null) {
                    return $found;
                }
            }
            $cases = $type::cases();
            return $cases[0];
        }
        if ($param->isDefaultValueAvailable()) {
            return $param->getDefaultValue();
        }
        $ref = new ReflectionClass($type);
        if ($ref->isInstantiable()) {
            $instance = $this->build($type);
            $this->instances[$type] = $instance;
            return $instance;
        }
        return $this->stub($type);
    }

    /**
     * @param class-string $type
     */
    private function stub(string $type): object
    {
        $create = new ReflectionMethod($this->case, 'createStub');
        $stub = $create->invoke($this->case, $type);
        if (!is_object($stub)) {
            throw new RuntimeException('createStub did not return an object for ' . $type);
        }
        $this->instances[$type] = $stub;
        return $stub;
    }

    private static function coerce(mixed $value, ?string $builtin): mixed
    {
        if (!is_scalar($value)) {
            return $value;
        }
        return match ($builtin) {
            'string' => (string) $value,
            'int' => (int) $value,
            'float' => (float) $value,
            'bool' => (bool) $value,
            default => $value,
        };
    }
}
