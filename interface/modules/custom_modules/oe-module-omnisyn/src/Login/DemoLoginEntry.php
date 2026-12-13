<?php

/**
 * One demo account offered in the login dropdown.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Login;

final readonly class DemoLoginEntry
{
    public function __construct(
        public string $username,
        public string $label,
    ) {
    }
}
