<?php

/**
 * Plan omnisyn-asset-cache-bust, criteria 9, 10 and 14: the fee sheet script and style URLs carry the file content hash.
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
use OpenEMR\Events\Core\ScriptFilterEvent;
use OpenEMR\Events\Core\StyleFilterEvent;
use OpenEMR\Menu\MenuEvent;
use OpenEMR\Modules\OmniSyn\Assets\AssetVersioner;
use OpenEMR\Modules\OmniSyn\Bootstrap;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\SpyLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

#[Group('isolated')]
#[Group('omnisyn')]
final class FeeSheetAssetHashTest extends TestCase
{
    private const FEE_SHEET = '/interface/forms/fee_sheet/new.php';
    private const OTHER = '/interface/patient_file/summary/demographics.php';
    private const MODULE_PATH = '/interface/modules/custom_modules/oe-module-omnisyn/public/';

    /** @var array<string, mixed> */
    private array $savedGlobals = [];

    protected function setUp(): void
    {
        $globals = OEGlobalsBag::getInstance();
        foreach (['fileroot', 'webroot', 'kernel'] as $key) {
            $this->savedGlobals[$key] = $globals->has($key) ? $globals->get($key) : null;
        }
        // The event setters keep only files that exist under the project's module tree, so the root must be real.
        $globals->set('fileroot', dirname(__DIR__, 5));
        $this->useWebRoot('');
    }

    /** With a Kernel present (another test may have left one) the web root comes from it. */
    private function useWebRoot(string $webroot): void
    {
        $globals = OEGlobalsBag::getInstance();
        $globals->set('webroot', $webroot);
        $globals->set('kernel', new Kernel(dirname(__DIR__, 5), $webroot));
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

    /**
     * A module file that survives the event's local-file safelist, for the "entries already there" cases.
     */
    private static function existing(string $webroot, string $relative): string
    {
        return $webroot . self::MODULE_PATH . $relative;
    }

    private static function publicDir(): string
    {
        return dirname(__DIR__, 5) . '/interface/modules/custom_modules/oe-module-omnisyn/public';
    }

    /** Computed from the real file, never typed in. */
    private static function hashOf(string $relative): string
    {
        $content = file_get_contents(self::publicDir() . '/' . $relative);
        self::assertIsString($content, $relative);
        return substr(hash('sha256', $content), 0, 12);
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function webrootProvider(): array
    {
        return ['no webroot' => [''], 'deployment prefix' => ['/openemr']];
    }

    /**
     * @param list<string> $existing
     * @return list<string>
     */
    private function script(Bootstrap $bootstrap, string $scriptName, array $existing = []): array
    {
        $event = new ScriptFilterEvent(basename($scriptName));
        $event->setContextArgument(ScriptFilterEvent::CONTEXT_ARGUMENT_SCRIPT_NAME, $scriptName);
        $event->setScripts($existing);
        $bootstrap->addScript($event);
        return array_values(array_filter($event->getScripts(), is_string(...)));
    }

    /**
     * @param list<string> $existing
     * @return list<string>
     */
    private function style(Bootstrap $bootstrap, string $scriptName, array $existing = []): array
    {
        $event = new StyleFilterEvent($scriptName);
        $event->setContextArgument(StyleFilterEvent::CONTEXT_ARGUMENT_SCRIPT_NAME, $scriptName);
        $event->setStyles($existing);
        $bootstrap->addStyle($event);
        return array_values(array_filter($event->getStyles(), is_string(...)));
    }

    /** What core's Header does to every registered path. */
    private static function coreAppend(string $path, string $counter): string
    {
        return str_contains($path, '?') ? $path . '&v=' . $counter : $path . '?v=' . $counter;
    }

    #[Test]
    #[DataProvider('webrootProvider')]
    public function theScriptUrlCarriesTheContentHashAndIsLast(string $webroot): void
    {
        $this->useWebRoot($webroot);
        $before = [self::existing($webroot, 'js/omnisyn-settings.js'), self::existing($webroot, 'js/omnisyn-demo-login.js')];
        $scripts = $this->script(new Bootstrap(new EventDispatcher(), true), self::FEE_SHEET, $before);
        $expected = $webroot . self::MODULE_PATH . 'js/omnisyn-fee-sheet.js?h=' . self::hashOf('js/omnisyn-fee-sheet.js');
        $this->assertSame([...$before, $expected], $scripts);
    }

    #[Test]
    #[DataProvider('webrootProvider')]
    public function theStyleUrlCarriesTheContentHashAndIsLast(string $webroot): void
    {
        $this->useWebRoot($webroot);
        $before = [self::existing($webroot, 'css/omnisyn-print.css')];
        $styles = $this->style(new Bootstrap(new EventDispatcher(), true), self::FEE_SHEET, $before);
        $expected = $webroot . self::MODULE_PATH . 'css/omnisyn.css?h=' . self::hashOf('css/omnisyn.css');
        $this->assertSame([...$before, $expected], $styles);
    }

    #[Test]
    public function addsExactlyOneEntryOnAnEmptyEvent(): void
    {
        $this->useWebRoot('/openemr');
        $this->assertCount(1, $this->script(new Bootstrap(new EventDispatcher(), true), self::FEE_SHEET));
        $this->assertCount(1, $this->style(new Bootstrap(new EventDispatcher(), true), self::FEE_SHEET));
    }

    #[Test]
    public function aNonFeeSheetScriptNameAddsNothing(): void
    {
        $this->useWebRoot('/openemr');
        $bootstrap = new Bootstrap(new EventDispatcher(), true);
        $js = [self::existing('/openemr', 'js/omnisyn-settings.js')];
        $css = [self::existing('/openemr', 'css/omnisyn-print.css')];
        $this->assertSame($js, $this->script($bootstrap, self::OTHER, $js));
        $this->assertSame($css, $this->style($bootstrap, self::OTHER, $css));
        $this->assertSame([], $this->script($bootstrap, self::OTHER));
        $this->assertSame([], $this->style($bootstrap, self::OTHER));
    }

    #[Test]
    #[DataProvider('webrootProvider')]
    public function coresAppendRuleLeavesOneQuestionMarkOneHashAndOneVersion(string $webroot): void
    {
        $this->useWebRoot($webroot);
        $bootstrap = new Bootstrap(new EventDispatcher(), true);
        $entries = [
            $this->script($bootstrap, self::FEE_SHEET)[0],
            $this->style($bootstrap, self::FEE_SHEET)[0],
        ];
        foreach ($entries as $entry) {
            $this->assertSame(1, substr_count($entry, '?'), $entry);
            $this->assertStringNotContainsString('v=', $entry, 'core Header appends v, the module must not');
            $final = self::coreAppend($entry, '8 3');
            $this->assertSame(1, substr_count($final, '?'), $final);
            $this->assertSame(1, substr_count($final, 'h='), $final);
            $this->assertSame(1, substr_count($final, 'v='), $final);
            $this->assertMatchesRegularExpression('/\?h=[0-9a-f]{12}&v=8 3$/', $final);
        }
    }

    #[Test]
    public function aThreeArgumentBootstrapStillWorks(): void
    {
        $this->useWebRoot('');
        $bootstrap = new Bootstrap(new EventDispatcher(), true, null);
        $this->assertCount(1, $this->script($bootstrap, self::FEE_SHEET));
    }

    #[Test]
    public function withTheKillSwitchOffNoFeeSheetListenerIsAdded(): void
    {
        $dispatcher = new EventDispatcher();
        (new Bootstrap($dispatcher, false))->subscribeToEvents();
        $this->assertSame([], $dispatcher->getListeners(ScriptFilterEvent::EVENT_NAME));
        $this->assertSame([], $dispatcher->getListeners(StyleFilterEvent::EVENT_NAME));
        $this->assertCount(1, $dispatcher->getListeners(MenuEvent::MENU_UPDATE));
    }

    #[Test]
    public function withTheKillSwitchOnTheListenersAreRegistered(): void
    {
        $dispatcher = new EventDispatcher();
        (new Bootstrap($dispatcher, true))->subscribeToEvents();
        $this->assertCount(1, $dispatcher->getListeners(ScriptFilterEvent::EVENT_NAME));
        $this->assertCount(1, $dispatcher->getListeners(StyleFilterEvent::EVENT_NAME));
    }

    #[Test]
    public function aVersionerCanBeInjectedAndAnUnreadableFileLeavesTheUrlPlain(): void
    {
        $this->useWebRoot('/openemr');
        $logger = new SpyLogger();
        $versioner = new AssetVersioner('/nonexistent/public', $logger);
        $bootstrap = new Bootstrap(new EventDispatcher(), true, null, $versioner);
        $this->assertSame(
            ['/openemr' . self::MODULE_PATH . 'js/omnisyn-fee-sheet.js'],
            $this->script($bootstrap, self::FEE_SHEET),
        );
        $this->assertSame(
            ['/openemr' . self::MODULE_PATH . 'css/omnisyn.css'],
            $this->style($bootstrap, self::FEE_SHEET),
        );
        $this->assertCount(2, $logger->records);
    }

    #[Test]
    public function aVersionerRootedAtTheRealPublicDirectoryGivesTheSameUrlAsTheDefault(): void
    {
        $this->useWebRoot('');
        $injected = new Bootstrap(new EventDispatcher(), true, null, new AssetVersioner(self::publicDir(), new SpyLogger()));
        $default = new Bootstrap(new EventDispatcher(), true);
        $this->assertSame($this->script($default, self::FEE_SHEET), $this->script($injected, self::FEE_SHEET));
    }
}
