<?php

/**
 * Background service handler: drains the CHECK_SKIPPED outbox.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn;

final class OutboxTask
{
    /**
     * Called by the background service runner (cron or the ajax poller) as a
     * public static handler. Sends nothing while the kill switch is off.
     */
    public static function run(): void
    {
        (new ServiceFactory())->outboxRunner()->run();
    }
}
