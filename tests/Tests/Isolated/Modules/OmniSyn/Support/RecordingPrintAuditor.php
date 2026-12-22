<?php

/**
 * Records the audit events of the print endpoint.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use OpenEMR\Modules\OmniSyn\Print\PrintAuditor;

final class RecordingPrintAuditor implements PrintAuditor
{
    /** @var list<array{actor: string, pid: int, claimRef: string}> */
    public array $events = [];

    public function recordPrint(string $actorUsername, int $pid, string $claimRef): void
    {
        $this->events[] = ['actor' => $actorUsername, 'pid' => $pid, 'claimRef' => $claimRef];
    }
}
