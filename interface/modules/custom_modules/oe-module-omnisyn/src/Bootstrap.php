<?php

/**
 * Registers the fee sheet script and style hooks when the module is enabled and configured.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn;

use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Core\ScriptFilterEvent;
use OpenEMR\Events\Core\StyleFilterEvent;
use OpenEMR\Menu\MenuEvent;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final readonly class Bootstrap
{
    public const MODULE_DIRECTORY = 'oe-module-omnisyn';
    private const MODULES_MENU_ID = 'modimg';
    private const MENU_ENTRY_ID = 'omnisyn_settings';
    private const FEE_SHEET_SUFFIX = '/forms/fee_sheet/new.php';

    public function __construct(
        private EventDispatcherInterface $dispatcher,
        private bool $enabled,
    ) {
    }

    /**
     * With the kill switch off no listener is registered: no script, no style, no button.
     * The enabled flag is read once by the composition root, so this class needs no database.
     * The script is registered for every user while the module is on. Who may use the check is
     * enforced by the server endpoints, and the script stays silent for a user the endpoint refuses.
     */
    public function subscribeToEvents(): void
    {
        // The menu link is registered even while the check is off: an admin needs it to turn the check on.
        $this->dispatcher->addListener(MenuEvent::MENU_UPDATE, $this->addMenuItem(...));
        if (!$this->enabled) {
            return;
        }
        $this->dispatcher->addListener(ScriptFilterEvent::EVENT_NAME, $this->addScript(...));
        $this->dispatcher->addListener(StyleFilterEvent::EVENT_NAME, $this->addStyle(...));
    }

    public function addScript(ScriptFilterEvent $event): void
    {
        if (!$this->isFeeSheet($event->getContextArgument(ScriptFilterEvent::CONTEXT_ARGUMENT_SCRIPT_NAME))) {
            return;
        }
        $scripts = $event->getScripts();
        $scripts[] = $this->publicPath() . 'js/omnisyn-fee-sheet.js' . $this->cacheBuster();
        $event->setScripts($scripts);
    }

    public function addStyle(StyleFilterEvent $event): void
    {
        if (!$this->isFeeSheet($event->getContextArgument(StyleFilterEvent::CONTEXT_ARGUMENT_SCRIPT_NAME))) {
            return;
        }
        $styles = $event->getStyles();
        $styles[] = $this->publicPath() . 'css/omnisyn.css' . $this->cacheBuster();
        $event->setStyles($styles);
    }

    /**
     * Adds the settings link under the Modules menu. The same admin / manage_modules check guards the page itself.
     */
    public function addMenuItem(MenuEvent $event): MenuEvent
    {
        $menu = $event->getMenu();
        foreach ($menu as $item) {
            if (!$item instanceof \stdClass || ($item->menu_id ?? null) !== self::MODULES_MENU_ID) {
                continue;
            }
            $entry = new \stdClass();
            $entry->requirement = 0;
            $entry->target = 'mod';
            $entry->menu_id = self::MENU_ENTRY_ID;
            $entry->label = xlt('OmniSyn Settings');
            $entry->url = '/interface/modules/custom_modules/' . self::MODULE_DIRECTORY . '/public/settings.php';
            $entry->children = [];
            $entry->acl_req = ['admin', 'manage_modules'];
            $entry->global_req = [];
            $children = $item->children ?? [];
            $item->children = is_array($children) ? [...$children, $entry] : [$entry];
            break;
        }
        $event->setMenu($menu);
        return $event;
    }

    private function isFeeSheet(mixed $scriptName): bool
    {
        return is_string($scriptName) && str_ends_with($scriptName, self::FEE_SHEET_SUFFIX);
    }

    /**
     * Same version string the core asset helpers append, so a changed file is re-fetched.
     * The module safelist strips the query before it checks the path.
     */
    private function cacheBuster(): string
    {
        return '?v=' . rawurlencode(OEGlobalsBag::getInstance()->getString('v_js_includes'));
    }

    private function publicPath(): string
    {
        return OEGlobalsBag::getInstance()->getWebRoot() . '/interface/modules/custom_modules/' . self::MODULE_DIRECTORY . '/public/';
    }
}
