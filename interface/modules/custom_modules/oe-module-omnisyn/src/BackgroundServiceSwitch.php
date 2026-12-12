<?php

/**
 * Turns the OmniSynOutbox background service on or off.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn;

use OpenEMR\Common\Database\QueryUtils;

final readonly class BackgroundServiceSwitch
{
    public const SERVICE_NAME = 'OmniSynOutbox';

    public function set(bool $active): void
    {
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            UPDATE background_services SET active = ?
            WHERE name = ?
            SQL,
            [$active ? 1 : 0, self::SERVICE_NAME]
        );
    }
}
