<?php

/**
 * StartupStatus flag, the SettingsController startup-failed page, and the link-local base URL rule.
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
use OpenEMR\Modules\OmniSyn\StartupStatus;
use OpenEMR\Modules\OmniSyn\Web\SettingsController;
use OpenEMR\Modules\OmniSyn\Web\SettingsInput;
use OpenEMR\Modules\OmniSyn\Web\SettingsValidator;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeAccessGate;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\InMemoryOutboxRepository;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\InMemorySettingsRepository;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\StubTwig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

#[Group('isolated')]
#[Group('omnisyn')]
final class StartupFailedTest extends TestCase
{
    private FakeAccessGate $gate;
    private InMemorySettingsRepository $repo;

    protected function setUp(): void
    {
        $this->gate = new FakeAccessGate();
        $this->repo = new InMemorySettingsRepository();
    }

    private function controller(bool $startupFailed): SettingsController
    {
        return new SettingsController(
            $this->gate,
            $this->repo,
            new InMemoryOutboxRepository(),
            StubTwig::create(),
            static fn (): array => ['Clerks', 'Physicians'],
            'asset-v1',
            $startupFailed,
        );
    }

    /**
     * The flag is a private static with no reset, so this runs in its own process and cannot leak.
     */
    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function theStartupFlagIsOffUntilMarkedAndThenStaysOn(): void
    {
        $this->assertFalse(StartupStatus::failed());

        StartupStatus::markFailed();
        $this->assertTrue(StartupStatus::failed());

        StartupStatus::markFailed();
        $this->assertTrue(StartupStatus::failed(), 'marking twice is harmless');
    }

    #[Test]
    public function aFailedStartRendersTheFailurePageWith503AndNoForm(): void
    {
        $response = $this->controller(true)->handle(Request::create('/settings.php', 'GET'));
        $html = (string) $response->getContent();

        $this->assertSame(503, $response->getStatusCode());
        $this->assertStringContainsString('OmniSyn settings', $html);
        $this->assertStringContainsString('failed to start', $html);
        $this->assertStringContainsString('alert alert-danger', $html);
        $this->assertStringNotContainsString('integration_key', $html);
        $this->assertStringNotContainsString('csrf_token_form', $html);
        $this->assertSame([], $this->repo->saves);
    }

    #[Test]
    public function aPostWhileTheStartFailedSavesNothingAndStillAnswers503(): void
    {
        $post = [
            'csrf_token_form' => 'csrf-ok',
            'enabled' => '1',
            'base_url' => 'https://omnisyn.example.test/',
            'integration_key' => 'unit-test-fake-key-not-real-rotated',
        ];

        $response = $this->controller(true)->handle(Request::create('/settings.php', 'POST', $post));

        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame([], $this->repo->saves);
        $this->assertStringNotContainsString('unit-test-fake-key-not-real-rotated', (string) $response->getContent());
    }

    #[Test]
    public function aUserWithoutThePermissionStillGetsDeniedNotTheFailurePage(): void
    {
        $this->gate->mayManage = false;

        $response = $this->controller(true)->handle(Request::create('/settings.php', 'GET'));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertStringContainsString('Not authorized', (string) $response->getContent());
        $this->assertStringNotContainsString('failed to start', (string) $response->getContent());
    }

    #[Test]
    public function whenTheStartSucceededTheFormRendersAsBefore(): void
    {
        $response = $this->controller(false)->handle(Request::create('/settings.php', 'GET'));
        $html = (string) $response->getContent();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('name="integration_key"', $html);
        $this->assertStringNotContainsString('failed to start', $html);
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function linkLocalProvider(): iterable
    {
        yield 'ipv4 metadata address' => ['https://169.254.169.254'];
        yield 'ipv4 metadata address with path' => ['https://169.254.169.254/latest/meta-data'];
        yield 'ipv4 start of range' => ['https://169.254.0.1'];
        yield 'ipv4 end of range' => ['https://169.254.255.254:8443'];
        yield 'ipv6 fe80 bracketed' => ['https://[fe80::1]'];
        yield 'ipv6 fe80 with port' => ['https://[fe80::1]:8443/api'];
        yield 'ipv6 uppercase' => ['https://[FE80::ABCD]'];
        yield 'ipv6 fe90' => ['https://[fe90::1]'];
        yield 'ipv6 fea0' => ['https://[fea0::1]'];
        yield 'ipv6 febf' => ['https://[febf::1]'];
        yield 'ipv4-mapped metadata address, dotted' => ['https://[::ffff:169.254.169.254]/'];
        yield 'ipv4-mapped metadata address, hex' => ['https://[::ffff:a9fe:a9fe]/'];
        yield 'ipv4-mapped link-local, uppercase prefix' => ['https://[::FFFF:169.254.0.1]/'];
        yield 'ipv4-mapped link-local with port and path' => ['https://[::ffff:169.254.1.1]:8443/api'];
        yield 'aws ipv6 metadata address' => ['https://[fd00:ec2::254]/'];
        yield 'aws ipv6 metadata address, expanded form' => ['https://[fd00:0ec2:0:0:0:0:0:0254]'];
        yield 'aws ipv6 metadata address, uppercase' => ['https://[FD00:EC2::254]'];
    }

    #[Test]
    #[DataProvider('linkLocalProvider')]
    public function linkLocalLiteralsAreRejectedAsTheOnlyError(string $url): void
    {
        $input = $this->parse($url);

        $this->assertSame([SettingsValidator::ERR_URL], $input->errors);
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function stillAllowedProvider(): iterable
    {
        yield 'ipv4 loopback' => ['https://127.0.0.1'];
        yield 'ipv6 loopback' => ['https://[::1]'];
        yield 'private 10/8' => ['https://10.0.0.5'];
        yield 'private 172.16/12' => ['https://172.16.0.1'];
        yield 'private 192.168/16 with port' => ['https://192.168.1.10:8443/api'];
        yield 'ipv6 unique local' => ['https://[fd00::1]'];
        yield 'ipv6 site local range is not link-local' => ['https://[fec0::1]'];
        yield 'neighbouring ipv4 range 169.253' => ['https://169.253.1.1'];
        yield 'neighbouring ipv4 range 169.255' => ['https://169.255.1.1'];
        yield 'host name that only looks like the range' => ['https://fe80.example.test'];
        yield 'host name starting with the octets' => ['https://169.254.example.test'];
        yield 'ipv4-mapped private address' => ['https://[::ffff:10.0.0.1]'];
        yield 'ipv4-mapped loopback' => ['https://[::ffff:127.0.0.1]'];
        yield 'ipv4-mapped neighbouring range 169.253' => ['https://[::ffff:169.253.1.1]'];
        yield 'address next to the aws metadata address' => ['https://[fd00:ec2::255]'];
        yield 'aws prefix with another host part' => ['https://[fd00:ec2::1]'];
        yield 'plain http loopback' => ['http://127.0.0.1:8080'];
    }

    #[Test]
    #[DataProvider('stillAllowedProvider')]
    public function otherLiteralsAndHostNamesAreStillAccepted(string $url): void
    {
        $input = $this->parse($url);

        $this->assertSame([], $input->errors);
        $this->assertSame($url, $input->values[SettingsRepository::KEY_BASE_URL] ?? null);
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function numericHostRejectedProvider(): iterable
    {
        yield 'decimal integer form of the metadata address' => ['https://2852039166'];
        yield 'hex integer' => ['https://0xa9fea9fe'];
        yield 'hex integer, uppercase prefix and digits' => ['https://0XA9FEA9FE'];
        yield 'octal dotted' => ['https://0251.0376.0251.0376'];
        yield 'dotted decimal with a trailing dot' => ['https://169.254.169.254.'];
        yield 'hex dotted' => ['https://0xa9.0xfe.0xa9.0xfe'];
        yield 'three parts, last part fills two bytes' => ['https://169.254.43518'];
        yield 'two parts, last part fills three bytes' => ['https://169.16689662'];
        yield 'octal dotted with a trailing dot' => ['https://0251.0376.0251.0376.'];
        yield 'too many parts' => ['https://1.2.3.4.5'];
        yield 'invalid octal digit' => ['https://08.1.1.1'];
        yield 'empty middle part' => ['https://1..2'];
        yield 'bare hex prefix without digits' => ['https://0x'];
        yield 'single number above 32 bits' => ['https://4294967296'];
        yield 'private address over plain http' => ['http://10.0.0.5'];
    }

    #[Test]
    #[DataProvider('numericHostRejectedProvider')]
    public function numericHostSpellingsAreRejectedAsTheOnlyError(string $url): void
    {
        $this->assertSame([SettingsValidator::ERR_URL], $this->parse($url)->errors);
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function numericHostAcceptedProvider(): iterable
    {
        yield 'loopback' => ['https://127.0.0.1'];
        yield 'private 10/8' => ['https://10.0.0.5'];
        yield 'private 172.16/12' => ['https://172.16.0.1'];
        yield 'private 192.168/16' => ['https://192.168.1.10'];
        yield 'neighbouring range 169.253' => ['https://169.253.1.1'];
        yield 'neighbouring range 169.255' => ['https://169.255.1.1'];
        yield 'host name made of hex-looking labels' => ['https://deadbeef.cafe'];
        yield 'host name starting with fe80' => ['https://fe80.example.test'];
        yield 'host name starting with the metadata octets' => ['https://169.254.example.test'];
        yield 'demo host' => ['https://demo.omnisynpoc.site'];
        yield 'plain domain' => ['https://example.com'];
        yield 'http localhost' => ['http://localhost:8080'];
        yield 'http loopback address' => ['http://127.0.0.1:9000'];
    }

    #[Test]
    #[DataProvider('numericHostAcceptedProvider')]
    public function ordinaryHostsAreStillAcceptedAndStoredAsTyped(string $url): void
    {
        $input = $this->parse($url);

        $this->assertSame([], $input->errors);
        $this->assertSame($url, $input->values[SettingsRepository::KEY_BASE_URL] ?? null);
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function hostAllowListRejectedProvider(): iterable
    {
        yield 'percent-encoded digits at the end' => ['https://169.254.169.%32%35%34/'];
        yield 'percent-encoded digits at the start' => ['https://%31%36%39.254.169.254'];
        yield 'percent-encoded dots' => ['https://169%2e254%2e169%2e254'];
        yield 'percent-encoded trailing dot' => ['https://169.254.169.254%2e'];
        yield 'ideographic full stop separators' => ["https://169\u{3002}254\u{3002}169\u{3002}254"];
        yield 'fullwidth full stop separators' => ["https://169\u{FF0E}254\u{FF0E}169\u{FF0E}254"];
        yield 'ipv4-translated metadata address' => ['https://[::ffff:0:a9fe:a9fe]'];
        yield 'nat64 metadata address' => ['https://[64:ff9b::a9fe:a9fe]'];
        yield '6to4 metadata address' => ['https://[2002:a9fe:a9fe::]'];
        yield 'ipv4-compatible metadata address' => ['https://[::a9fe:a9fe]'];
        yield 'ipv4-mapped octal dotted tail' => ['https://[::ffff:0251.0376.0251.0376]'];
        yield 'ipv6 literal with a zone id' => ['https://[fe80::1%25eth0]'];
        yield 'backslash in the host' => ['https://a\\b.example.com'];
    }

    #[Test]
    #[DataProvider('hostAllowListRejectedProvider')]
    public function hostsOutsideTheAllowListOrInTransitionRangesAreRejectedAsTheOnlyError(string $url): void
    {
        $this->assertSame([SettingsValidator::ERR_URL], $this->parse($url)->errors);
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function hostAllowListAcceptedProvider(): iterable
    {
        yield 'name starting with a digit' => ['https://0day.io'];
        yield 'numeric first label with a name' => ['https://123.example.com'];
        yield 'hex-prefix label with a name' => ['https://0x.example.com'];
        yield 'plain domain' => ['https://example.com'];
        yield 'demo host' => ['https://demo.omnisynpoc.site'];
        yield 'ipv6 unique local' => ['https://[fd00::1]'];
        yield 'ipv6 site local' => ['https://[fec0::1]'];
        yield 'ipv6 loopback' => ['https://[::1]'];
        yield 'ipv4 loopback' => ['https://127.0.0.1'];
        yield '6to4 of a private address' => ['https://[2002:0a00:0001::]'];
        yield 'nat64 of a private address' => ['https://[64:ff9b::a00:1]'];
        yield 'documentation range, not a transition range' => ['https://[2001:db8::a9fe:a9fe]'];
        yield 'ipv4-mapped private address' => ['https://[::ffff:10.0.0.1]'];
    }

    #[Test]
    #[DataProvider('hostAllowListAcceptedProvider')]
    public function legitimateHostsPassTheAllowListAndAreStoredAsTyped(string $url): void
    {
        $input = $this->parse($url);

        $this->assertSame([], $input->errors);
        $this->assertSame($url, $input->values[SettingsRepository::KEY_BASE_URL] ?? null);
    }

    #[Test]
    public function aLinkLocalAddressOverPlainHttpIsRejectedToo(): void
    {
        $this->assertSame([SettingsValidator::ERR_URL], $this->parse('http://169.254.169.254')->errors);
    }

    private function parse(string $url): SettingsInput
    {
        $fields = [
            'enabled' => '0',
            'base_url' => $url,
            'integration_id' => 'unit-test-integration',
            'integration_key' => '',
            'timeout_ms' => '3000',
            'circuit_failure_threshold' => '5',
            'circuit_cooldown_seconds' => '60',
            'backoff_cap_seconds' => '900',
            'tosp_code_types' => 'TOSP',
            'residency_field_id' => 'residency',
            'residency_map' => '',
            'patient_token_overrides' => '',
            'role_map' => [],
        ];
        return (new SettingsValidator(['Clerks', 'Physicians'], true))->parse(Request::create('/settings.php', 'POST', $fields));
    }
}
