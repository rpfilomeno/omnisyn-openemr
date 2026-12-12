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

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\AbstractModuleActionListener;

class ModuleManagerListener extends AbstractModuleActionListener
{
    private const SERVICE_NAME = 'OmniSynOutbox';

    public function __construct()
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
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            UPDATE background_services SET active = ?
            WHERE name = ?
            SQL,
            [$active, self::SERVICE_NAME]
        );
        return $currentActionStatus;
    }
}
