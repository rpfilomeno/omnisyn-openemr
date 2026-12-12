<?php

/**
 * SettingsController: admin only, POST with a valid CSRF token to change anything, the integration key is write only and never echoed, and a blank key keeps the stored one.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Web\SettingsController;
use OpenEMR\Modules\OmniSyn\Web\SettingsValidator;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeAccessGate;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\InMemoryOutboxRepository;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\InMemorySettingsRepository;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\StubTwig;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Wire;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

#[Group('isolated')]
#[Group('omnisyn')]
final class SettingsControllerTest extends TestCase
{
    private const NEW_KEY = 'unit-test-fake-key-not-real-rotated';

    private FakeAccessGate $gate;
    private InMemorySettingsRepository $repo;

    protected function setUp(): void
    {
        $this->gate = new FakeAccessGate();
        $this->repo = new InMemorySettingsRepository();
    }

    private function controller(): SettingsController
    {
        return new SettingsController(
            $this->gate,
            $this->repo,
            new InMemoryOutboxRepository(),
            StubTwig::create(),
            static fn (): array => ['Clerks', 'Physicians'],
            'asset-v1',
        );
    }

    /**
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    private static function validPost(array $override = []): array
    {
        return $override + [
            'csrf_token_form' => 'csrf-ok',
            'enabled' => '1',
            'base_url' => 'https://omnisyn.example.test/',
            'integration_id' => 'unit-test-integration',
            'integration_key' => '',
            'timeout_ms' => '3000',
            'circuit_failure_threshold' => '5',
            'circuit_cooldown_seconds' => '60',
            'backoff_cap_seconds' => '900',
            'tosp_code_types' => 'TOSP',
            'residency_field_id' => 'residency',
            'residency_map' => "Singaporean=SC\nPR=PR",
            'patient_token_overrides' => '',
            'role_map' => ['Clerks' => 'CLINIC_CLERK', 'Physicians' => ''],
        ];
    }

    private function assertNoSecret(string $html): void
    {
        $this->assertStringNotContainsString(Wire::FAKE_KEY, $html);
        $this->assertStringNotContainsString(self::NEW_KEY, $html);
        $this->assertStringNotContainsString(Wire::FAKE_SALT, $html);
    }

    #[Test]
    public function aGetRendersTheFormWithoutTheKeyAndSavesNothing(): void
    {
        $response = $this->controller()->handle(Request::create('/settings.php', 'GET'));
        $html = (string) $response->getContent();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNoSecret($html);
        $this->assertStringContainsString('name="integration_key" value=""', $html, 'the key input is always empty');
        $this->assertStringContainsString('A key is set. Leave blank to keep it.', $html);
        $this->assertStringContainsString('name="csrf_token_form" value="csrf-ok"', $html);
        $this->assertStringContainsString('js/omnisyn-settings.js?v=asset-v1', $html);
        $this->assertSame([], $this->repo->saves);
    }

    #[Test]
    public function withNoStoredKeyThePageSaysSo(): void
    {
        $this->repo->storedKey = null;

        $html = (string) $this->controller()->handle(Request::create('/settings.php', 'GET'))->getContent();

        $this->assertStringContainsString('No key is set.', $html);
        $this->assertStringNotContainsString('A key is set.', $html);
    }

    #[Test]
    public function aGetWithSettingsInTheQueryDoesNotSaveAnything(): void
    {
        $query = self::validPost(['integration_key' => self::NEW_KEY]);

        $response = $this->controller()->handle(Request::create('/settings.php', 'GET', $query));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([], $this->repo->saves);
        $this->assertSame(Wire::FAKE_KEY, $this->repo->storedKey);
        $this->assertNoSecret((string) $response->getContent());
    }

    #[Test]
    public function aUserWithoutTheManagePermissionGetsTheDeniedPageOnGetAndPost(): void
    {
        $this->gate->mayManage = false;

        foreach ([Request::create('/settings.php', 'GET'), Request::create('/settings.php', 'POST', self::validPost(['integration_key' => self::NEW_KEY]))] as $request) {
            $response = $this->controller()->handle($request);
            $html = (string) $response->getContent();
            $this->assertSame(403, $response->getStatusCode());
            $this->assertStringContainsString('Not authorized', $html);
            $this->assertStringNotContainsString('integration_key', $html);
            $this->assertNoSecret($html);
        }
        $this->assertSame([], $this->repo->saves);
        $this->assertSame(Wire::FAKE_KEY, $this->repo->storedKey);
    }

    #[Test]
    public function aPostWithABadOrMissingCsrfTokenIsForbiddenAndSavesNothing(): void
    {
        foreach (['forged', null] as $token) {
            $fields = self::validPost(['integration_key' => self::NEW_KEY]);
            unset($fields['csrf_token_form']);
            if ($token !== null) {
                $fields['csrf_token_form'] = $token;
            }

            $response = $this->controller()->handle(Request::create('/settings.php', 'POST', $fields));

            $this->assertSame(403, $response->getStatusCode());
            $this->assertStringContainsString('Not authorized', (string) $response->getContent());
            $this->assertNoSecret((string) $response->getContent());
        }
        $this->assertSame([], $this->repo->saves);
        $this->assertSame(Wire::FAKE_KEY, $this->repo->storedKey);
    }

    #[Test]
    public function aValidPostWithABlankKeySavesTheValuesAndKeepsTheStoredKey(): void
    {
        $response = $this->controller()->handle(Request::create('/settings.php', 'POST', self::validPost()));
        $html = (string) $response->getContent();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Saved', $html);
        $this->assertCount(1, $this->repo->saves);
        $save = $this->repo->saves[0];
        $this->assertNull($save['key'], 'a blank key field means keep the stored key');
        $this->assertSame('https://omnisyn.example.test', $save['values']['base_url']);
        $this->assertSame('1', $save['values']['enabled']);
        $this->assertSame('unit-test-integration', $save['values']['integration_id']);
        $this->assertSame('{"Clerks":"CLINIC_CLERK"}', $save['values']['role_map']);
        $this->assertSame(Wire::FAKE_KEY, $this->repo->storedKey, 'the stored key is untouched');
        $this->assertTrue($this->repo->hasIntegrationKey());
        $this->assertNoSecret($html);
    }

    #[Test]
    public function aNewKeyIsStoredAndNeitherKeyIsEchoed(): void
    {
        $response = $this->controller()->handle(Request::create('/settings.php', 'POST', self::validPost(['integration_key' => self::NEW_KEY])));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(self::NEW_KEY, $this->repo->saves[0]['key']);
        $this->assertSame(self::NEW_KEY, $this->repo->storedKey);
        $this->assertNoSecret((string) $response->getContent());
        $this->assertStringNotContainsString(self::NEW_KEY, (string) json_encode($this->repo->saves[0]['values']), 'the key is not part of the plain values');
    }

    #[Test]
    public function anInvalidPostShowsTheErrorsSavesNothingAndEchoesNoKey(): void
    {
        $fields = self::validPost(['base_url' => 'http://example.test', 'timeout_ms' => '5', 'integration_key' => self::NEW_KEY]);

        $response = $this->controller()->handle(Request::create('/settings.php', 'POST', $fields));
        $html = (string) $response->getContent();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString(htmlspecialchars(SettingsValidator::ERR_URL, ENT_QUOTES), $html);
        $this->assertStringContainsString(SettingsValidator::ERR_NUMBER, $html);
        $this->assertStringNotContainsString('Saved', $html);
        $this->assertSame([], $this->repo->saves);
        $this->assertSame(Wire::FAKE_KEY, $this->repo->storedKey, 'a rejected form does not replace the key');
        $this->assertNoSecret($html);
    }

    #[Test]
    public function aRejectedRoleMappingIsReportedAndNothingIsSaved(): void
    {
        $fields = self::validPost(['role_map' => ['Clerks' => 'SUPER_ADMIN']]);

        $html = (string) $this->controller()->handle(Request::create('/settings.php', 'POST', $fields))->getContent();

        $this->assertStringContainsString(SettingsValidator::ERR_ROLE, $html);
        $this->assertSame([], $this->repo->saves);
    }
}
