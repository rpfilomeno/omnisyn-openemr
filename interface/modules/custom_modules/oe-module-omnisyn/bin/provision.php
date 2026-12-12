<?php

/**
 * Command line entry for the one-time OmniSyn setup from the environment. Run it as the web server user, for
 * example from a one-shot container: php bin/provision.php --site=default. It prints nothing and exits 0 on success
 * or skips, 1 when a step failed. A web request is ignored.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

use OpenEMR\Common\Command\RootCliGuard;
use OpenEMR\Core\ModulesClassLoader;
use OpenEMR\Modules\OmniSyn\ServiceFactory;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;

if (PHP_SAPI !== 'cli') {
    return;
}

$omnisynModuleRoot = dirname(__DIR__);
$omnisynFileRoot = dirname(__DIR__, 5);
require_once $omnisynFileRoot . '/vendor/autoload.php';

// Same guard as bin/console: the web user owns the site files, root must not create them.
RootCliGuard::assertNotRoot();

$omnisynInput = new ArgvInput(null, new InputDefinition([new InputOption('site', null, InputOption::VALUE_REQUIRED, 'Site id', 'default')]));
$omnisynSite = $omnisynInput->getOption('site');
if (!is_string($omnisynSite) || preg_match('/^[A-Za-z0-9_.-]+$/D', $omnisynSite) !== 1) {
    exit(1);
}

if (!is_dir($omnisynFileRoot . '/sites/' . $omnisynSite)) {
    exit(1);
}

// The one superglobal write, as in bin/console: globals.php reads the site id from the query before anything else
// and offers no other way in. The session stays read-only; the site id is written through SessionUtil.
// @phpstan-ignore openemr.forbiddenRequestGlobals (legacy bootstrap input: interface/globals.php reads $_GET['site'] directly, no Request seam exists before it runs)
$_GET['site'] = $omnisynSite;
$ignoreAuth = true;
require_once $omnisynFileRoot . '/interface/globals.php';

// The module may still be disabled, so its classes are not registered by the module loader yet.
(new ModulesClassLoader($omnisynFileRoot))->registerNamespaceIfNotExists('OpenEMR\\Modules\\OmniSyn\\', $omnisynModuleRoot . '/src');

exit((new ServiceFactory())->provisioner()->run()->hasFailed() ? 1 : 0);
