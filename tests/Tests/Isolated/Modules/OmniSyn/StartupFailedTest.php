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
