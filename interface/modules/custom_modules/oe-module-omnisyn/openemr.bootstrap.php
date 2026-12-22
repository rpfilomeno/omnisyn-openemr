<?php

/**
 * Module bootstrap, loaded by the OpenEMR module loader when the module is enabled.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Crypto\CryptoGenException;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Modules\OmniSyn\Assets\AssetVersioner;

/**
 * @var \OpenEMR\Core\ModulesClassLoader $classLoader Injected by the OpenEMR module loader.
 * @var \Symfony\Component\EventDispatcher\EventDispatcherInterface $eventDispatcher Injected by the OpenEMR module loader.
 */

$classLoader->registerNamespaceIfNotExists('OpenEMR\\Modules\\OmniSyn\\', __DIR__ . DIRECTORY_SEPARATOR . 'src');

// One versioner per request: Bootstrap and the factory share it, so each asset is read and warned about once.
$omnisynAssets = new AssetVersioner(__DIR__ . '/public', ServiceContainer::getLogger());

try {
    $omnisynEnabled = (new ServiceFactory(assets: $omnisynAssets))->settings()->enabled;
} catch (SqlQueryException | CryptoGenException | \RuntimeException | \Random\RandomException $e) {
    // Sanctioned catch-log-continue: specific types only, the module fails closed to disabled, and the cause is logged.
    // Missing tables, a failing key store, no randomness for the first salt or unreadable settings must not take every page down: treat the module as off.
    ServiceContainer::getLogger()->error('OmniSyn settings could not be read; the module is treated as disabled', [
        'exception' => $e,
    ]);
    StartupStatus::markFailed();
    $omnisynEnabled = false;
}

$bootstrap = new Bootstrap(
    $eventDispatcher,
    $omnisynEnabled,
    CurrentRequest::get(...),
    $omnisynAssets,
);
$bootstrap->subscribeToEvents();

// The login page picker is independent of the settings above: it registers only when the environment asks for it.
(new ServiceFactory(assets: $omnisynAssets))->demoLoginPicker($eventDispatcher);
