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
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final readonly class Bootstrap
{
    public const MODULE_DIRECTORY = 'oe-module-omnisyn';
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
