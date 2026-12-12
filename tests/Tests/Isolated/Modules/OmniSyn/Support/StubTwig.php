<?php

/**
 * Twig environment for the settings and denied templates. setupHeader() is a no-op and the filters only escape.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

final class StubTwig
{
    public static function create(): Environment
    {
        $env = new Environment(new FilesystemLoader(TwigFactory::templatesDir()), ['autoescape' => false]);
        $escape = static fn (mixed $value): string => htmlspecialchars(is_scalar($value) ? (string) $value : '', ENT_QUOTES | ENT_SUBSTITUTE);
        foreach (['xlt', 'xla', 'text', 'attr'] as $name) {
            $env->addFilter(new TwigFilter($name, $escape));
        }
        $env->addFilter(new TwigFilter('attr_url', static fn (mixed $value): string => rawurlencode(is_scalar($value) ? (string) $value : '')));
        $env->addFunction(new TwigFunction('setupHeader', static fn (): string => ''));
        return $env;
    }
}
