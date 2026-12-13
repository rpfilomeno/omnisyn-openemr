<?php

/**
 * Plan omnisyn-demo-login-picker, criteria 2 to 4: what the listeners and the factory do to the page event.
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
use OpenEMR\Events\Core\TwigEnvironmentEvent;
use OpenEMR\Modules\OmniSyn\Login\DemoLoginMode;
use OpenEMR\Modules\OmniSyn\Login\DemoLoginPickerListener;
use OpenEMR\Modules\OmniSyn\Login\DemoLoginTwigPath;
use OpenEMR\Modules\OmniSyn\Login\DemoLoginView;
use OpenEMR\Modules\OmniSyn\ServiceFactory;
use OpenEMR\Modules\OmniSyn\SystemClock;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\CallCounter;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeDemoLoginUserProvider;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeEnvReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\FilesystemLoader;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class DemoLoginPickerListenerTest extends TestCase
{
    private const LAYOUT = 'login/layouts/vertical_band.html.twig';

    /**
     * @return array<string, mixed>
     */
    private static function baseVariables(): array
    {
        return ['title' => 'Login', 'tagline' => 'x', 'nested' => ['a' => [1, 2]], 'flag' => false, 'zero' => 0];
    }

    private function listener(DemoLoginMode $mode, FakeDemoLoginUserProvider $users): DemoLoginPickerListener
    {
        return new DemoLoginPickerListener($mode, $users, new FakeEnvReader(), static fn (): string => '/script.js?v=1');
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function otherPageProvider(): array
    {
        return [
            'other page' => ['login/other.php', self::LAYOUT],
            'empty page name' => ['', self::LAYOUT],
            'case differs' => ['Login/login.php', self::LAYOUT],
            'empty template' => ['login/login.php', ''],
        ];
    }

    #[Test]
    #[DataProvider('otherPageProvider')]
    public function otherPagesAndEmptyTemplatesAreLeftAlone(string $page, string $template): void
    {
        $event = new TemplatePageEvent($page, ['k' => 'v'], $template, self::baseVariables());
        $this->listener(DemoLoginMode::UsernameOnly, new FakeDemoLoginUserProvider(FakeDemoLoginUserProvider::catalogue()))->onTemplatePage($event);
        $this->assertSame($template, $event->getTwigTemplate());
        $this->assertEquals(self::baseVariables(), $event->getTwigVariables());
        $this->assertSame(['k' => 'v'], $event->getContext());
        $this->assertSame($page, $event->getPageName());
    }

    #[Test]
    public function anEmptyEntryListLeavesTheEventUntouched(): void
    {
        $event = new TemplatePageEvent('login/login.php', [], self::LAYOUT, self::baseVariables());
        $this->listener(DemoLoginMode::Prefill, new FakeDemoLoginUserProvider([]))->onTemplatePage($event);
        $this->assertSame(self::LAYOUT, $event->getTwigTemplate());
        $this->assertEquals(self::baseVariables(), $event->getTwigVariables());
    }

    #[Test]
    public function theLoginPageGetsTheModuleTemplateAndKeepsItsOwnVariables(): void
    {
        foreach ([DemoLoginMode::UsernameOnly, DemoLoginMode::Prefill] as $mode) {
            $event = new TemplatePageEvent('login/login.php', [], self::LAYOUT, self::baseVariables());
            $this->listener($mode, new FakeDemoLoginUserProvider(FakeDemoLoginUserProvider::catalogue()))->onTemplatePage($event);
            $this->assertSame('@omnisyn/login/demo_picker.html.twig', $event->getTwigTemplate(), $mode->name);
            $variables = $event->getTwigVariables();
            $this->assertSame(self::LAYOUT, $variables['omnisynBaseLayout'], $mode->name);
            $this->assertInstanceOf(DemoLoginView::class, $variables['omnisynDemoLogin']);
            $this->assertSame('/script.js?v=1', $variables['omnisynDemoLogin']->scriptUrl);
            $this->assertSame($mode === DemoLoginMode::Prefill, $variables['omnisynDemoLogin']->prefill);
            foreach (self::baseVariables() as $key => $value) {
                $this->assertArrayHasKey($key, $variables);
                $this->assertSame($value, $variables[$key], $key);
            }
            $this->assertCount(count(self::baseVariables()) + 2, $variables);
        }
    }

    #[Test]
    public function aListenerInModeOffNeverTouchesTheEvent(): void
    {
        $users = new FakeDemoLoginUserProvider(FakeDemoLoginUserProvider::catalogue());
        $event = new TemplatePageEvent('login/login.php', [], self::LAYOUT, self::baseVariables());
        $this->listener(DemoLoginMode::Off, $users)->onTemplatePage($event);
        $this->assertSame(self::LAYOUT, $event->getTwigTemplate());
        $this->assertEquals(self::baseVariables(), $event->getTwigVariables());
        $this->assertSame(0, $users->calls, 'no query in mode Off');
    }

    #[Test]
    public function theScriptUrlIsEvaluatedAtRenderTime(): void
    {
        $calls = new CallCounter();
        $listener = new DemoLoginPickerListener(
            DemoLoginMode::UsernameOnly,
            new FakeDemoLoginUserProvider(FakeDemoLoginUserProvider::catalogue()),
            new FakeEnvReader(),
            static fn (): string => $calls->hit('/x.js'),
        );
        $this->assertSame(0, $calls->count);
        $listener->onTemplatePage(new TemplatePageEvent('login/other.php', [], self::LAYOUT));
        $this->assertSame(0, $calls->count, 'not evaluated for other pages');
        $listener->onTemplatePage(new TemplatePageEvent('login/login.php', [], self::LAYOUT));
        $this->assertSame(1, $calls->count);
    }

    #[Test]
    public function theTwigPathListenerAddsTheTemplateDirectoryUnderTheOmnisynNamespace(): void
    {
        $dir = dirname(__DIR__, 6) . '/interface/modules/custom_modules/oe-module-omnisyn/templates';
        $loader = new FilesystemLoader([], dirname(__DIR__, 6));
        $twig = new Environment($loader);
        (new DemoLoginTwigPath($dir))->onTwigEnvironment(new TwigEnvironmentEvent($twig));
        $this->assertTrue($loader->exists('@omnisyn/login/demo_picker.html.twig'));
        $this->assertFalse($loader->exists('login/demo_picker.html.twig'), 'only under the namespace');
    }

    #[Test]
    public function theTwigPathListenerIgnoresOtherLoaderTypes(): void
    {
        $loader = new ArrayLoader(['a' => 'A']);
        $twig = new Environment($loader);
        (new DemoLoginTwigPath('/nonexistent'))->onTwigEnvironment(new TwigEnvironmentEvent($twig));
        $this->assertSame($loader, $twig->getLoader());
        $this->assertSame('A', $twig->render('a'));
    }

    /**
     * @return array<string, array{array<string, string>, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function factoryProvider(): array
    {
        return [
            'flag unset' => [['OMNISYN_SEED_DEMO' => '1'], false],
            'picker one without seed' => [['OMNISYN_DEMO_LOGIN_PICKER' => '1'], false],
            'picker prefill without seed' => [['OMNISYN_DEMO_LOGIN_PICKER' => 'prefill'], false],
            'picker garbage with seed' => [['OMNISYN_SEED_DEMO' => '1', 'OMNISYN_DEMO_LOGIN_PICKER' => 'yes'], false],
            'picker one with seed' => [['OMNISYN_SEED_DEMO' => '1', 'OMNISYN_DEMO_LOGIN_PICKER' => '1'], true],
            'picker prefill with seed' => [['OMNISYN_SEED_DEMO' => '1', 'OMNISYN_DEMO_LOGIN_PICKER' => 'prefill'], true],
        ];
    }

    /**
     * @param array<string, string> $env
     */
    #[Test]
    #[DataProvider('factoryProvider')]
    public function theFactoryRegistersListenersOnlyWhenTheModeIsNotOff(array $env, bool $registers): void
    {
        $fake = [];
        foreach ($env as $name => $value) {
            $fake[substr($name, strlen('OMNISYN_'))] = $value;
        }
        $dispatcher = new EventDispatcher();
        $pageBefore = count($dispatcher->getListeners(TemplatePageEvent::RENDER_EVENT));
        $twigBefore = count($dispatcher->getListeners(TwigEnvironmentEvent::EVENT_CREATED));
        $mode = (new ServiceFactory(null, new SystemClock(), new FakeEnvReader($fake)))->demoLoginPicker($dispatcher);
        $this->assertSame($registers, $mode !== DemoLoginMode::Off);
        $this->assertCount($pageBefore + ($registers ? 1 : 0), $dispatcher->getListeners(TemplatePageEvent::RENDER_EVENT));
        $this->assertCount($twigBefore + ($registers ? 1 : 0), $dispatcher->getListeners(TwigEnvironmentEvent::EVENT_CREATED));
        if (!$registers) {
            $this->assertSame([], $dispatcher->getListeners(TemplatePageEvent::RENDER_EVENT));
            $this->assertSame([], $dispatcher->getListeners(TwigEnvironmentEvent::EVENT_CREATED));
        }
    }

    #[Test]
    public function theRegisteredTwigListenerPutsTheModuleTemplatesOnTheCoreLoader(): void
    {
        $dispatcher = new EventDispatcher();
        (new ServiceFactory(null, new SystemClock(), new FakeEnvReader(['SEED_DEMO' => '1', 'DEMO_LOGIN_PICKER' => '1'])))->demoLoginPicker($dispatcher);
        $loader = new FilesystemLoader([], dirname(__DIR__, 6));
        $dispatcher->dispatch(new TwigEnvironmentEvent(new Environment($loader)), TwigEnvironmentEvent::EVENT_CREATED);
        $this->assertTrue($loader->exists('@omnisyn/login/demo_picker.html.twig'));
    }
}
