<?php

/**
 * Background service bootstrap: registers the module namespace and defines the namespaced function
 * OpenEMR\Modules\OmniSyn\run_outbox_task named in background_services.function. A function is used because the
 * runner of a deployed image tests function_exists(), which is false for a "Class::method" string, while this
 * repo's runner tests is_callable().
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn;

use OpenEMR\Core\ModulesClassLoader;
use OpenEMR\Core\OEGlobalsBag;

// Only the background service runner has OpenEMR loaded. A direct web request to this file
// has no autoloader, so it returns without output instead of failing with a path in the error.
if (!class_exists(ModulesClassLoader::class) || !class_exists(OEGlobalsBag::class)) {
    return;
}

$omnisynClassLoader = new ModulesClassLoader(OEGlobalsBag::getInstance()->getProjectDir());
$omnisynClassLoader->registerNamespaceIfNotExists('OpenEMR\\Modules\\OmniSyn\\', dirname(__DIR__) . '/src');

if (!function_exists(__NAMESPACE__ . '\\run_outbox_task')) {
    function run_outbox_task(): void
    {
        OutboxTask::run();
    }
}
