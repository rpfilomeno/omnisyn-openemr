<?php

/**
 * Renders the toolbar through a strict-escaping Twig environment whose translation filters mark every string they touch.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use OpenEMR\Modules\OmniSyn\Web\ResultPresenter;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

final class ToolbarTwig
{
    /**
     * The translation filters are deliberately not declared safe, so Twig escapes their output: a template that reaches
     * around the escaping (raw, autoescape off) shows a hostile string unescaped.
     *
     * @param string|null $translated when set, every translated string becomes this text instead of a marked copy
     */
    public static function env(?string $translated = null): Environment
    {
        $env = new Environment(new FilesystemLoader(TwigFactory::templatesDir()), ['autoescape' => 'html', 'strict_variables' => false]);
        $mark = static fn (mixed $value): string => $translated ?? '[[T:' . (is_scalar($value) ? (string) $value : '') . ']]';
        $plain = static fn (mixed $value): string => is_scalar($value) ? (string) $value : '';
        foreach (['xlt', 'xla', 'xlj', 'xl'] as $name) {
            $env->addFilter(new TwigFilter($name, $mark));
        }
        foreach (['text', 'attr', 'js_escape', 'attr_js', 'attr_url', 'url', 'js_url'] as $name) {
            $env->addFilter(new TwigFilter($name, $plain));
        }
        $env->registerUndefinedFilterCallback(static fn (string $name): TwigFilter => new TwigFilter($name, $plain));
        $env->registerUndefinedFunctionCallback(static fn (string $name): TwigFunction => new TwigFunction($name, static fn (): string => ''));
        return $env;
    }

    public static function render(?string $translated = null): string
    {
        return (new ResultPresenter(self::env($translated)))->toolbar();
    }
}
