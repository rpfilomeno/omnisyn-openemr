<?php

/**
 * Provisioning step 4: the Modules menu gets an "OmniSyn Settings" link from a MenuEvent listener, whether or
 * not the check is enabled, and the core menu definition is not edited.
 *
 * Covers plan acceptance criterion 20 (criterion 21 is in ModuleStaticChecksTest, 22 is a manual stack check).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance;

require_once dirname(__DIR__) . '/Support/autoload.php';
require_once dirname(__DIR__) . '/Support/xlt.php';

use OpenEMR\Events\Core\ScriptFilterEvent;
use OpenEMR\Events\Core\StyleFilterEvent;
use OpenEMR\Menu\MenuEvent;
use OpenEMR\Modules\OmniSyn\Bootstrap;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Wire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class MenuEntryTest extends TestCase
{
    private const SETTINGS_URL = '/interface/modules/custom_modules/oe-module-omnisyn/public/settings.php';

    private function dispatcher(bool $enabled): EventDispatcher
    {
        $dispatcher = new EventDispatcher();
        $wire = new Wire($this);
        $wire->named(['enabled' => $enabled]);
        $wire->with($dispatcher);
        $bootstrap = $wire->make(Bootstrap::class);
        $bootstrap->subscribeToEvents();
        return $dispatcher;
    }

    /**
     * A menu shaped as the core builds it: json_decode of the menu file, so stdClass items.
     *
     * @return list<object>
     */
    private static function menu(bool $withModules = true): array
    {
        $items = [
            ['label' => 'Calendar', 'menu_id' => 'cal0', 'children' => [], 'requirement' => 0],
            ['label' => 'Finder', 'menu_id' => 'fin0', 'children' => [['label' => 'Patients', 'menu_id' => 'pat0', 'children' => []]], 'requirement' => 0],
        ];
        if ($withModules) {
            $items[] = [
                'label' => 'Modules',
                'menu_id' => 'modimg',
                'children' => [[
                    'label' => 'Manage Modules',
                    'menu_id' => 'adm0',
                    'target' => 'adm',
                    'url' => '/interface/modules/zend_modules/public/Installer',
                    'children' => [],
                    'requirement' => 0,
                    'acl_req' => ['admin', 'manage_modules'],
                ]],
                'requirement' => 0,
            ];
        }
        $items[] = ['label' => 'Reports', 'menu_id' => 'repimg', 'children' => [], 'requirement' => 0];
        $decoded = json_decode(json_encode($items, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        $out = [];
        foreach ($decoded as $item) {
            self::assertIsObject($item);
            $out[] = $item;
        }
        return $out;
    }

    /**
     * @param array<mixed> $menu
     * @return list<object> the children of the Modules item
     */
    private static function moduleChildren(array $menu): array
    {
        foreach ($menu as $item) {
            if (is_object($item) && ($item->menu_id ?? null) === 'modimg') {
                $children = $item->children ?? [];
                self::assertIsArray($children);
                $out = [];
                foreach ($children as $child) {
                    self::assertIsObject($child);
                    $out[] = $child;
                }
                return $out;
            }
        }
        self::fail('no Modules item in the menu');
    }

    /**
     * @return array<string, array{bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function enabledFlagProvider(): array
    {
        return ['check enabled' => [true], 'check disabled' => [false]];
    }

    #[Test]
    #[DataProvider('enabledFlagProvider')]
    public function theModulesItemGainsExactlyOneOmniSynSettingsChild(bool $enabled): void
    {
        $dispatcher = $this->dispatcher($enabled);
        $before = self::menu();

        $event = $dispatcher->dispatch(new MenuEvent($before), MenuEvent::MENU_UPDATE);

        $children = self::moduleChildren($event->getMenu());
        $this->assertCount(2, $children, 'Manage Modules plus one new child');
        $new = array_values(array_filter($children, static fn(object $child): bool => ($child->label ?? null) === 'OmniSyn Settings'));
        $this->assertCount(1, $new);
        $this->assertSame(self::SETTINGS_URL, $new[0]->url ?? null);
        $this->assertSame(['admin', 'manage_modules'], $new[0]->acl_req ?? null);
        $this->assertEmpty($new[0]->global_req ?? [], 'no global switch gates the entry');
        $this->assertSame('Manage Modules', $children[0]->label ?? null, 'the existing child is kept and stays first');
    }

    #[Test]
    #[DataProvider('enabledFlagProvider')]
    public function everyOtherMenuItemIsUnchanged(bool $enabled): void
    {
        $dispatcher = $this->dispatcher($enabled);

        $event = $dispatcher->dispatch(new MenuEvent(self::menu()), MenuEvent::MENU_UPDATE);

        $without = static fn(array $menu): array => array_values(array_filter($menu, static fn(mixed $item): bool => !is_object($item) || ($item->menu_id ?? null) !== 'modimg'));
        $this->assertEquals($without(self::menu()), $without($event->getMenu()));
        $this->assertCount(4, $event->getMenu(), 'no top-level item added or removed');
    }

    #[Test]
    #[DataProvider('enabledFlagProvider')]
    public function aMenuWithoutTheModulesItemIsReturnedUnchanged(bool $enabled): void
    {
        $dispatcher = $this->dispatcher($enabled);

        $event = $dispatcher->dispatch(new MenuEvent(self::menu(false)), MenuEvent::MENU_UPDATE);

        $this->assertEquals(self::menu(false), $event->getMenu());
    }

    #[Test]
    #[DataProvider('enabledFlagProvider')]
    public function dispatchingTwiceOnFreshMenusAddsOneChildEachTime(bool $enabled): void
    {
        $dispatcher = $this->dispatcher($enabled);

        foreach ([1, 2] as $round) {
            $event = $dispatcher->dispatch(new MenuEvent(self::menu()), MenuEvent::MENU_UPDATE);
                $this->assertCount(2, self::moduleChildren($event->getMenu()), 'round ' . $round);
        }
        $this->assertCount(1, $dispatcher->getListeners(MenuEvent::MENU_UPDATE), 'the listener is registered once');
    }

    #[Test]
    public function aDisabledModuleStillHasNoScriptOrStyleListener(): void
    {
        $dispatcher = $this->dispatcher(false);

        $this->assertCount(0, $dispatcher->getListeners(ScriptFilterEvent::EVENT_NAME));
        $this->assertCount(0, $dispatcher->getListeners(StyleFilterEvent::EVENT_NAME));
        $this->assertCount(1, $dispatcher->getListeners(MenuEvent::MENU_UPDATE));
    }

    #[Test]
    public function anEnabledModuleKeepsItsScriptAndStyleListeners(): void
    {
        $dispatcher = $this->dispatcher(true);

        $this->assertNotCount(0, $dispatcher->getListeners(ScriptFilterEvent::EVENT_NAME));
        $this->assertNotCount(0, $dispatcher->getListeners(StyleFilterEvent::EVENT_NAME));
        $this->assertCount(1, $dispatcher->getListeners(MenuEvent::MENU_UPDATE));
    }
}
