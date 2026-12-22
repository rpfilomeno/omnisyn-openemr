<?php

/**
 * Plan omnisyn-asset-cache-bust, criteria 11 to 13: the print, demo login and settings asset URLs as the composition
 * root (ServiceFactory) builds them, and as the templates render them.
 *
 * ServiceFactory is driven with its private collaborators replaced through reflection, because the plan leaves open
 * whether the engineer extracts a helper. Only the strings that end up in the page are asserted.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';

use OpenEMR\Core\Kernel;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Core\TemplatePageEvent;
use OpenEMR\Modules\OmniSyn\Assets\AssetVersioner;
use OpenEMR\Modules\OmniSyn\Login\DemoLoginPickerListener;
use OpenEMR\Modules\OmniSyn\Login\DemoLoginView;
use OpenEMR\Modules\OmniSyn\ServiceFactory;
use OpenEMR\Modules\OmniSyn\Settings\SettingsRepository;
use OpenEMR\Modules\OmniSyn\SystemClock;
use OpenEMR\Modules\OmniSyn\Web\PrintController;
use OpenEMR\Modules\OmniSyn\Web\SettingsController;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ControllerRig;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeEnvReader;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeHttpClient;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\InMemorySettingsRepository;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\InMemorySettingsStore;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\PrefixCrypto;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\PrintRig;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\SpyLogger;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\StubTwig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;

#[Group('isolated')]
#[Group('omnisyn')]
final class ModuleAssetUrlCompositionTest extends TestCase
{
    private const MODULE_PATH = '/interface/modules/custom_modules/oe-module-omnisyn/public/';

    /** @var array<string, mixed> */
    private array $savedGlobals = [];

    protected function setUp(): void
    {
        $globals = OEGlobalsBag::getInstance();
        foreach (['webroot', 'v_js_includes', 'kernel', 'fileroot'] as $key) {
            $this->savedGlobals[$key] = $globals->has($key) ? $globals->get($key) : null;
        }
    }

    protected function tearDown(): void
    {
        $globals = OEGlobalsBag::getInstance();
        foreach ($this->savedGlobals as $key => $value) {
            if ($value === null) {
                $globals->remove($key);
            } else {
                $globals->set($key, $value);
            }
        }
    }

    private static function hashOf(string $relative): string
    {
        $content = file_get_contents(dirname(__DIR__, 5) . '/interface/modules/custom_modules/oe-module-omnisyn/public/' . $relative);
        self::assertIsString($content, $relative);
        return substr(hash('sha256', $content), 0, 12);
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function inputProvider(): array
    {
        return [
            'no webroot' => ['', '83'],
            'prefix and encoded counter' => ['/openemr', '8 3'],
        ];
    }

    private function inputs(string $webroot, string $counter): void
    {
        $globals = OEGlobalsBag::getInstance();
        $globals->set('webroot', $webroot);
        $globals->set('v_js_includes', $counter);
        // With a Kernel present the web root comes from it, so the Kernel is the one that carries the test value.
        $root = dirname(__DIR__, 5);
        $globals->set('fileroot', $root);
        $globals->set('kernel', new Kernel($root, $webroot));
    }

    private function inject(ServiceFactory $factory, string $property, mixed $value): void
    {
        (new \ReflectionProperty($factory, $property))->setValue($factory, $value);
    }

    private function factory(?FakeEnvReader $env = null, ?AssetVersioner $assets = null): ServiceFactory
    {
        return new ServiceFactory(null, new SystemClock(), $env ?? new FakeEnvReader(), $assets);
    }

    private function privateValue(object $object, string $property): mixed
    {
        return (new \ReflectionProperty($object, $property))->getValue($object);
    }

    /** The unescaped value of the one attribute the markup carries for the given tag. */
    private function attributeOf(string $html, string $tag, string $attribute): string
    {
        $found = preg_match_all('/<' . $tag . '\b[^>]*\b' . $attribute . '="([^"]*)"/', $html, $matches);
        $this->assertGreaterThan(0, $found, 'no <' . $tag . ' ' . $attribute . '> in the markup');
        return html_entity_decode($matches[1][0], ENT_QUOTES | ENT_HTML5);
    }

    private function printUrlFromFactory(PrintRig $print, ?AssetVersioner $assets = null): string
    {
        $factory = $this->factory(null, $assets);
        $this->inject($factory, 'settings', (new InMemorySettingsRepository())->load());
        $this->inject($factory, 'gate', $print->rig->gate);
        $this->inject($factory, 'client', $print->rig->client);
        $this->inject($factory, 'twig', $print->rig->twig);
        $url = $this->privateValue($factory->printController(), 'stylesheetUrl');
        $this->assertIsString($url);
        return $url;
    }

    /** The real PrintController wiring of PrintRig, but with the given stylesheet URL. */
    private function printHtml(PrintRig $print, string $url): string
    {
        $controller = new PrintController(
            $print->rig->guard,
            $print->rig->gate,
            $print->rig->actingUsers,
            $print->rig->encounters,
            $print->rig->refs,
            $print->rig->client,
            $print->rig->tokens,
            $print->names,
            $print->facilities,
            $print->billing,
            $print->auditor,
            $print->rig->twig,
            $print->rig->h->clock,
            $url,
            $print->nameAccess,
            $print->refusals,
        );
        $print->rig->h->http->enqueue(FakeHttpClient::json(200, $print->rig->claim('CLEARED')));
        $response = $controller->handle($print->rig->post(['action' => 'print', 'claim_ref' => ControllerRig::CLAIM_REF]));
        $this->assertSame(200, $response->getStatusCode());
        return $print->html($response);
    }

    #[Test]
    #[DataProvider('inputProvider')]
    public function thePrintStylesheetUrlCarriesHashAndCounter(string $webroot, string $counter): void
    {
        $this->inputs($webroot, $counter);
        $print = new PrintRig($this);
        $expected = $webroot . self::MODULE_PATH . 'css/omnisyn-print.css?h=' . self::hashOf('css/omnisyn-print.css') . '&v=' . rawurlencode($counter);

        $url = $this->printUrlFromFactory($print);

        $this->assertSame($expected, $url);
        $this->assertSame(1, substr_count($url, '?'));
        $this->assertSame($expected, $this->attributeOf($this->printHtml($print, $url), 'link', 'href'));
    }

    #[Test]
    #[DataProvider('inputProvider')]
    public function theDemoLoginScriptUrlCarriesHashAndCounter(string $webroot, string $counter): void
    {
        $this->inputs($webroot, $counter);
        $closure = $this->demoUrlClosureFromFactory();
        $expected = $webroot . self::MODULE_PATH . 'js/omnisyn-demo-login.js?h=' . self::hashOf('js/omnisyn-demo-login.js') . '&v=' . rawurlencode($counter);

        $url = $closure();

        $this->assertSame($expected, $url);
        $this->assertSame(1, substr_count($url, '?'));
        $this->assertSame($expected, $this->attributeOf($this->pickerHtml($url), 'script', 'src'));
    }

    /** The script URL closure of the listener the real factory registers on the login page event. */
    private function demoUrlClosureFromFactory(?AssetVersioner $assets = null): \Closure
    {
        $dispatcher = new EventDispatcher();
        $this->factory(new FakeEnvReader(['SEED_DEMO' => '1', 'DEMO_LOGIN_PICKER' => '1']), $assets)->demoLoginPicker($dispatcher);
        $listeners = $dispatcher->getListeners(TemplatePageEvent::RENDER_EVENT);
        $this->assertCount(1, $listeners);
        $listener = $listeners[0];
        $this->assertInstanceOf(\Closure::class, $listener);
        $owner = (new \ReflectionFunction($listener))->getClosureThis();
        $this->assertInstanceOf(DemoLoginPickerListener::class, $owner);
        $closure = $this->privateValue($owner, 'scriptUrl');
        $this->assertInstanceOf(\Closure::class, $closure);
        return $closure;
    }

    private function pickerHtml(string $scriptUrl): string
    {
        $twig = StubTwig::create();
        $twig->setLoader(new ChainLoader([
            new ArrayLoader(['base.html.twig' => '{% block post_content %}{% endblock %}']),
            $twig->getLoader(),
        ]));
        return $twig->render('login/demo_picker.html.twig', [
            'omnisynBaseLayout' => 'base.html.twig',
            'omnisynDemoLogin' => new DemoLoginView([], false, null, $scriptUrl),
        ]);
    }

    /**
     * The asset version the composition root hands to the settings controller. The page itself is rendered by a
     * controller built like the one in SettingsControllerTest, because the factory's group-title lookup needs a database.
     */
    private function settingsVersionFromFactory(?AssetVersioner $assets = null): string
    {
        $factory = $this->factory(null, $assets);
        $this->inject($factory, 'settingsRepository', new SettingsRepository(new PrefixCrypto(), 'default', new InMemorySettingsStore(), new SpyLogger()));
        $this->inject($factory, 'gate', new Support\FakeAccessGate());
        $this->inject($factory, 'twig', StubTwig::create());
        $version = $this->privateValue($factory->settingsController(), 'assetVersion');
        $this->assertIsString($version);
        return $version;
    }

    private function settingsHtml(string $assetVersion): string
    {
        $controller = new SettingsController(
            new Support\FakeAccessGate(),
            new InMemorySettingsRepository(),
            new Support\InMemoryOutboxRepository(),
            StubTwig::create(),
            static fn (): array => ['Clerks'],
            $assetVersion,
        );
        return (string) $controller->handle(Request::create('/settings.php', 'GET'))->getContent();
    }

    #[Test]
    #[DataProvider('inputProvider')]
    public function theSettingsScriptVersionIsTheFileHash(string $webroot, string $counter): void
    {
        $this->inputs($webroot, $counter);
        $hash = self::hashOf('js/omnisyn-settings.js');

        $this->assertSame($hash, $this->settingsVersionFromFactory());
        $html = $this->settingsHtml($hash);
        $this->assertStringContainsString('js/omnisyn-settings.js?v=' . $hash . '"', $html);
        $this->assertStringNotContainsString('js/omnisyn-settings.js?v=' . rawurlencode($counter), $html);
        $this->assertSame(1, substr_count($this->attributeOf($html, 'script', 'src'), '?'));
    }

    /**
     * Fallback when the file cannot be read: the real factory gets a versioner over a module directory that does not
     * have the files, so every URL falls back to the build counter alone and the pages still render.
     */
    #[Test]
    #[DataProvider('inputProvider')]
    public function anUnreadableAssetFallsBackToTheBuildCounterThroughTheRealFactory(string $webroot, string $counter): void
    {
        $this->inputs($webroot, $counter);
        $logger = new SpyLogger();
        $versioner = new AssetVersioner('/nonexistent/public', $logger);
        $encoded = rawurlencode($counter);

        $printUrl = $this->printUrlFromFactory(new PrintRig($this), $versioner);
        $this->assertSame($webroot . self::MODULE_PATH . 'css/omnisyn-print.css?v=' . $encoded, $printUrl);
        $this->assertStringNotContainsString('h=', $printUrl);
        $this->assertSame($printUrl, $this->attributeOf($this->printHtml(new PrintRig($this), $printUrl), 'link', 'href'));

        $demoUrl = ($this->demoUrlClosureFromFactory($versioner))();
        $this->assertSame($webroot . self::MODULE_PATH . 'js/omnisyn-demo-login.js?v=' . $encoded, $demoUrl);
        $this->assertStringNotContainsString('h=', $demoUrl);
        $this->assertSame($demoUrl, $this->attributeOf($this->pickerHtml($demoUrl), 'script', 'src'));

        $settingsVersion = $this->settingsVersionFromFactory($versioner);
        $this->assertSame($counter, $settingsVersion);
        $settingsHtml = $this->settingsHtml($settingsVersion);
        $this->assertStringContainsString('js/omnisyn-settings.js?v=' . $encoded . '"', $settingsHtml);
        $this->assertSame(1, substr_count($this->attributeOf($settingsHtml, 'script', 'src'), '?'));

        $files = array_map(static fn (array $record): mixed => $record['context']['file'] ?? null, $logger->records);
        $this->assertSame(['css/omnisyn-print.css', 'js/omnisyn-demo-login.js', 'js/omnisyn-settings.js'], $files);
        $this->assertSame(['warning', 'warning', 'warning'], array_map(static fn (array $record): string => $record['level'], $logger->records));
    }

    #[Test]
    #[DataProvider('inputProvider')]
    public function aVersionerOverTheRealPublicDirectoryGivesTheSameUrlsAsTheDefaultOne(string $webroot, string $counter): void
    {
        $this->inputs($webroot, $counter);
        $real = new AssetVersioner(dirname(__DIR__, 5) . '/interface/modules/custom_modules/oe-module-omnisyn/public', new SpyLogger());

        $this->assertSame(
            $this->printUrlFromFactory(new PrintRig($this)),
            $this->printUrlFromFactory(new PrintRig($this), $real),
        );
        $this->assertSame(($this->demoUrlClosureFromFactory())(), ($this->demoUrlClosureFromFactory($real))());
        $this->assertSame(self::hashOf('js/omnisyn-settings.js'), $this->settingsVersionFromFactory($real));
    }
}
