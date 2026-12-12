<?php

/**
 * Background service bootstrap: registers the module namespace so the
 * handler named in background_services.function (OutboxTask::run) can be
 * autoloaded by the background service runner.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

use OpenEMR\Core\ModulesClassLoader;
use OpenEMR\Core\OEGlobalsBag;

$omnisynClassLoader = new ModulesClassLoader(OEGlobalsBag::getInstance()->getProjectDir());
$omnisynClassLoader->registerNamespaceIfNotExists('OpenEMR\\Modules\\OmniSyn\\', dirname(__DIR__) . '/src');
