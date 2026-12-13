<?php

/**
 * Adds the demo account dropdown to the login page through the page render event.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Login;

use OpenEMR\Events\Core\TemplatePageEvent;
use OpenEMR\Modules\OmniSyn\Provision\DemoPassword;
use OpenEMR\Modules\OmniSyn\Provision\EnvReader;

final readonly class DemoLoginPickerListener
{
    public const LOGIN_PAGE = 'login/login.php';
    public const TEMPLATE = '@omnisyn/login/demo_picker.html.twig';
    public const BASE_LAYOUT_VARIABLE = 'omnisynBaseLayout';
    public const VIEW_VARIABLE = 'omnisynDemoLogin';

    /**
     * @param \Closure(): string $scriptUrl evaluated when the page is rendered, not when the listener is built
     */
    public function __construct(
        private DemoLoginMode $mode,
        private DemoLoginUserProvider $users,
        private EnvReader $env,
        private \Closure $scriptUrl,
    ) {
    }

    public function onTemplatePage(TemplatePageEvent $event): void
    {
        if ($this->mode === DemoLoginMode::Off || $event->getPageName() !== self::LOGIN_PAGE) {
            return;
        }
        $layout = $event->getTwigTemplate();
        if ($layout === '') {
            return;
        }
        $entries = $this->users->available();
        if ($entries === []) {
            return;
        }
        $prefill = $this->mode === DemoLoginMode::Prefill;
        $view = new DemoLoginView(
            $entries,
            $prefill,
            // Read only in prefill mode: otherwise the password never reaches the web process's page.
            $prefill ? DemoPassword::resolve($this->env) : null,
            ($this->scriptUrl)(),
        );
        $event->setTwigVariables([
            self::BASE_LAYOUT_VARIABLE => $layout,
            self::VIEW_VARIABLE => $view,
        ]);
        $event->setTwigTemplate(self::TEMPLATE);
    }
}
