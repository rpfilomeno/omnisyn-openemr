<?php

/**
 * Plan omnisyn-demo-login-picker, criteria 1 and 6: flag parsing and the password view-model rule.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance;

require_once dirname(__DIR__) . '/Support/autoload.php';

use OpenEMR\Events\Core\TemplatePageEvent;
use OpenEMR\Modules\OmniSyn\Login\DemoLoginMode;
use OpenEMR\Modules\OmniSyn\Login\DemoLoginPickerListener;
use OpenEMR\Modules\OmniSyn\Login\DemoLoginView;
use OpenEMR\Modules\OmniSyn\Provision\DemoPassword;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeDemoLoginUserProvider;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeEnvReader;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\RecordingEnvReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class DemoLoginModeTest extends TestCase
{
    /**
     * @return array<string, array{array<string, string>, DemoLoginMode}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function modeProvider(): array
    {
        $seed = ['SEED_DEMO' => '1'];
        return [
            'picker unset' => [$seed, DemoLoginMode::Off],
            'picker empty' => [$seed + ['DEMO_LOGIN_PICKER' => ''], DemoLoginMode::Off],
            'picker zero' => [$seed + ['DEMO_LOGIN_PICKER' => '0'], DemoLoginMode::Off],
            'picker true word' => [$seed + ['DEMO_LOGIN_PICKER' => 'true'], DemoLoginMode::Off],
            'picker yes' => [$seed + ['DEMO_LOGIN_PICKER' => 'yes'], DemoLoginMode::Off],
            'picker prefill with trailing space' => [$seed + ['DEMO_LOGIN_PICKER' => 'prefill '], DemoLoginMode::Off],
            'picker two' => [$seed + ['DEMO_LOGIN_PICKER' => '2'], DemoLoginMode::Off],
            'picker upper case prefill' => [$seed + ['DEMO_LOGIN_PICKER' => 'PREFILL'], DemoLoginMode::Off],
            'picker one' => [$seed + ['DEMO_LOGIN_PICKER' => '1'], DemoLoginMode::UsernameOnly],
            'picker prefill' => [$seed + ['DEMO_LOGIN_PICKER' => 'prefill'], DemoLoginMode::Prefill],
            'seed unset, picker one' => [['DEMO_LOGIN_PICKER' => '1'], DemoLoginMode::Off],
            'seed unset, picker prefill' => [['DEMO_LOGIN_PICKER' => 'prefill'], DemoLoginMode::Off],
            'seed zero, picker one' => [['SEED_DEMO' => '0', 'DEMO_LOGIN_PICKER' => '1'], DemoLoginMode::Off],
            'seed zero, picker prefill' => [['SEED_DEMO' => '0', 'DEMO_LOGIN_PICKER' => 'prefill'], DemoLoginMode::Off],
            'seed true word, picker one' => [['SEED_DEMO' => 'true', 'DEMO_LOGIN_PICKER' => '1'], DemoLoginMode::Off],
            'seed true word, picker prefill' => [['SEED_DEMO' => 'true', 'DEMO_LOGIN_PICKER' => 'prefill'], DemoLoginMode::Off],
            'seed empty, picker one' => [['SEED_DEMO' => '', 'DEMO_LOGIN_PICKER' => '1'], DemoLoginMode::Off],
            'seed empty, picker prefill' => [['SEED_DEMO' => '', 'DEMO_LOGIN_PICKER' => 'prefill'], DemoLoginMode::Off],
            'nothing set' => [[], DemoLoginMode::Off],
        ];
    }

    /**
     * @param array<string, string> $env
     */
    #[Test]
    #[DataProvider('modeProvider')]
    public function theModeIsParsedExactly(array $env, DemoLoginMode $expected): void
    {
        $this->assertSame($expected, DemoLoginMode::fromEnv(new FakeEnvReader($env)));
    }

    /**
     * @return array<string, array{array<string, string>, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function passwordProvider(): array
    {
        return [
            'unset gives the default' => [[], 'demo'],
            'blank gives the default' => [['DEMO_PASSWORD' => '   '], 'demo'],
            'empty gives the default' => [['DEMO_PASSWORD' => ''], 'demo'],
            'override wins' => [['DEMO_PASSWORD' => 'Other1!pw'], 'Other1!pw'],
        ];
    }

    /**
     * @param array<string, string> $env
     */
    #[Test]
    #[DataProvider('passwordProvider')]
    public function theSharedPasswordRuleMatchesTheSeeder(array $env, string $expected): void
    {
        $this->assertSame($expected, DemoPassword::resolve(new FakeEnvReader($env)));
    }

    /**
     * @param array<string, string> $env
     */
    #[Test]
    #[DataProvider('passwordProvider')]
    public function thePrefillViewCarriesTheResolvedPassword(array $env, string $expected): void
    {
        $view = $this->viewFor(DemoLoginMode::Prefill, new FakeEnvReader($env));
        $this->assertTrue($view->prefill);
        $this->assertSame($expected, $view->password);
    }

    #[Test]
    public function theUsernameOnlyViewCarriesNoPasswordAndNeverReadsIt(): void
    {
        $env = new RecordingEnvReader(['DEMO_PASSWORD' => 'Other1!pw', 'SEED_DEMO' => '1', 'DEMO_LOGIN_PICKER' => '1']);
        $view = $this->viewFor(DemoLoginMode::UsernameOnly, $env);
        $this->assertFalse($view->prefill);
        $this->assertNull($view->password);
        $this->assertNotContains('DEMO_PASSWORD', $env->reads);
        $this->assertStringNotContainsString('Other1!pw', print_r($view, true));
    }

    #[Test]
    public function theViewListsTheEntriesInOrderWithTheirLabels(): void
    {
        $view = $this->viewFor(DemoLoginMode::UsernameOnly, new FakeEnvReader());
        $this->assertSame(['demo_clerk', 'demo_doctor', 'demo_billing'], array_map(static fn ($e): string => $e->username, $view->entries));
        $this->assertSame(['Demo Clerk', 'Demo Doctor', 'Demo Billing'], array_map(static fn ($e): string => $e->label, $view->entries));
    }

    private function viewFor(DemoLoginMode $mode, \OpenEMR\Modules\OmniSyn\Provision\EnvReader $env): DemoLoginView
    {
        $listener = new DemoLoginPickerListener($mode, new FakeDemoLoginUserProvider(FakeDemoLoginUserProvider::catalogue()), $env, static fn (): string => '/s.js');
        $event = new TemplatePageEvent('login/login.php', [], 'login/layouts/vertical_band.html.twig', ['a' => 1]);
        $listener->onTemplatePage($event);
        $view = $event->getTwigVariables()[DemoLoginPickerListener::VIEW_VARIABLE] ?? null;
        $this->assertInstanceOf(DemoLoginView::class, $view);
        return $view;
    }
}
