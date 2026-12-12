<?php

/**
 * Builds a Twig environment that resolves the OmniSyn module templates through OpenEMR's shared Twig environment.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Core\Kernel;
use OpenEMR\Core\OEGlobalsBag;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class TwigFactory
{
    public static function templatesDir(): string
    {
        return dirname(__DIR__, 6) . '/interface/modules/custom_modules/oe-module-omnisyn/templates';
    }

    public static function create(): Environment
    {
        $globals = OEGlobalsBag::getInstance();
        $globals->set('disable_translation', true);
        $fileroot = dirname(__DIR__, 6);
        $globals->set('fileroot', $fileroot);
        if (!$globals->has('date_display_format')) {
            $globals->set('date_display_format', 0);
        }
        if (!$globals->hasKernel()) {
            $globals->set('kernel', new Kernel($fileroot, ''));
        }
        $twig = ServiceContainer::getTwig();
        $loader = $twig->getLoader();
        if ($loader instanceof FilesystemLoader) {
            $loader->addPath(self::templatesDir());
        }
        return $twig;
    }
}
