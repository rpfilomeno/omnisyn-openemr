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
use OpenEMR\Modules\OmniSyn\Assets\AssetVersioner;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;

final readonly class Bootstrap
{
    public const MODULE_DIRECTORY = 'oe-module-omnisyn';
    private const MODULES_MENU_ID = 'modimg';
    private const MENU_ENTRY_ID = 'omnisyn_settings';
    private const FEE_SHEET_SUFFIX = '/forms/fee_sheet/new.php';
    private const LOAD_FORM_SUFFIX = '/patient_file/encounter/load_form.php';
    private const FEE_SHEET_FORM_NAME = 'fee_sheet';

    private AssetVersioner $assets;

    public function __construct(
        private EventDispatcherInterface $dispatcher,
        private bool $enabled,
        /** @var (\Closure(): Request)|null $request Read at event time, never at construction. */
        private ?\Closure $request = null,
        ?AssetVersioner $assets = null,
    ) {
        $this->assets = $assets ?? new AssetVersioner(dirname(__DIR__) . '/public', new NullLogger());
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
        $scripts[] = $this->assets->versionedUrl(
            $this->publicPath() . 'js/omnisyn-fee-sheet.js',
            'js/omnisyn-fee-sheet.js',
        );
        $event->setScripts($scripts);
    }

    public function addStyle(StyleFilterEvent $event): void
    {
        if (!$this->isFeeSheet($event->getContextArgument(StyleFilterEvent::CONTEXT_ARGUMENT_SCRIPT_NAME))) {
            return;
        }
        $styles = $event->getStyles();
        $styles[] = $this->assets->versionedUrl(
            $this->publicPath() . 'css/omnisyn.css',
            'css/omnisyn.css',
        );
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

    /**
     * The fee sheet is served by two entry points: forms/fee_sheet/new.php directly (after a reload), and
     * the encounter form loader load_form.php?formname=fee_sheet (the menu link, first open).
     * Only the script name reaches the events, so the loader case reads formname from the injected request source.
     */
    private function isFeeSheet(mixed $scriptName): bool
    {
        if (!is_string($scriptName)) {
            return false;
        }
        if (str_ends_with($scriptName, self::FEE_SHEET_SUFFIX)) {
            return true;
        }
        // Without a request source the loader case cannot be told apart, so it fails closed.
        if ($this->request === null || !str_ends_with($scriptName, self::LOAD_FORM_SUFFIX)) {
            return false;
        }
        // all() never throws; getString() raises BadRequestException for formname[]=x, which would break the core page.
        $query = ($this->request)()->query->all();
        $formName = $query['formname'] ?? null;
        return is_string($formName) && $formName === self::FEE_SHEET_FORM_NAME;
    }

    private function publicPath(): string
    {
        return OEGlobalsBag::getInstance()->getWebRoot() . '/interface/modules/custom_modules/' . self::MODULE_DIRECTORY . '/public/';
    }
}
