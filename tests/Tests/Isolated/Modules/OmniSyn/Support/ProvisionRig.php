<?php

/**
 * Builds the OmniSyn Provisioner on fakes: env fake, in-memory settings store behind the real SettingsRepository
 * and a prefix crypto, spy logger, fixed clock. Collaborators the settings steps do not use (module registry,
 * layout and demo stores) are auto-stubbed by Wire.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use Closure;
use OpenEMR\Modules\OmniSyn\Provision\Provisioner;
use OpenEMR\Modules\OmniSyn\Settings\SettingsRepository;
use OpenEMR\Modules\OmniSyn\Settings\SettingsStore;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class ProvisionRig
{
    /** Obviously fake; matches nothing real. */
    public const KEY = 'test-key-DO-NOT-USE-0001';
    public const URL = 'https://omnisyn.example.test';
    public const INTEGRATION_ID = 'synthetic-integration-0001';

    /** @var list<string> ACL group titles the group lookup offers */
    public const GROUPS = ['Clerks', 'Physicians', 'Front Office'];

    public readonly FakeEnvReader $env;
    public readonly InMemorySettingsStore $store;
    public readonly PrefixCrypto $crypto;
    public readonly SpyLogger $logger;
    public readonly FakeClock $clock;
    public readonly Wire $wire;
    public readonly SettingsRepository $repository;
    private ?Provisioner $provisioner = null;

    /**
     * @param array<string, string> $env by EnvVar case name
     * @param (Closure(InMemorySettingsStore): SettingsStore)|null $wrapStore decorates the store the code under test sees
     */
    public function __construct(TestCase $case, array $env = [], ?Closure $wrapStore = null)
    {
        $this->env = new FakeEnvReader($env);
        $this->store = new InMemorySettingsStore();
        $this->crypto = new PrefixCrypto();
        $this->logger = new SpyLogger();
        $this->clock = new FakeClock();
        $seen = $wrapStore === null ? $this->store : $wrapStore($this->store);
        $this->repository = new SettingsRepository($this->crypto, 'default', $seen, new NullLogger());

        $groups = static fn(): array => self::GROUPS;
        $this->wire = new Wire($case);
        $this->wire->named([
            'siteId' => 'default',
            'groupTitles' => $groups,
            'groupTitleList' => $groups,
            'aclGroupTitles' => $groups,
            'knownGroups' => $groups,
            'groupTitleLookup' => $groups,
            'groups' => $groups,
            'titles' => $groups,
        ]);
        $this->wire->with($this->env)->with($seen)->with($this->crypto)->with($this->logger)->with($this->clock)->with($this->repository);
    }

    public function provisioner(): Provisioner
    {
        return $this->provisioner ??= $this->wire->make(Provisioner::class);
    }

    /**
     * Steps 2 and 3, the entry the module manager listener uses.
     */
    public function runSettings(): object
    {
        return $this->provisioner()->runSettings();
    }

    /**
     * Creates the salt row exactly as the normal bootstrap does, so a later "nothing changed" check is exact.
     */
    public function preloadSalt(): void
    {
        $this->repository->load();
    }

    /**
     * @param array<string, string> $env
     */
    public function setEnv(array $env): void
    {
        $this->env->values = $env;
    }

    public function value(string $key): ?string
    {
        return $this->store->rows[$key]['value'] ?? null;
    }

    public function has(string $key): bool
    {
        return isset($this->store->rows[$key]);
    }

    /**
     * Pre-stores a plain (unencrypted) row.
     */
    public function seed(string $key, string $value): void
    {
        $this->store->rows[$key] = ['value' => $value, 'encrypted' => false];
    }

    public function writeCalls(): int
    {
        return count(array_filter($this->store->calls, static fn(array $call): bool => $call['op'] === 'write'));
    }
}
