<?php

/**
 * Named database lock for the demo reset; held for the life of the database connection or until released.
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

final readonly class QueryUtilsResetLock implements ResetLock
{
    public const LOCK_NAME = 'omnisyn_demo_reset';

    public function tryAcquire(): bool
    {
        $got = QueryUtils::fetchSingleValue(
            <<<'SQL'
            SELECT GET_LOCK(?, 0) AS got
            SQL,
            'got',
            [self::LOCK_NAME]
        );
        return is_numeric($got) && (int) $got === 1;
    }

    public function release(): void
    {
        QueryUtils::fetchSingleValue(
            <<<'SQL'
            SELECT RELEASE_LOCK(?) AS released
            SQL,
            'released',
            [self::LOCK_NAME]
        );
    }
}
