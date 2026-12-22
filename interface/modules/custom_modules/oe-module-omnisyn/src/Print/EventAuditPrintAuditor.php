<?php

/**
 * PrintAuditor over OpenEMR's event audit log.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Print;

use OpenEMR\Common\Logging\EventAuditLogger;

final readonly class EventAuditPrintAuditor implements PrintAuditor
{
    public const EVENT = 'omnisyn-estimate-print';

    public function recordPrint(string $actorUsername, int $pid, string $claimRef): void
    {
        $comment = 'claim_ref=' . $claimRef;
        EventAuditLogger::getInstance()->newEvent(self::EVENT, $actorUsername, '', 1, $comment, $pid);
    }
}
