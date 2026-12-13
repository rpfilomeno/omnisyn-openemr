<?php

/**
 * Source of the demo accounts that exist on this site.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Login;

interface DemoLoginUserProvider
{
    /**
     * @return list<DemoLoginEntry> in catalogue order; empty when none exist or the lookup failed
     */
    public function available(): array;
}
