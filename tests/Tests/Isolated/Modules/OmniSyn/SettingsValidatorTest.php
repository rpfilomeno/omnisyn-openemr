<?php

/**
 * SettingsValidator: URL, number, role and format rules, key handling and the incomplete-setup rule.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Web\SettingsInput;
use OpenEMR\Modules\OmniSyn\Web\SettingsValidator;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Wire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

#[Group('isolated')]
#[Group('omnisyn')]
final class SettingsValidatorTest extends TestCase
{
    /**
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    private static function fields(array $override = []): array
    {
        return $override + [
            'enabled' => '1',
            'base_url' => 'https://omnisyn.example.test',
            'integration_id' => 'unit-test-integration',
            'integration_key' => '',
            'timeout_ms' => '3000',
            'circuit_failure_threshold' => '5',
            'circuit_cooldown_seconds' => '60',
            'backoff_cap_seconds' => '900',
            'tosp_code_types' => 'TOSP, TOSP2',
            'residency_field_id' => 'residency',
            'residency_map' => '',
            'patient_token_overrides' => '',
            'role_map' => [],
        ];
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function parse(array $fields, bool $keyStored = true): SettingsInput
    {
        return (new SettingsValidator(['Clerks', 'Physicians'], $keyStored))->parse(Request::create('/settings.php', 'POST', $fields));
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function acceptedUrlProvider(): iterable
    {
        yield 'https' => ['https://omnisyn.example.test'];
        yield 'https with port and path' => ['https://omnisyn.example.test:8443/api'];
        yield 'https with a deep path' => ['https://omnisyn.example.test/integrations/omnisyn/v1'];
        yield 'http loopback with a path' => ['http://localhost:8080/api'];
        yield 'http localhost' => ['http://localhost:8080'];
        yield 'http loopback' => ['http://127.0.0.1:9000'];
        yield 'http ipv6 loopback' => ['http://[::1]:9000'];
        yield 'blank (not yet configured)' => [''];
    }

    #[Test]
    #[DataProvider('acceptedUrlProvider')]
    public function acceptableBaseUrls(string $url): void
    {
        $input = $this->parse(self::fields(['base_url' => $url, 'enabled' => '0']));

        $this->assertSame([], $input->errors);
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function rejectedUrlProvider(): iterable
    {
        yield 'plain http to a remote host' => ['http://omnisyn.example.test'];
        yield 'credentials in the URL' => ['https://user:secret@omnisyn.example.test'];
        yield 'user without password' => ['https://user@omnisyn.example.test'];
        yield 'password only' => ['https://:secret@omnisyn.example.test'];
        yield 'ftp' => ['ftp://omnisyn.example.test'];
        yield 'javascript scheme' => ['javascript:alert(1)'];
        yield 'file scheme' => ['file:///etc/passwd'];
        yield 'no scheme' => ['omnisyn.example.test'];
        yield 'scheme without host' => ['https://'];
        yield 'localhost lookalike' => ['http://localhost.example.test'];
        yield 'plain http to a remote address' => ['http://10.0.0.5:8080'];
        yield 'query string after a path' => ['https://omnisyn.example.test/api?x=1'];
        yield 'query string without a path' => ['https://omnisyn.example.test?x=1'];
        yield 'empty query' => ['https://omnisyn.example.test/api?'];
        yield 'fragment' => ['https://omnisyn.example.test/api#top'];
        yield 'empty fragment' => ['https://omnisyn.example.test/api#'];
        yield 'query and fragment' => ['https://omnisyn.example.test/api?x=1#top'];
        yield 'query on a loopback http url' => ['http://localhost:8080/api?x=1'];
        yield 'fragment on a loopback http url' => ['http://127.0.0.1:9000/#x'];
    }

    #[Test]
    #[DataProvider('rejectedUrlProvider')]
    public function rejectedBaseUrls(string $url): void
    {
        $input = $this->parse(self::fields(['base_url' => $url, 'enabled' => '0']));

        $this->assertContains(SettingsValidator::ERR_URL, $input->errors);
    }

    #[Test]
    #[DataProvider('rejectedUrlProvider')]
    public function aRejectedBaseUrlIsTheOnlyErrorAndTheMessageNamesTheRules(string $url): void
    {
        $input = $this->parse(self::fields(['base_url' => $url, 'enabled' => '0']));

        $this->assertSame([SettingsValidator::ERR_URL], $input->errors);
        $this->assertStringContainsString('https', SettingsValidator::ERR_URL);
        $this->assertStringContainsString('query', SettingsValidator::ERR_URL);
        $this->assertStringContainsString('fragment', SettingsValidator::ERR_URL);
    }

    #[Test]
    public function theBaseUrlIsStoredWithoutATrailingSlashAndTrimmed(): void
    {
        $input = $this->parse(self::fields(['base_url' => "  https://omnisyn.example.test/api/  "]));

        $this->assertSame([], $input->errors);
        $this->assertSame('https://omnisyn.example.test/api', $input->values['base_url']);
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function numberProvider(): iterable
    {
        foreach ([
            'timeout_ms' => [100, 5000],
            'circuit_failure_threshold' => [1, 100],
            'circuit_cooldown_seconds' => [1, 86400],
            'backoff_cap_seconds' => [60, 86400],
        ] as $name => [$min, $max]) {
            yield $name . ' at minimum' => [$name, (string) $min, true];
            yield $name . ' at maximum' => [$name, (string) $max, true];
            yield $name . ' below minimum' => [$name, (string) ($min - 1), false];
            yield $name . ' above maximum' => [$name, (string) ($max + 1), false];
            yield $name . ' not a number' => [$name, 'abc', false];
            yield $name . ' decimal' => [$name, (string) $min . '.5', false];
            yield $name . ' empty' => [$name, '', false];
            yield $name . ' negative' => [$name, '-5', false];
        }
    }

    /**
     * @return iterable<string, array{string, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function timeoutProvider(): iterable
    {
        yield '99 is too short' => ['99', false];
        yield '100 is the minimum' => ['100', true];
        yield '3000 is the default' => ['3000', true];
        yield '5000 is the maximum' => ['5000', true];
        yield '5001 is too long' => ['5001', false];
        yield '60000 is the old maximum and now too long' => ['60000', false];
    }

    #[Test]
    #[DataProvider('timeoutProvider')]
    public function theTimeoutIsBetween100And5000Milliseconds(string $value, bool $accepted): void
    {
        $input = $this->parse(self::fields(['timeout_ms' => $value]));

        if ($accepted) {
            $this->assertSame([], $input->errors);
            $this->assertSame($value, $input->values['timeout_ms']);
            return;
        }
        $this->assertSame([SettingsValidator::ERR_NUMBER], $input->errors);
        $this->assertArrayNotHasKey('timeout_ms', $input->values);
    }

    #[Test]
    #[DataProvider('numberProvider')]
    public function numericSettingsAreRangeChecked(string $name, string $value, bool $accepted): void
    {
        $input = $this->parse(self::fields([$name => $value]));

        if ($accepted) {
            $this->assertSame([], $input->errors);
            $this->assertSame($value, $input->values[$name]);
            return;
        }
        $this->assertSame([SettingsValidator::ERR_NUMBER], $input->errors);
        $this->assertArrayNotHasKey($name, $input->values, 'a bad number is never stored');
    }

    #[Test]
    public function aBlankKeyMeansKeepTheStoredKeyAndAKeyIsNeverPartOfTheValues(): void
    {
        $blank = $this->parse(self::fields());
        $this->assertNull($blank->integrationKey);

        $replaced = $this->parse(self::fields(['integration_key' => Wire::FAKE_KEY]));
        $this->assertSame(Wire::FAKE_KEY, $replaced->integrationKey);
        $this->assertStringNotContainsString(Wire::FAKE_KEY, (string) json_encode($replaced->values));
    }

    #[Test]
    public function turningTheCheckOnNeedsAUrlAnIdAndAKey(): void
    {
        $this->assertSame([SettingsValidator::ERR_INCOMPLETE], $this->parse(self::fields(['base_url' => '']))->errors);
        $this->assertSame([SettingsValidator::ERR_INCOMPLETE], $this->parse(self::fields(['integration_id' => '  ']))->errors);
        $this->assertSame([SettingsValidator::ERR_INCOMPLETE], $this->parse(self::fields(), false)->errors, 'no stored key and none supplied');
        $this->assertSame([], $this->parse(self::fields(['integration_key' => Wire::FAKE_KEY]), false)->errors, 'a new key supplied');
        $this->assertSame([], $this->parse(self::fields(), true)->errors, 'a stored key is enough');
        $this->assertSame([], $this->parse(self::fields(['base_url' => '', 'enabled' => '0']))->errors, 'off needs nothing');
    }

    #[Test]
    public function theEnabledFlagIsStoredAsOneOrZero(): void
    {
        $this->assertSame('1', $this->parse(self::fields())->values['enabled']);
        $this->assertSame('0', $this->parse(self::fields(['enabled' => '0']))->values['enabled']);
        $fields = self::fields();
        unset($fields['enabled']);
        $this->assertSame('0', $this->parse($fields)->values['enabled'], 'an unticked box posts nothing');
    }

    #[Test]
    public function roleMappingKeepsOnlyKnownGroupsWithAnAllowedRole(): void
    {
        $input = $this->parse(self::fields(['role_map' => ['Clerks' => 'CLINIC_CLERK', 'Physicians' => 'CLINIC_DOCTOR']]));

        $this->assertSame([], $input->errors);
        $this->assertSame('{"Clerks":"CLINIC_CLERK","Physicians":"CLINIC_DOCTOR"}', $input->values['role_map']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function badRoleProvider(): iterable
    {
        yield 'unknown group' => [['Hackers' => 'CLINIC_CLERK']];
        yield 'unknown role' => [['Clerks' => 'SUPER_ADMIN']];
        yield 'lower case role' => [['Clerks' => 'clinic_clerk']];
        yield 'both roles in one value' => [['Clerks' => 'CLINIC_CLERK,CLINIC_DOCTOR']];
    }

    /**
     * @param array<string, mixed> $roleMap
     */
    #[Test]
    #[DataProvider('badRoleProvider')]
    public function aBadRoleMappingIsRejectedAndNeverStored(array $roleMap): void
    {
        $input = $this->parse(self::fields(['role_map' => $roleMap]));

        $this->assertSame([SettingsValidator::ERR_ROLE], $input->errors);
        $this->assertSame('[]', $input->values['role_map']);
    }

    #[Test]
    public function anEmptyRoleAndAListValueMapNothing(): void
    {
        $input = $this->parse(self::fields(['role_map' => ['Clerks' => '', 'Physicians' => ['CLINIC_CLERK', 'CLINIC_DOCTOR']]]));

        $this->assertSame([], $input->errors);
        $this->assertSame('[]', $input->values['role_map'], 'a group can never map to two roles');
    }

    #[Test]
    public function residencyMapLinesAreParsedAndAnInvalidLineIsRejected(): void
    {
        $ok = $this->parse(self::fields(['residency_map' => "Singaporean = sc\r\n\r\nPR=PR\nWork Permit=EP"]));
        $this->assertSame([], $ok->errors);
        $this->assertSame('{"Singaporean":"SC","PR":"PR","Work Permit":"EP"}', $ok->values['residency_map']);

        foreach (['Singaporean', 'Singaporean=XX', '=SC', 'A=SC=PR'] as $line) {
            $bad = $this->parse(self::fields(['residency_map' => $line]));
            $this->assertSame([SettingsValidator::ERR_RESIDENCY_MAP], $bad->errors, $line);
        }
    }

    #[Test]
    public function patientTokenOverridesMustBePidEqualsOmniSynToken(): void
    {
        $ok = $this->parse(self::fields(['patient_token_overrides' => "12=SYN-P01\n13=OEMR-abc-1"]));
        $this->assertSame([], $ok->errors);
        $this->assertSame('{"12":"SYN-P01","13":"OEMR-abc-1"}', $ok->values['patient_token_overrides']);

        foreach (['x=SYN-P01', '12=P01', '12=SYN-', '12=SYN-P 01', '12', '12=SYN-' . str_repeat('A', 41)] as $line) {
            $bad = $this->parse(self::fields(['patient_token_overrides' => $line]));
            $this->assertSame([SettingsValidator::ERR_OVERRIDES], $bad->errors, $line);
        }
    }

    #[Test]
    public function fieldNameAndCodeTypesAreFormatChecked(): void
    {
        $this->assertSame([], $this->parse(self::fields(['residency_field_id' => 'userlist1_x', 'tosp_code_types' => 'TOSP,CPT4 , ICD10']))->errors);
        $this->assertSame([SettingsValidator::ERR_FIELD], $this->parse(self::fields(['residency_field_id' => 'a;DROP TABLE']))->errors);
        $this->assertSame([SettingsValidator::ERR_CODE_TYPES], $this->parse(self::fields(['tosp_code_types' => 'TOSP;DROP']))->errors);
    }

    #[Test]
    public function repeatedProblemsAreReportedOnce(): void
    {
        $input = $this->parse(self::fields(['timeout_ms' => '1', 'circuit_failure_threshold' => '0']));

        $this->assertSame([SettingsValidator::ERR_NUMBER], $input->errors);
    }
}
