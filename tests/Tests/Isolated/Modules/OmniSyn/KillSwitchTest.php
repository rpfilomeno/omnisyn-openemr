<?php

/**
 * Kill switch: with the module disabled there are no listeners (no script, no badge) and no outbound calls.
 *
 * Covers plan acceptance criterion 9 and 2.13. The Bootstrap and controller collaborators are auto-wired,
 * see report assumptions.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';

use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Core\ScriptFilterEvent;
use OpenEMR\Events\Core\StyleFilterEvent;
use OpenEMR\Modules\OmniSyn\Bootstrap;
use OpenEMR\Modules\OmniSyn\Web\CheckController;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeHttpClient;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Fixtures;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Harness;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Probe;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

#[Group('isolated')]
#[Group('omnisyn')]
final class KillSwitchTest extends TestCase
{
    private function bootstrap(bool $enabled): EventDispatcher
    {
        $dispatcher = new EventDispatcher();
        $h = new Harness($this, ['enabled' => $enabled, 'killSwitch' => $enabled]);
        $h->wire->with($dispatcher);
        $bootstrap = $h->wire->make(Bootstrap::class);
        Probe::call($bootstrap, ['subscribeToEvents'], []);
        return $dispatcher;
    }

    /**
     * @param array<mixed> $items
     * @return list<string>
     */
    private function strings(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            $this->assertIsString($item);
            $out[] = $item;
        }
        return $out;
    }

    #[Test]
    public function disabledRegistersNoScriptOrStyleListener(): void
    {
        $dispatcher = $this->bootstrap(false);
        $this->assertCount(0, $dispatcher->getListeners(ScriptFilterEvent::EVENT_NAME));
        $this->assertCount(0, $dispatcher->getListeners(StyleFilterEvent::EVENT_NAME));
    }

    /**
     * Builds the event exactly as src/Core/Header.php does: basename for the script event's constructor
     * argument, the full script path in the context argument.
     */
    private function scriptEvent(string $scriptName, bool $withContext = true): ScriptFilterEvent
    {
        $event = new ScriptFilterEvent(basename($scriptName));
        if ($withContext) {
            $event->setContextArgument(ScriptFilterEvent::CONTEXT_ARGUMENT_SCRIPT_NAME, $scriptName);
        }
        return $event;
    }

    private function styleEvent(string $scriptName, bool $withContext = true): StyleFilterEvent
    {
        $event = new StyleFilterEvent($scriptName);
        if ($withContext) {
            $event->setContextArgument(StyleFilterEvent::CONTEXT_ARGUMENT_SCRIPT_NAME, $scriptName);
        }
        return $event;
    }

    /**
     * ScriptFilterEvent::setScripts only keeps files that exist under the real modules tree, resolved from the
     * project dir and web root globals, so those are pointed at this checkout for the duration of a test.
     *
     * @param callable(): void $body
     */
    private function withModuleFilesystem(callable $body): void
    {
        $globals = OEGlobalsBag::getInstance();
        $saved = [];
        foreach (['fileroot', 'webroot'] as $key) {
            $saved[$key] = $globals->has($key) ? $globals->get($key) : null;
        }
        $globals->set('fileroot', dirname(__DIR__, 5));
        $globals->set('webroot', '');
        try {
            $body();
        } finally {
            foreach ($saved as $key => $value) {
                if ($value === null) {
                    $globals->remove($key);
                } else {
                    $globals->set($key, $value);
                }
            }
        }
    }

    #[Test]
    public function enabledInjectsTheScriptAndStyleOnlyOnTheFeeSheetPage(): void
    {
        $this->withModuleFilesystem(function (): void {
            $dispatcher = $this->bootstrap(true);
            $this->assertNotCount(0, $dispatcher->getListeners(ScriptFilterEvent::EVENT_NAME));

            $feeSheet = $this->scriptEvent('/interface/forms/fee_sheet/new.php');
            $dispatcher->dispatch($feeSheet, ScriptFilterEvent::EVENT_NAME);
            $other = $this->scriptEvent('/interface/patient_file/summary/demographics.php');
            $dispatcher->dispatch($other, ScriptFilterEvent::EVENT_NAME);

            $this->assertSame([], $other->getScripts(), 'no script on any other page');
            $joined = implode(' ', $this->strings($feeSheet->getScripts()));
            $this->assertStringContainsString('omnisyn-fee-sheet.js', $joined);
            $this->assertStringContainsString('oe-module-omnisyn', $joined);

            $styles = $this->styleEvent('/interface/forms/fee_sheet/new.php');
            $dispatcher->dispatch($styles, StyleFilterEvent::EVENT_NAME);
            $otherStyles = $this->styleEvent('/interface/main/main_screen.php');
            $dispatcher->dispatch($otherStyles, StyleFilterEvent::EVENT_NAME);
            $this->assertStringContainsString('omnisyn.css', implode(' ', $this->strings($styles->getStyles())));
            $this->assertSame([], $otherStyles->getStyles());
        });
    }

    #[Test]
    public function nothingIsInjectedWhenTheScriptNameContextArgumentIsMissing(): void
    {
        $this->withModuleFilesystem(function (): void {
            $dispatcher = $this->bootstrap(true);

            $script = $this->scriptEvent('/interface/forms/fee_sheet/new.php', false);
            $dispatcher->dispatch($script, ScriptFilterEvent::EVENT_NAME);
            $style = $this->styleEvent('/interface/forms/fee_sheet/new.php', false);
            $dispatcher->dispatch($style, StyleFilterEvent::EVENT_NAME);

            $this->assertSame([], $script->getScripts());
            $this->assertSame([], $style->getStyles());
        });
    }

    #[Test]
    public function aDisabledCheckControllerSendsNoRequestAtAll(): void
    {
        $h = new Harness($this, ['enabled' => false, 'killSwitch' => false]);
        $h->http->setDefault(FakeHttpClient::json(200, Fixtures::claim()));
        $controller = $h->wire->make(CheckController::class);

        $request = Request::create('/interface/modules/custom_modules/oe-module-omnisyn/public/check.php', 'POST', ['pid' => '1', 'encounter' => '1', 'bill' => []]);
        $method = null;
        foreach (['handle', '__invoke', 'check', 'execute', 'run'] as $candidate) {
            if (method_exists($controller, $candidate)) {
                $method = $candidate;
                break;
            }
        }
        $this->assertNotNull($method, 'CheckController exposes none of handle/__invoke/check/execute/run');
        $response = $h->wire->invoke($controller, (string) $method, [$request]);

        $this->assertSame(0, $h->http->count(), 'kill switch off: zero outbound requests');
        if ($response instanceof Response) {
            $this->assertContains($response->getStatusCode(), [403, 404], 'disabled answers 404 (or 403), never a check result');
        }
    }
}
