<?php

/**
 * SettingsRepository over a fake store and a visibly transforming crypto: secrets are encrypted at rest, the salt is never overwritten, failures are logged without values.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Settings\SettingsRepository;
use OpenEMR\Modules\OmniSyn\Web\SettingsController;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeAccessGate;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\InMemoryOutboxRepository;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\InMemorySettingsStore;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\PrefixCrypto;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\SpyLogger;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\StubTwig;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

#[Group('isolated')]
#[Group('omnisyn')]
final class SettingsRepositoryTest extends TestCase
{
    private const PLAIN_KEY = 'plain-fake-integration-key-0001';

    private InMemorySettingsStore $store;
    private PrefixCrypto $crypto;
    private SpyLogger $logger;

    protected function setUp(): void
    {
        $this->store = new InMemorySettingsStore();
        $this->crypto = new PrefixCrypto();
        $this->logger = new SpyLogger();
    }

    private function repo(): SettingsRepository
    {
        return new SettingsRepository($this->crypto, 'default', $this->store, $this->logger);
    }

    /**
     * @return array{key: string, value: string, encrypted: bool}|null the row as the store reports it
     */
    private function storedRow(string $key): ?array
    {
        foreach ($this->store->readAll() as $row) {
            if ($row['key'] === $key) {
                return $row;
            }
        }
        return null;
    }

    /**
     * @return list<array{op: string, key: string, value: string, encrypted: bool}>
     */
    private function callsFor(string $key): array
    {
        return array_values(array_filter($this->store->calls, static fn (array $c): bool => $c['key'] === $key));
    }

    #[Test]
    public function savingTheIntegrationKeyStoresCiphertextWithTheEncryptedFlagAndNeverThePlaintext(): void
    {
        $this->repo()->save(['base_url' => 'https://omnisyn.example.test'], self::PLAIN_KEY);

        $calls = $this->callsFor('integration_key');
        $this->assertCount(1, $calls);
        $this->assertSame('enc:' . self::PLAIN_KEY, $calls[0]['value']);
        $this->assertTrue($calls[0]['encrypted']);
        foreach ($this->store->calls as $call) {
            if ($call['key'] === 'integration_key') {
                continue;
            }
            $this->assertStringNotContainsString(self::PLAIN_KEY, $call['value']);
        }
        $this->assertSame(self::PLAIN_KEY, $this->repo()->load()->integrationKey, 'load() decrypts it again');
    }

    #[Test]
    public function nonSecretKeysAreWrittenPlainWithTheEncryptedFlagOff(): void
    {
        $this->repo()->save(['base_url' => 'https://omnisyn.example.test', 'timeout_ms' => '2500', 'enabled' => '1'], null);

        $this->assertSame(
            [
                ['op' => 'write', 'key' => 'base_url', 'value' => 'https://omnisyn.example.test', 'encrypted' => false],
                ['op' => 'write', 'key' => 'timeout_ms', 'value' => '2500', 'encrypted' => false],
                ['op' => 'write', 'key' => 'enabled', 'value' => '1', 'encrypted' => false],
            ],
            $this->store->calls
        );
        $this->assertSame([], $this->crypto->encrypted, 'nothing was encrypted for plain keys');
    }

    #[Test]
    public function aSecretKeyPassedInTheValuesArrayIsNeverWritten(): void
    {
        $this->repo()->save(['integration_key' => 'smuggled', 'salt' => 'smuggled-salt'], null);

        $this->assertSame([], $this->store->calls);
    }

    #[Test]
    public function aBlankOrNullKeyOnSaveKeepsTheStoredOne(): void
    {
        $repo = $this->repo();
        $repo->save([], self::PLAIN_KEY);
        $repo->save(['base_url' => 'https://other.example.test'], '');
        $repo->save(['base_url' => 'https://third.example.test'], null);

        $this->assertCount(1, $this->callsFor('integration_key'));
        $this->assertSame('enc:' . self::PLAIN_KEY, $this->store->rows['integration_key']['value']);
        $this->assertTrue($repo->hasIntegrationKey());
    }

    #[Test]
    public function hasIntegrationKeyIsFalseWhenNoneIsStoredOrItCannotBeDecrypted(): void
    {
        $this->assertFalse($this->repo()->hasIntegrationKey());

        $this->store->rows['integration_key'] = ['value' => 'garbage', 'encrypted' => true];
        $this->assertFalse($this->repo()->hasIntegrationKey());
    }

    #[Test]
    public function theSaltIsGeneratedEncryptedAndInsertedOnlyWhenItsRowIsAbsent(): void
    {
        $settings = $this->repo()->load();

        $inserts = $this->callsFor('salt');
        $this->assertCount(1, $inserts);
        $this->assertSame('insertIfAbsent', $inserts[0]['op']);
        $this->assertTrue($inserts[0]['encrypted']);
        $this->assertStringStartsWith('enc:', $inserts[0]['value']);
        $plainSalt = substr($inserts[0]['value'], 4);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $plainSalt);
        $this->assertSame($plainSalt, $settings->salt, 'load() returns the decrypted salt');
        $this->assertNotSame($inserts[0]['value'], $settings->salt);
        $this->assertSame([$plainSalt], $this->crypto->encrypted);
    }

    #[Test]
    public function aSecondLoadReusesTheSaltAndWritesNothingMore(): void
    {
        $first = $this->repo()->load();
        $callsAfterFirst = $this->store->calls;
        $second = $this->repo()->load();

        $this->assertSame($first->salt, $second->salt);
        $this->assertSame($callsAfterFirst, $this->store->calls);
    }

    #[Test]
    public function aRacingFirstLoaderKeepsTheFirstWritersSaltAndBothConverge(): void
    {
        $winner = 'enc:' . str_repeat('ab', 32);
        $this->store->beforeInsert = function () use ($winner): void {
            $this->store->rows['salt'] = ['value' => $winner, 'encrypted' => true];
        };

        $loaded = $this->repo()->load();

        $this->assertSame(str_repeat('ab', 32), $loaded->salt, 'the loser re-reads the winner salt');
        $this->assertSame($winner, $this->store->rows['salt']['value']);
        $this->assertSame($loaded->salt, $this->repo()->load()->salt);
    }

    #[Test]
    public function anExistingUndecryptableSaltIsNeverOverwrittenAndTheModuleReportsOff(): void
    {
        $this->store->rows['salt'] = ['value' => 'not-ours-ciphertext', 'encrypted' => true];
        $this->store->rows['enabled'] = ['value' => '1', 'encrypted' => false];
        $saltBefore = $this->storedRow('salt');

        $settings = $this->repo()->load();

        $this->assertFalse($settings->enabled);
        $this->assertSame('', $settings->salt);
        $this->assertSame($saltBefore, $this->storedRow('salt'));
        $this->assertSame('not-ours-ciphertext', $this->storedRow('salt')['value'] ?? null);
        $this->assertSame([], $this->callsFor('salt'), 'no write or insert touched the salt');
    }

    #[Test]
    public function anExistingEmptySaltRowIsNotReplacedEither(): void
    {
        $this->store->rows['salt'] = ['value' => '', 'encrypted' => true];
        $this->store->rows['enabled'] = ['value' => '1', 'encrypted' => false];

        $settings = $this->repo()->load();

        $this->assertFalse($settings->enabled);
        $this->assertSame([], $this->callsFor('salt'));
    }

    #[Test]
    public function aReadableSaltAndTheEnabledRowTurnTheModuleOn(): void
    {
        $this->store->rows['salt'] = ['value' => 'enc:abc', 'encrypted' => true];
        $this->store->rows['enabled'] = ['value' => '1', 'encrypted' => false];

        $settings = $this->repo()->load();

        $this->assertTrue($settings->enabled);
        $this->assertSame('abc', $settings->salt);
    }

    #[Test]
    public function aDecryptFailureIsLoggedWithOnlyTheSettingKeyAndTheExceptionNeverTheValues(): void
    {
        $this->store->rows['salt'] = ['value' => 'enc:good-salt-value', 'encrypted' => true];
        $this->store->rows['integration_key'] = ['value' => 'broken-ciphertext-xyz', 'encrypted' => true];

        $settings = $this->repo()->load();

        $this->assertSame('', $settings->integrationKey, 'unreadable secret reads as unset');
        $this->assertCount(1, $this->logger->records);
        $record = $this->logger->records[0];
        $this->assertSame('error', $record['level']);
        $this->assertSame(['setting_key', 'exception'], array_keys($record['context']));
        $this->assertSame('integration_key', $record['context']['setting_key']);
        $this->assertInstanceOf(\OpenEMR\Common\Crypto\CryptoGenException::class, $record['context']['exception']);
        $dump = $this->logger->dump();
        $this->assertStringNotContainsString('broken-ciphertext-xyz', $record['message']);
        $this->assertStringNotContainsString('good-salt-value', $dump);
    }

    #[Test]
    public function thePlaintextKeyNeverReachesTheStoreOrTheSettingsPage(): void
    {
        $repo = $this->repo();
        $repo->save(['base_url' => 'https://omnisyn.example.test', 'integration_id' => 'unit-id'], self::PLAIN_KEY);
        $salt = $repo->load()->salt;

        foreach ($this->store->calls as $call) {
            if ($call['key'] !== 'integration_key') {
                $this->assertStringNotContainsString(self::PLAIN_KEY, $call['value'], $call['key']);
            }
        }

        $gate = new FakeAccessGate();
        $controller = new SettingsController(
            $gate,
            $repo,
            new InMemoryOutboxRepository(),
            StubTwig::create(),
            static fn (): array => ['Clerks'],
            'asset-v1',
        );
        $html = (string) $controller->handle(Request::create('/settings.php', 'GET'))->getContent();

        $this->assertStringNotContainsString(self::PLAIN_KEY, $html);
        $this->assertStringNotContainsString('enc:' . self::PLAIN_KEY, $html);
        $this->assertStringNotContainsString($salt, $html);
        $this->assertStringContainsString('A key is set. Leave blank to keep it.', $html);
    }

    #[Test]
    public function defaultsApplyForMissingOrInvalidNumericRows(): void
    {
        $this->store->rows['timeout_ms'] = ['value' => '-5', 'encrypted' => false];
        $this->store->rows['circuit_cooldown_seconds'] = ['value' => 'abc', 'encrypted' => false];
        $this->store->rows['backoff_cap_seconds'] = ['value' => '120', 'encrypted' => false];

        $settings = $this->repo()->load();

        $this->assertSame(3000, $settings->timeoutMs);
        $this->assertSame(60, $settings->circuitCooldownSeconds);
        $this->assertSame(120, $settings->backoffCapSeconds);
        $this->assertSame(5, $settings->circuitFailureThreshold);
        $this->assertSame('default', $settings->siteId);
    }
}
