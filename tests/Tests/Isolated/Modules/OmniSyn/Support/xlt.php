<?php

/**
 * Identity label helper declared in the OmniSyn module namespace, so unqualified xlt() calls in module classes
 * resolve here and never reach the global translation layer in the isolated suite. It declares no test classes.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn {
    if (!function_exists('OpenEMR\Modules\OmniSyn\xlt')) {
        function xlt(string $label): string
        {
            return $label;
        }
    }
}
