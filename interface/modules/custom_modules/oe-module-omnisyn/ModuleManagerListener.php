<?php

/**
 * Keeps the OmniSyn background service in step with the Module Manager actions.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Crypto\CryptoGenException;
use OpenEMR\Core\AbstractModuleActionListener;
use OpenEMR\Modules\OmniSyn\BackgroundServiceSwitch;
use OpenEMR\Modules\OmniSyn\Provision\Provisioner;
use OpenEMR\Modules\OmniSyn\ServiceFactory;

class ModuleManagerListener extends AbstractModuleActionListener
{
    /**
     * @param Provisioner|null $provisioner replaced in tests; the default is built from the live site on enable
     */
    public function __construct(private readonly ?Provisioner $provisioner = null)
    {
        parent::__construct();
    }

    /**
     * @param string $methodName
     * @param string|int $modId
     */
    public function moduleManagerAction($methodName, $modId, string $currentActionStatus = 'Success'): string
    {
        return match ($methodName) {
            'enable' => $this->setService(1, $currentActionStatus),
            'disable', 'unregister' => $this->setService(0, $currentActionStatus),
            default => $currentActionStatus,
        };
    }

    public static function getModuleNamespace(): string
    {
        return 'OpenEMR\\Modules\\OmniSyn\\';
    }

    public static function initListenerSelf(): ModuleManagerListener
    {
        return new self();
    }

    private function setService(int $active, string $currentActionStatus): string
    {
        (new BackgroundServiceSwitch())->set($active === 1);
        if ($active === 1) {
            $this->provisionSettings();
        }
        return $currentActionStatus;
    }

    /**
     * Applies the settings and layout steps when the provisioning variables are visible to the web process, which is
     * rare. It never changes the status of the enable action and never throws.
     */
    private function provisionSettings(): void
    {
        try {
            ($this->provisioner ?? (new ServiceFactory())->provisioner())->runSettings();
        } catch (CryptoGenException | \RuntimeException | \Random\RandomException $e) {
            // Sanctioned catch-log-continue: specific types only, the enable action itself already succeeded, and the
            // exception object is left out of the record because a trace can carry a secret as an argument.
            ServiceContainer::getLogger()->warning('OmniSyn settings provisioning could not run on enable', [
                'failure_class' => $e::class,
            ]);
        }
    }
}
