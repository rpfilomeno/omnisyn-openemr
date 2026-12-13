<?php

/**
 * Audit event of a committed demo reset, through the core audit logger.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

use OpenEMR\Common\Logging\EventAuditLogger;

final readonly class EventAuditResetAuditor implements ResetAuditor
{
    public const EVENT = 'demo-reset';

    public function record(string $actorUsername, DemoResetResult $result): void
    {
        $comment = 'actor=' . $actorUsername . ' ' . $result->summary();
        EventAuditLogger::getInstance()->newEvent(self::EVENT, $actorUsername, '', 1, $comment);
    }
}
