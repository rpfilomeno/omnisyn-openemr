<?php

/**
 * One application-connection transaction through the core query helper.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

use OpenEMR\Common\Database\QueryUtils;

final readonly class QueryUtilsResetTransaction implements ResetTransaction
{
    public function run(\Closure $work): mixed
    {
        return QueryUtils::inTransaction($work);
    }
}
