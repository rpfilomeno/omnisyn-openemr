<?php

/**
 * PubpidReader over patient_data.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Demo;

use OpenEMR\Common\Database\QueryUtils;

final readonly class QueryUtilsPubpidReader implements PubpidReader
{
    public function pubpid(int $pid): ?string
    {
        $pubpid = QueryUtils::fetchSingleValue(
            <<<'SQL'
            SELECT pubpid FROM patient_data
            WHERE pid = ?
            SQL,
            'pubpid',
            [$pid]
        );
        return is_string($pubpid) && $pubpid !== '' ? $pubpid : null;
    }
}
