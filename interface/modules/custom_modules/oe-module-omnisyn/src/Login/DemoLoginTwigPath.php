<?php

/**
 * Makes the module's login templates loadable under the omnisyn namespace.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Login;

use OpenEMR\Events\Core\TwigEnvironmentEvent;
use Twig\Loader\FilesystemLoader;

final readonly class DemoLoginTwigPath
{
    public const NAMESPACE = 'omnisyn';

    public function __construct(private string $templateDirectory)
    {
    }

    public function onTwigEnvironment(TwigEnvironmentEvent $event): void
    {
        $loader = $event->getTwigEnvironment()->getLoader();
        if ($loader instanceof FilesystemLoader) {
            $loader->addPath($this->templateDirectory, self::NAMESPACE);
        }
    }
}
