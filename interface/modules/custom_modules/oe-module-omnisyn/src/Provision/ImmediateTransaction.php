<?php

/**
 * Runs the work as it is, for a caller that already holds the one transaction (the demo reset).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

final readonly class ImmediateTransaction implements ResetTransaction
{
    public function run(\Closure $work): mixed
    {
        return $work();
    }
}
