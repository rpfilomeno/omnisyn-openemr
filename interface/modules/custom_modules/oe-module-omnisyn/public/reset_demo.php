<?php

/**
 * Thin entry point for the "Reset demo" endpoint (POST only). All logic lives in the controller.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Core\ModulesClassLoader;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Modules\OmniSyn\ServiceFactory;

require_once dirname(__FILE__, 5) . '/globals.php';

$classLoader = new ModulesClassLoader(OEGlobalsBag::getInstance()->getProjectDir());
$classLoader->registerNamespaceIfNotExists('OpenEMR\\Modules\\OmniSyn\\', dirname(__DIR__) . '/src');

(new ServiceFactory())->demoResetController()->handle(CurrentRequest::get())->send();
exit;
