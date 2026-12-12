<?php

/**
 * Registers a PSR-4 autoloader for the OmniSyn module so the isolated suite can
 * load module classes without the module being installed or a database present.
 *
 * Required once by every OmniSyn test file. It declares no classes.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

(static function (): void {
    static $registered = false;
    if ($registered) {
        return;
    }
    $registered = true;

    $moduleSrc = dirname(__DIR__, 6) . '/interface/modules/custom_modules/oe-module-omnisyn/src/';
    spl_autoload_register(static function (string $class) use ($moduleSrc): void {
        $prefix = 'OpenEMR\\Modules\\OmniSyn\\';
        if (!str_starts_with($class, $prefix)) {
            return;
        }
        $file = $moduleSrc . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    });
})();
