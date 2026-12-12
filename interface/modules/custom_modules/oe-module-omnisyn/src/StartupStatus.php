<?php

/**
 * In-process record of a failed module start, so the settings page can say so without a database.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn;

final class StartupStatus
{
    private static bool $failed = false;

    public static function markFailed(): void
    {
        self::$failed = true;
    }

    public static function failed(): bool
    {
        return self::$failed;
    }
}
