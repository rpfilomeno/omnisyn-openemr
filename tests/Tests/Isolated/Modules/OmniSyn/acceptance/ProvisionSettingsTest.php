<?php

/**
 * Provisioning step 2 (settings from the environment) on fakes: converted values, defaults, never overwriting an
 * admin value, the enabled flag versus the kill switch, validation parity with the settings form, the secret
 * never reaching a log, and exactly one log record per call.
 *
 * Covers plan acceptance criteria 6 to 13 (runSettings() is the narrow seam; run() adds the registry steps).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance;

require_once dirname(__DIR__) . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Web\SettingsValidator;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\InMemorySettingsStore;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ProvisionRig;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ThrowingSettingsStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class ProvisionSettingsTest extends TestCase
{
    /**
     * The three credentials, with any of them or any other variable overridden.
     *
     * @param array<string, string> $override
     * @return array<string, string>
     */
    private static function trio(array $override = []): array
    {
        return $override + [
            'BASE_URL' => ProvisionRig::URL,
            'INTEGRATION_ID' => ProvisionRig::INTEGRATION_ID,
            'INTEGRATION_KEY' => ProvisionRig::KEY,
        ];
    }

    /**
     * @param array<string, string> $env
     */
    private function rig(array $env = []): ProvisionRig
    {
        return new ProvisionRig($this, $env);
    }

    /**
     * @param array<string, string> $env
     */
    private function applied(array $env): ProvisionRig
    {
        $rig = $this->rig($env);
        $rig->runSettings();
        return $rig;
    }

    // ---- 6: converted values --------------------------------------------------------------------------------

    #[Test]
    public function anEmptyStoreReceivesExactlyTheConvertedValues(): void
    {
        $rig = $this->applied(self::trio([
            'BASE_URL' => '  https://omnisyn.example.test/  ',
            'INTEGRATION_ID' => '  synthetic-integration-0001 ',
            'ROLE_MAP' => 'Clerks=CLINIC_CLERK;Physicians=CLINIC_DOCTOR',
            'RESIDENCY_MAP' => 'Singaporean=SC;Permanent Resident=pr',
            'PATIENT_TOKEN_OVERRIDES' => '7=SYN-P01;9=OEMR-ABC',
            'TOSP_CODE_TYPE' => 'CPT4,HCPCS',
            'RESIDENCY_FIELD' => 'nationality',
        ]));

        $this->assertSame('https://omnisyn.example.test', $rig->value('base_url'));
        $this->assertSame('synthetic-integration-0001', $rig->value('integration_id'));
        $this->assertSame('{"Clerks":"CLINIC_CLERK","Physicians":"CLINIC_DOCTOR"}', $rig->value('role_map'));
        $this->assertSame('{"Singaporean":"SC","Permanent Resident":"PR"}', $rig->value('residency_map'));
        $this->assertSame('{"7":"SYN-P01","9":"OEMR-ABC"}', $rig->value('patient_token_overrides'));
        $this->assertSame('CPT4,HCPCS', $rig->value('tosp_code_types'));
        $this->assertSame('nationality', $rig->value('residency_field_id'));
        $this->assertSame('1', $rig->value('enabled'));
    }

    #[Test]
    public function theKeyIsStoredEncryptedAndLoadReturnsThePlaintextAndTheParsedMaps(): void
    {
        $rig = $this->applied(self::trio([
            'ROLE_MAP' => 'Clerks=CLINIC_CLERK',
            'RESIDENCY_MAP' => 'Singaporean=SC',
            'PATIENT_TOKEN_OVERRIDES' => '7=SYN-P01',
        ]));

        $row = $rig->store->rows['integration_key'] ?? null;
        $this->assertNotNull($row, 'integration_key row');
        $this->assertTrue($row['encrypted'], 'is_encrypted flag');
        $this->assertNotSame(ProvisionRig::KEY, $row['value'], 'ciphertext differs from the plaintext');
        $this->assertSame('enc:' . ProvisionRig::KEY, $row['value'], 'written through SettingsRepository (prefix crypto)');

        $settings = $rig->repository->load();
        $this->assertSame(ProvisionRig::KEY, $settings->integrationKey);
        $this->assertSame(ProvisionRig::URL, $settings->baseUrl);
        $this->assertSame(['Clerks' => 'CLINIC_CLERK'], $settings->roleMap);
        $this->assertSame(['Singaporean' => 'SC'], $settings->residencyMap);
        $this->assertSame([7 => 'SYN-P01'], $settings->patientTokenOverrides);
    }

    #[Test]
    public function onlyTheTrailingNewlineIsStrippedFromTheKey(): void
    {
        $rig = $this->applied(self::trio(['INTEGRATION_KEY' => " key with spaces 0001 \n"]));

        $this->assertSame(' key with spaces 0001 ', $rig->repository->load()->integrationKey);
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function roleMapSeparatorsProvider(): iterable
    {
        yield 'newline' => ["Clerks=CLINIC_CLERK\nPhysicians=CLINIC_DOCTOR"];
        yield 'literal backslash n' => ['Clerks=CLINIC_CLERK\nPhysicians=CLINIC_DOCTOR'];
        yield 'semicolon' => ['Clerks=CLINIC_CLERK;Physicians=CLINIC_DOCTOR'];
        yield 'blank entries ignored' => [";Clerks=CLINIC_CLERK;;\n\nPhysicians=CLINIC_DOCTOR;"];
    }

    #[Test]
    #[DataProvider('roleMapSeparatorsProvider')]
    public function listsAreSplitOnNewlineLiteralBackslashNAndSemicolon(string $roleMap): void
    {
        $rig = $this->applied(self::trio(['ROLE_MAP' => $roleMap]));

        $this->assertSame('{"Clerks":"CLINIC_CLERK","Physicians":"CLINIC_DOCTOR"}', $rig->value('role_map'));
    }

    #[Test]
    public function aGroupTitleWithASpaceIsAccepted(): void
    {
        $rig = $this->applied(self::trio(['ROLE_MAP' => 'Front Office=CLINIC_CLERK']));

        $this->assertSame('{"Front Office":"CLINIC_CLERK"}', $rig->value('role_map'));
    }

    // ---- 7: defaults ----------------------------------------------------------------------------------------

    #[Test]
    public function withOneVariableSetTheOptionalSettingsTakeTheirDefaults(): void
    {
        $rig = $this->applied(['BASE_URL' => ProvisionRig::URL]);

        $this->assertSame('CPT4', $rig->value('tosp_code_types'));
        $this->assertSame('citizenship', $rig->value('residency_field_id'));
        $this->assertSame(['Singaporean' => 'SC', 'Permanent Resident' => 'PR'], json_decode((string) $rig->value('residency_map'), true));
        $this->assertSame('{"Singaporean":"SC","Permanent Resident":"PR"}', $rig->value('residency_map'));
    }

    #[Test]
    public function withNoVariableSetNothingIsWrittenAndOneLogLineIsEmitted(): void
    {
        $rig = $this->rig([]);
        $rig->preloadSalt();
        $before = $rig->store->rows;
        $callsBefore = count($rig->store->calls);

        $rig->runSettings();

        $this->assertSame($before, $rig->store->rows, 'omnisyn_settings unchanged, defaults not written either');
        $this->assertCount($callsBefore, $rig->store->calls, 'no write at all');
        $this->assertCount(1, $rig->logger->records);
    }

    #[Test]
    public function blankVariablesCountAsUnset(): void
    {
        $rig = $this->rig(['BASE_URL' => '   ', 'INTEGRATION_ID' => '', 'KILL_SWITCH' => ' ']);
        $rig->preloadSalt();
        $before = $rig->store->rows;

        $rig->runSettings();

        $this->assertSame($before, $rig->store->rows);
    }

    // ---- 8: never overwrite ---------------------------------------------------------------------------------

    /**
     * @return iterable<string, array{string, string, string, string}> setting key, stored value, env case, env value
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function storedValuesProvider(): iterable
    {
        yield 'base_url' => ['base_url', 'https://stored.example.test', 'BASE_URL', 'https://other.example.test'];
        yield 'integration_id' => ['integration_id', 'stored-id', 'INTEGRATION_ID', 'other-id'];
        yield 'role_map' => ['role_map', '{"Physicians":"CLINIC_DOCTOR"}', 'ROLE_MAP', 'Clerks=CLINIC_CLERK'];
        yield 'role_map empty' => ['role_map', '', 'ROLE_MAP', 'Clerks=CLINIC_CLERK'];
        yield 'residency_map' => ['residency_map', '{"Other":"EP"}', 'RESIDENCY_MAP', 'Singaporean=SC'];
        yield 'residency_map empty json' => ['residency_map', '{}', 'RESIDENCY_MAP', 'Singaporean=SC'];
        yield 'patient_token_overrides' => ['patient_token_overrides', '{"5":"SYN-P05"}', 'PATIENT_TOKEN_OVERRIDES', '7=SYN-P07'];
        yield 'patient_token_overrides empty' => ['patient_token_overrides', '', 'PATIENT_TOKEN_OVERRIDES', '7=SYN-P07'];
        yield 'tosp_code_types' => ['tosp_code_types', 'HCPCS', 'TOSP_CODE_TYPE', 'CPT4'];
        yield 'tosp_code_types empty' => ['tosp_code_types', '', 'TOSP_CODE_TYPE', 'CPT4'];
        yield 'residency_field_id' => ['residency_field_id', 'nationality', 'RESIDENCY_FIELD', 'citizenship'];
        yield 'residency_field_id empty' => ['residency_field_id', '', 'RESIDENCY_FIELD', 'citizenship'];
    }

    #[Test]
    #[DataProvider('storedValuesProvider')]
    public function aStoredValueIsNeverOverwritten(string $key, string $stored, string $envCase, string $envValue): void
    {
        $rig = $this->rig([$envCase => $envValue]);
        $rig->preloadSalt();
        $rig->seed($key, $stored);

        $rig->runSettings();

        $this->assertSame($stored, $rig->value($key), $key . ' keeps the admin value');
    }

    #[Test]
    public function aStoredEnabledRowIsNeverOverwritten(): void
    {
        foreach (['0', '1'] as $stored) {
            $rig = $this->rig(self::trio());
            $rig->preloadSalt();
            $rig->seed('enabled', $stored);

            $rig->runSettings();

            $this->assertSame($stored, $rig->value('enabled'));
        }
    }

    #[Test]
    public function aStoredIntegrationKeyIsNeverOverwritten(): void
    {
        $rig = $this->rig(['INTEGRATION_KEY' => ProvisionRig::KEY]);
        $rig->repository->save([], 'stored-key-DO-NOT-USE-0002');

        $rig->runSettings();

        $this->assertSame('stored-key-DO-NOT-USE-0002', $rig->repository->load()->integrationKey);
    }

    #[Test]
    public function anUnreadableStoredKeyIsNotReplaced(): void
    {
        $rig = $this->rig(['INTEGRATION_KEY' => ProvisionRig::KEY]);
        $rig->preloadSalt();
        $rig->store->rows['integration_key'] = ['value' => 'not-decryptable-ciphertext', 'encrypted' => true];

        $rig->runSettings();

        $this->assertSame('not-decryptable-ciphertext', $rig->value('integration_key'), 'presence is judged on the raw row');
    }

    #[Test]
    public function emptyStoredCredentialsAreFilled(): void
    {
        $rig = $this->rig(self::trio());
        $rig->preloadSalt();
        $rig->seed('base_url', '');
        $rig->seed('integration_id', '');
        $rig->store->rows['integration_key'] = ['value' => '', 'encrypted' => true];

        $rig->runSettings();

        $this->assertSame(ProvisionRig::URL, $rig->value('base_url'));
        $this->assertSame(ProvisionRig::INTEGRATION_ID, $rig->value('integration_id'));
        $this->assertSame(ProvisionRig::KEY, $rig->repository->load()->integrationKey);
    }

    #[Test]
    public function aSecondRunWritesNothingAndChangesNothing(): void
    {
        $rig = $this->rig(self::trio(['ROLE_MAP' => 'Clerks=CLINIC_CLERK', 'RESIDENCY_MAP' => 'Singaporean=SC']));
        $rig->runSettings();
        $rows = $rig->store->rows;
        $writes = $rig->writeCalls();

        $rig->runSettings();

        $this->assertSame($rows, $rig->store->rows);
        $this->assertSame($writes, $rig->writeCalls(), 'check before write: no write on the second run');
    }

    // ---- 9: enabled flag versus kill switch -----------------------------------------------------------------

    /**
     * @return iterable<string, array{string, ?string}> kill switch env value, expected enabled row
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function killSwitchProvider(): iterable
    {
        yield 'unset' => ['', '1'];
        yield '1' => ['1', '0'];
        yield 'true' => ['true', '0'];
        yield 'YES' => ['YES', '0'];
        yield 'On' => ['On', '0'];
        yield 'TRUE' => ['TRUE', '0'];
        yield '0' => ['0', '1'];
        yield 'false' => ['false', '1'];
        yield 'no' => ['no', '1'];
        yield 'off' => ['off', '1'];
        yield 'garbage' => ['maybe', '1'];
    }

    #[Test]
    #[DataProvider('killSwitchProvider')]
    public function theEnabledRowFollowsTheKillSwitchOnAnEmptyStore(string $killSwitch, string $expected): void
    {
        $rig = $this->applied(self::trio(['KILL_SWITCH' => $killSwitch]));

        $this->assertSame($expected, $rig->value('enabled'));
    }

    #[Test]
    public function noEnabledRowIsWrittenWithoutTheKey(): void
    {
        $rig = $this->applied(['BASE_URL' => ProvisionRig::URL, 'INTEGRATION_ID' => ProvisionRig::INTEGRATION_ID]);

        $this->assertFalse($rig->has('enabled'));
    }

    #[Test]
    public function aTrioCompletedFromStorageAndEnvEnablesTheCheck(): void
    {
        $rig = $this->rig(['INTEGRATION_KEY' => ProvisionRig::KEY]);
        $rig->preloadSalt();
        $rig->seed('base_url', 'https://stored.example.test');
        $rig->seed('integration_id', 'stored-id');

        $rig->runSettings();

        $this->assertSame('1', $rig->value('enabled'));
    }

    #[Test]
    public function aTruthyKillSwitchAloneWritesTheOffRow(): void
    {
        $rig = $this->applied(['KILL_SWITCH' => '1']);

        $this->assertSame('0', $rig->value('enabled'));
    }

    #[Test]
    public function aStoredOffRowStaysOffAndAStoredOnRowStaysOnWhateverTheKillSwitchSays(): void
    {
        $off = $this->rig(self::trio());
        $off->preloadSalt();
        $off->seed('enabled', '0');
        $off->runSettings();
        $this->assertSame('0', $off->value('enabled'), 'valid trio and no kill switch still leaves 0');

        $on = $this->rig(self::trio(['KILL_SWITCH' => 'true']));
        $on->preloadSalt();
        $on->seed('enabled', '1');
        $on->runSettings();
        $this->assertSame('1', $on->value('enabled'), 'the env never turns a running site off');
    }

    // ---- 10: validation -------------------------------------------------------------------------------------

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function refusedUrlProvider(): iterable
    {
        yield 'plain http' => ['http://example.test'];
        yield 'credentials' => ['https://user:secret@example.test'];
        yield 'query' => ['https://example.test/?a=1'];
        yield 'fragment' => ['https://example.test/#x'];
        yield 'metadata address' => ['https://169.254.169.254'];
        yield 'link-local v6' => ['https://[fe80::1]'];
        yield 'decimal metadata address' => ['https://2852039166'];
        yield 'file scheme' => ['file:///x'];
        yield 'ftp scheme' => ['ftp://example.test'];
    }

    #[Test]
    #[DataProvider('refusedUrlProvider')]
    public function aRefusedBaseUrlIsNotStoredAndTheOtherSettingsStillApply(string $url): void
    {
        $rig = $this->applied(self::trio(['BASE_URL' => $url]));

        $this->assertFalse($rig->has('base_url'), 'refused URL not stored');
        $this->assertSame(ProvisionRig::INTEGRATION_ID, $rig->value('integration_id'));
        $this->assertSame(ProvisionRig::KEY, $rig->repository->load()->integrationKey);
        $this->assertFalse($rig->has('enabled'), 'the trio is incomplete, so enabled is not written');
    }

    /**
     * @return iterable<string, array{string, string, string}> env case, bad value, setting key that must stay absent
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function refusedValuesProvider(): iterable
    {
        yield 'unknown ACL group' => ['ROLE_MAP', 'No Such Group=CLINIC_CLERK', 'role_map'];
        yield 'role not allowed' => ['ROLE_MAP', 'Clerks=SUPER_ADMIN', 'role_map'];
        yield 'one bad entry spoils the setting' => ['ROLE_MAP', 'Clerks=CLINIC_CLERK;Physicians=ADMIN', 'role_map'];
        yield 'residency code' => ['RESIDENCY_MAP', 'Singaporean=XX', 'residency_map'];
        yield 'residency no equals' => ['RESIDENCY_MAP', 'Singaporean', 'residency_map'];
        yield 'residency one bad entry' => ['RESIDENCY_MAP', 'Singaporean=SC;Other=ZZ', 'residency_map'];
        yield 'override bad token' => ['PATIENT_TOKEN_OVERRIDES', '7=NOT-A-TOKEN', 'patient_token_overrides'];
        yield 'override bad pid' => ['PATIENT_TOKEN_OVERRIDES', 'abc=SYN-P01', 'patient_token_overrides'];
        yield 'tosp punctuation' => ['TOSP_CODE_TYPE', 'CPT4!', 'tosp_code_types'];
        yield 'tosp dash' => ['TOSP_CODE_TYPE', 'CPT4-X', 'tosp_code_types'];
        yield 'residency field punctuation' => ['RESIDENCY_FIELD', 'bad field!', 'residency_field_id'];
    }

    #[Test]
    #[DataProvider('refusedValuesProvider')]
    public function aRefusedValueIsSkippedAndTheRestApply(string $envCase, string $value, string $settingKey): void
    {
        $rig = $this->applied(self::trio([$envCase => $value]));

        $this->assertFalse($rig->has($settingKey), $settingKey . ' must not be stored');
        $this->assertSame(ProvisionRig::URL, $rig->value('base_url'));
        $this->assertSame(ProvisionRig::INTEGRATION_ID, $rig->value('integration_id'));
        $this->assertSame(ProvisionRig::KEY, $rig->repository->load()->integrationKey);
    }

    // ---- 11: parity with the settings form ------------------------------------------------------------------

    /**
     * @param array<string, mixed> $override
     */
    private function formAccepts(array $override): bool
    {
        $fields = $override + [
            'enabled' => '0',
            'base_url' => '',
            'integration_id' => '',
            'integration_key' => '',
            'timeout_ms' => '3000',
            'circuit_failure_threshold' => '5',
            'circuit_cooldown_seconds' => '60',
            'backoff_cap_seconds' => '900',
            'tosp_code_types' => '',
            'residency_field_id' => '',
            'residency_map' => '',
            'patient_token_overrides' => '',
            'role_map' => [],
        ];
        $input = (new SettingsValidator(ProvisionRig::GROUPS, true))->parse(Request::create('/settings.php', 'POST', $fields));
        return $input->errors === [];
    }

    /**
     * @return iterable<string, array{string, string, string, bool}> env case, text, setting key, accepted by the form
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function parityProvider(): iterable
    {
        foreach ([
            'https://omnisyn.example.test' => true,
            'https://omnisyn.example.test/api/' => true,
            'http://localhost:8080' => true,
            'http://127.0.0.1' => true,
            'http://example.test' => false,
            'https://u:p@example.test' => false,
            'https://example.test/?q=1' => false,
            'https://example.test/#f' => false,
            'https://169.254.169.254' => false,
            'https://0xa9fea9fe' => false,
            'https://[fe80::1]' => false,
            'https://[::ffff:169.254.169.254]' => false,
            'file:///x' => false,
            'ftp://example.test' => false,
            'https://exa mple.test' => false,
        ] as $url => $accepted) {
            yield 'url ' . $url => ['BASE_URL', $url, 'base_url', $accepted];
        }
        foreach ([
            'Singaporean=SC' => true,
            'Permanent Resident=pr' => true,
            'A=SC;B=EP;C=MDW' => true,
            'Singaporean=XX' => false,
            'Singaporean' => false,
            '=SC' => false,
        ] as $text => $accepted) {
            yield 'residency ' . $text => ['RESIDENCY_MAP', $text, 'residency_map', $accepted];
        }
        foreach ([
            '7=SYN-P01' => true,
            '12=OEMR-AB' => true,
            '7=SYN-P01;8=OEMR-ZZZ' => true,
            '7=BAD' => false,
            'x=SYN-P01' => false,
            '7=SYN-' => false,
        ] as $text => $accepted) {
            yield 'override ' . $text => ['PATIENT_TOKEN_OVERRIDES', $text, 'patient_token_overrides', $accepted];
        }
        foreach ([
            'CPT4' => true,
            'CPT4,HCPCS' => true,
            'CPT4, HCPCS' => true,
            'CPT4!' => false,
            'CPT4;X' => false,
            'CPT4.X' => false,
        ] as $text => $accepted) {
            yield 'tosp ' . $text => ['TOSP_CODE_TYPE', $text, 'tosp_code_types', $accepted];
        }
        foreach (['citizenship' => true, 'field_2' => true, 'bad field' => false, 'a-b' => false, 'x.y' => false] as $text => $accepted) {
            yield 'field ' . $text => ['RESIDENCY_FIELD', $text, 'residency_field_id', $accepted];
        }
    }

    #[Test]
    #[DataProvider('parityProvider')]
    public function theEnvironmentAndTheSettingsFormGiveTheSameVerdict(string $envCase, string $text, string $settingKey, bool $expected): void
    {
        $rig = $this->applied(self::trio([$envCase => $text]));
        if ($envCase === 'BASE_URL' && !$expected) {
            // trio() sets a valid id and key; only the URL differs
            $this->assertFalse($rig->has('base_url'));
        }
        $envAccepts = $rig->has($settingKey) && $rig->value($settingKey) !== '';

        $formField = match ($envCase) {
            'BASE_URL' => 'base_url',
            'RESIDENCY_MAP' => 'residency_map',
            'PATIENT_TOKEN_OVERRIDES' => 'patient_token_overrides',
            'TOSP_CODE_TYPE' => 'tosp_code_types',
            'RESIDENCY_FIELD' => 'residency_field_id',
            default => self::fail('unexpected env case ' . $envCase),
        };
        $formAccepts = $this->formAccepts([$formField => str_replace(';', "\n", $text)]);

        $this->assertSame($expected, $formAccepts, 'the settings form verdict for ' . $text);
        $this->assertSame($formAccepts, $envAccepts, 'the environment verdict must equal the form verdict for ' . $text);
    }

    /**
     * @return iterable<string, array{string, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function roleParityProvider(): iterable
    {
        yield 'clerk' => ['Clerks=CLINIC_CLERK', true];
        yield 'doctor' => ['Physicians=CLINIC_DOCTOR', true];
        yield 'unknown group' => ['Nobody=CLINIC_CLERK', false];
        yield 'unknown role' => ['Clerks=ADMIN', false];
    }

    #[Test]
    #[DataProvider('roleParityProvider')]
    public function theRoleMapVerdictEqualsTheFormVerdict(string $text, bool $expected): void
    {
        $rig = $this->applied(self::trio(['ROLE_MAP' => $text]));
        [$group, $role] = explode('=', $text, 2);

        $this->assertSame($expected, $this->formAccepts(['role_map' => [$group => $role]]));
        $this->assertSame($expected, $rig->has('role_map') && $rig->value('role_map') !== '{}');
    }

    // ---- 12 and 13: secrets in logs, exactly one record -----------------------------------------------------

    /**
     * @return list<array{level: string, message: string, context: array<mixed>}>
     */
    private static function records(ProvisionRig $rig): array
    {
        return $rig->logger->records;
    }

    private static function recordCount(ProvisionRig $rig): int
    {
        return count(self::records($rig));
    }

    /**
     * @param array<mixed> $context
     */
    private function assertNoThrowable(array $context, string $where): void
    {
        foreach ($context as $value) {
            $this->assertNotInstanceOf(\Throwable::class, $value, $where . ': a Throwable object in a log context');
            if (is_array($value)) {
                $this->assertNoThrowable($value, $where);
            }
        }
    }

    #[Test]
    public function theKeyNeverReachesALogOnSuccessInvalidUrlOrAForcedDatabaseFailure(): void
    {
        $scenarios = [
            'success' => $this->rig(self::trio()),
            'invalid url' => $this->rig(self::trio(['BASE_URL' => 'http://example.test'])),
            'forced failure' => new ProvisionRig($this, self::trio(), static fn(InMemorySettingsStore $inner): ThrowingSettingsStore => new ThrowingSettingsStore($inner)),
        ];
        foreach ($scenarios as $name => $rig) {
            $rig->runSettings();

            $this->assertCount(1, $rig->logger->records, $name . ': one record');
            $this->assertStringNotContainsString(ProvisionRig::KEY, $rig->logger->dump(), $name . ': the key is in a log');
            foreach ($rig->logger->records as $record) {
                $this->assertNoThrowable($record['context'], $name);
            }
        }
    }

    #[Test]
    public function aForcedFailureIsLoggedAsAWarningWithTheExceptionClassNameOnly(): void
    {
        $rig = new ProvisionRig($this, self::trio(), static fn(InMemorySettingsStore $inner): ThrowingSettingsStore => new ThrowingSettingsStore($inner));

        $rig->runSettings();

        $this->assertCount(1, $rig->logger->records);
        $this->assertSame('warning', $rig->logger->records[0]['level']);
        $this->assertStringContainsString('SqlQueryException', $rig->logger->dump());
        $this->assertStringNotContainsString('forced failure', $rig->logger->dump(), 'the exception message is not logged');
    }

    #[Test]
    public function aSuccessfulRunIsLoggedOnceAtInfoWithNamesOnlyNeverValues(): void
    {
        $rig = $this->rig(self::trio(['ROLE_MAP' => 'Clerks=CLINIC_CLERK']));

        $rig->runSettings();

        $this->assertCount(1, $rig->logger->records);
        $this->assertSame('info', $rig->logger->records[0]['level']);
        $dump = strtolower($rig->logger->dump());
        $this->assertStringContainsString('base_url', $dump, 'setting names are listed');
        $this->assertStringContainsString('integration_key', $dump);
        foreach ([ProvisionRig::URL, 'omnisyn.example.test', ProvisionRig::INTEGRATION_ID, ProvisionRig::KEY, 'CLINIC_CLERK'] as $value) {
            $this->assertStringNotContainsString(strtolower($value), $dump, 'a value in the log: ' . $value);
        }
    }

    #[Test]
    public function everyCallEmitsExactlyOneRecordIncludingTheAllAlreadyPresentRun(): void
    {
        $rig = $this->rig(self::trio());

        $rig->runSettings();
        $this->assertCount(1, $rig->logger->records, 'first run');
        $rig->runSettings();
        $this->assertSame(2, self::recordCount($rig), 'second run adds exactly one more');
        $rig->runSettings();
        $this->assertSame(3, self::recordCount($rig), 'third run adds exactly one more');

        $empty = $this->rig([]);
        $empty->runSettings();
        $this->assertCount(1, $empty->logger->records, 'no env: one line');
    }

    #[Test]
    public function aRefusedValueIsNamedInTheRecordButItsValueIsNot(): void
    {
        $rig = $this->rig(self::trio(['BASE_URL' => 'https://169.254.169.254']));

        $rig->runSettings();

        $dump = strtolower($rig->logger->dump());
        $this->assertStringContainsString('base_url', $dump, 'the skipped setting is named');
        $this->assertStringNotContainsString('169.254', $dump);
    }
}
