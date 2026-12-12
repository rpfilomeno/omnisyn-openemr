<?php

/**
 * SettingsRepository over QueryUtilsSettingsStore with the real CryptoGen and omnisyn_settings.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\OmniSyn;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Crypto\CryptoInterface;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Modules\OmniSyn\Settings\Defaults;
use OpenEMR\Modules\OmniSyn\Settings\QueryUtilsSettingsStore;
use OpenEMR\Modules\OmniSyn\Settings\SettingsRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

#[Group('omnisyn')]
#[Group('omnisyn-db')]
final class SettingsPersistenceTest extends OmniSynDbTestCase
{
    private const PLAIN_KEY = 'test-integration-key-0123456789';

    /** @var list<array<string, mixed>> */
    private array $backup = [];

    private CryptoInterface $crypto;

    private bool $previousEncryptionFlag = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->backup = self::backupTable('omnisyn_settings');
        QueryUtils::sqlStatementThrowException('DELETE FROM omnisyn_settings');
        // Encryption forced on, so the tests do not depend on the site's database_encryption flag.
        $bag = OEGlobalsBag::getInstance();
        $this->previousEncryptionFlag = $bag->getBoolean('database_encryption');
        $bag->set('database_encryption', true);
        ServiceContainer::reset();
        $this->crypto = ServiceContainer::getCrypto();
    }

    protected function tearDown(): void
    {
        self::restoreTable('omnisyn_settings', $this->backup);
        OEGlobalsBag::getInstance()->set('database_encryption', $this->previousEncryptionFlag);
        ServiceContainer::reset();
        parent::tearDown();
    }

    private function repository(): SettingsRepository
    {
        return new SettingsRepository($this->crypto, 'default', new QueryUtilsSettingsStore());
    }

    /**
     * @return array{value: string, encrypted: int}
     */
    private function rawRow(string $key): array
    {
        $rows = QueryUtils::fetchRecords(
            'SELECT setting_value, is_encrypted FROM omnisyn_settings WHERE setting_key = ?',
            [$key]
        );
        $this->assertCount(1, $rows, 'row ' . $key);
        $value = $rows[0]['setting_value'];
        $this->assertIsString($value);
        return ['value' => $value, 'encrypted' => self::asInt($rows[0]['is_encrypted'])];
    }

    private function rowExists(string $key): bool
    {
        return self::asInt(QueryUtils::fetchSingleValue(
            'SELECT COUNT(*) AS n FROM omnisyn_settings WHERE setting_key = ?',
            'n',
            [$key]
        )) > 0;
    }

    private function corruptCiphertext(): string
    {
        // A valid version prefix over bytes that were never produced by the key: it cannot decrypt.
        return '007' . base64_encode(str_repeat('corrupt-bytes-', 8));
    }

    #[Test]
    public function theIntegrationKeyIsStoredEncryptedAndDecryptsBack(): void
    {
        $this->repository()->save(['base_url' => 'https://omnisyn.example'], self::PLAIN_KEY);

        $row = $this->rawRow(SettingsRepository::KEY_INTEGRATION_KEY);
        $this->assertSame(1, $row['encrypted']);
        $this->assertNotSame(self::PLAIN_KEY, $row['value']);
        $this->assertStringNotContainsString(self::PLAIN_KEY, $row['value']);
        $this->assertTrue($this->crypto->cryptCheckStandard($row['value']), 'carries an encryption version prefix');
        $this->assertSame(self::PLAIN_KEY, $this->crypto->decryptFromDatabase($row['value']));
        $this->assertSame(self::PLAIN_KEY, $this->repository()->load()->integrationKey);
    }

    #[Test]
    public function otherSettingsAreStoredAsPlainText(): void
    {
        $this->repository()->save(['base_url' => 'https://omnisyn.example', 'integration_id' => 'int-77'], self::PLAIN_KEY);

        $this->assertSame(['value' => 'https://omnisyn.example', 'encrypted' => 0], $this->rawRow('base_url'));
        $this->assertSame(['value' => 'int-77', 'encrypted' => 0], $this->rawRow('integration_id'));
    }

    #[Test]
    public function theSaltIsCreatedOnceEncryptedAndStableAcrossLoadsAndInstances(): void
    {
        $this->assertFalse($this->rowExists(SettingsRepository::KEY_SALT));

        $first = $this->repository()->load();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $first->salt);
        $row = $this->rawRow(SettingsRepository::KEY_SALT);
        $this->assertSame(1, $row['encrypted']);
        $this->assertNotSame($first->salt, $row['value']);
        $this->assertStringNotContainsString($first->salt, $row['value']);
        $this->assertSame($first->salt, $this->crypto->decryptFromDatabase($row['value']));

        $second = $this->repository()->load();
        $third = new SettingsRepository($this->crypto, 'default', new QueryUtilsSettingsStore());
        $this->assertSame($first->salt, $second->salt);
        $this->assertSame($first->salt, $third->load()->salt);
        $this->assertSame($row, $this->rawRow(SettingsRepository::KEY_SALT), 'the stored salt row is untouched');
        $this->assertSame(1, self::asInt(QueryUtils::fetchSingleValue(
            'SELECT COUNT(*) AS n FROM omnisyn_settings WHERE setting_key = ?',
            'n',
            [SettingsRepository::KEY_SALT]
        )));
    }

    #[Test]
    public function savingNeverWritesTheSaltEvenWhenItIsHandedIn(): void
    {
        $salt = $this->repository()->load()->salt;
        $before = $this->rawRow(SettingsRepository::KEY_SALT);

        $this->repository()->save([SettingsRepository::KEY_SALT => 'attacker-chosen', SettingsRepository::KEY_INTEGRATION_KEY => 'sneaky'], null);

        $this->assertSame($before, $this->rawRow(SettingsRepository::KEY_SALT));
        $this->assertSame($salt, $this->repository()->load()->salt);
        $this->assertFalse($this->rowExists(SettingsRepository::KEY_INTEGRATION_KEY), 'the key only arrives through its own argument');
    }

    #[Test]
    public function anExistingSaltThatCannotBeDecryptedIsNeverOverwritten(): void
    {
        $corrupt = $this->corruptCiphertext();
        (new QueryUtilsSettingsStore())->write(SettingsRepository::KEY_SALT, $corrupt, true);
        (new QueryUtilsSettingsStore())->write(SettingsRepository::KEY_ENABLED, '1', false);

        $settings = $this->repository()->load();

        $this->assertSame('', $settings->salt);
        $this->assertFalse($settings->enabled, 'without a readable salt the module reports itself off');
        $this->assertSame(['value' => $corrupt, 'encrypted' => 1], $this->rawRow(SettingsRepository::KEY_SALT));
        $this->repository()->load();
        $this->assertSame(['value' => $corrupt, 'encrypted' => 1], $this->rawRow(SettingsRepository::KEY_SALT), 'not on a later load either');
    }

    #[Test]
    public function anExistingSaltRowThatReadsEmptyIsNeverReplaced(): void
    {
        (new QueryUtilsSettingsStore())->write(SettingsRepository::KEY_SALT, '', true);

        $settings = $this->repository()->load();

        $this->assertSame('', $settings->salt);
        $this->assertSame(['value' => '', 'encrypted' => 1], $this->rawRow(SettingsRepository::KEY_SALT));
    }

    #[Test]
    public function aBlankOrMissingKeyOnSaveKeepsTheStoredOne(): void
    {
        $this->repository()->save(['base_url' => 'https://one.example'], self::PLAIN_KEY);
        $stored = $this->rawRow(SettingsRepository::KEY_INTEGRATION_KEY);

        $this->repository()->save(['base_url' => 'https://two.example'], '');
        $this->repository()->save(['base_url' => 'https://three.example'], null);

        $this->assertSame($stored, $this->rawRow(SettingsRepository::KEY_INTEGRATION_KEY), 'the key row is byte-for-byte unchanged');
        $this->assertTrue($this->repository()->hasIntegrationKey());
        $loaded = $this->repository()->load();
        $this->assertSame(self::PLAIN_KEY, $loaded->integrationKey);
        $this->assertSame('https://three.example', $loaded->baseUrl);
    }

    #[Test]
    public function aNewKeyReplacesTheOldOne(): void
    {
        $this->repository()->save([], self::PLAIN_KEY);
        $this->repository()->save([], 'a-different-key');

        $this->assertSame('a-different-key', $this->repository()->load()->integrationKey);
        $this->assertSame(1, self::asInt(QueryUtils::fetchSingleValue(
            'SELECT COUNT(*) AS n FROM omnisyn_settings WHERE setting_key = ?',
            'n',
            [SettingsRepository::KEY_INTEGRATION_KEY]
        )));
    }

    #[Test]
    public function hasIntegrationKeyIsFalseUntilOneIsSaved(): void
    {
        $this->assertFalse($this->repository()->hasIntegrationKey());
        $this->repository()->save([], self::PLAIN_KEY);
        $this->assertTrue($this->repository()->hasIntegrationKey());
    }

    #[Test]
    public function everySettingSurvivesASecondRepositoryInstance(): void
    {
        $this->repository()->save([
            SettingsRepository::KEY_ENABLED => '1',
            SettingsRepository::KEY_BASE_URL => 'https://omnisyn.example/api',
            SettingsRepository::KEY_INTEGRATION_ID => 'clinic-9',
            SettingsRepository::KEY_TIMEOUT_MS => '2500',
            SettingsRepository::KEY_FAILURES => '7',
            SettingsRepository::KEY_COOLDOWN => '45',
            SettingsRepository::KEY_BACKOFF_CAP => '600',
            SettingsRepository::KEY_ROLE_MAP => '{"Front Office":"CLINIC_CLERK","Physicians":"CLINIC_DOCTOR"}',
            SettingsRepository::KEY_TOSP => 'TOSP, MOH ,,',
            SettingsRepository::KEY_RESIDENCY_FIELD => 'userlist1',
            SettingsRepository::KEY_RESIDENCY_MAP => '{"citizen":"SC","pr":"PR"}',
            SettingsRepository::KEY_TOKEN_OVERRIDES => '{"12":"SYN-P12"}',
        ], self::PLAIN_KEY);

        $settings = $this->repository()->load();

        $this->assertTrue($settings->enabled);
        $this->assertSame('https://omnisyn.example/api', $settings->baseUrl);
        $this->assertSame('clinic-9', $settings->integrationId);
        $this->assertSame(self::PLAIN_KEY, $settings->integrationKey);
        $this->assertSame(2500, $settings->timeoutMs);
        $this->assertSame(7, $settings->circuitFailureThreshold);
        $this->assertSame(45, $settings->circuitCooldownSeconds);
        $this->assertSame(600, $settings->backoffCapSeconds);
        $this->assertSame(['Front Office' => 'CLINIC_CLERK', 'Physicians' => 'CLINIC_DOCTOR'], $settings->roleMap);
        $this->assertSame(['TOSP', 'MOH'], $settings->tospCodeTypes);
        $this->assertSame('userlist1', $settings->residencyFieldId);
        $this->assertSame(['citizen' => 'SC', 'pr' => 'PR'], $settings->residencyMap);
        $this->assertSame([12 => 'SYN-P12'], $settings->patientTokenOverrides);
        $this->assertSame('default', $settings->siteId);
        $this->assertTrue($settings->hasCredentials());
    }

    #[Test]
    public function missingOrInvalidNumbersFallBackToTheDefaults(): void
    {
        $this->repository()->save([
            SettingsRepository::KEY_TIMEOUT_MS => 'soon',
            SettingsRepository::KEY_FAILURES => '0',
            SettingsRepository::KEY_COOLDOWN => '-5',
        ], null);

        $settings = $this->repository()->load();

        $this->assertSame(Defaults::TIMEOUT_MS, $settings->timeoutMs);
        $this->assertSame(Defaults::CIRCUIT_FAILURE_THRESHOLD, $settings->circuitFailureThreshold);
        $this->assertSame(Defaults::CIRCUIT_COOLDOWN_SECONDS, $settings->circuitCooldownSeconds);
        $this->assertSame(Defaults::BACKOFF_CAP_SECONDS, $settings->backoffCapSeconds);
        $this->assertFalse($settings->enabled);
        $this->assertNull($settings->residencyFieldId);
        $this->assertFalse($settings->hasCredentials());
    }

    #[Test]
    public function theStoreWriteOverwritesInsertIfAbsentDoesNot(): void
    {
        $store = new QueryUtilsSettingsStore();

        $this->assertFalse($store->exists('omnisyn-test-k'));
        $store->insertIfAbsent('omnisyn-test-k', 'first', false);
        $store->insertIfAbsent('omnisyn-test-k', 'second', true);
        $this->assertTrue($store->exists('omnisyn-test-k'));
        $this->assertSame(['value' => 'first', 'encrypted' => 0], $this->rawRow('omnisyn-test-k'));

        $store->write('omnisyn-test-k', 'third', true);
        $this->assertSame(['value' => 'third', 'encrypted' => 1], $this->rawRow('omnisyn-test-k'));

        $this->assertSame([['key' => 'omnisyn-test-k', 'value' => 'third', 'encrypted' => true]], $store->readAll());
    }
}
