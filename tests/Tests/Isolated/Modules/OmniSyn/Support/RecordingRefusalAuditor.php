<?php

/**
 * Records the audit events of refused and denied print attempts.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use OpenEMR\Modules\OmniSyn\Print\PrintRefusalAuditor;

final class RecordingRefusalAuditor implements PrintRefusalAuditor
{
    /** @var list<array{actor: string, pid: int, reason: string}> */
    public array $events = [];

    public function recordRefusal(string $actorUsername, int $pid, string $reason): void
    {
        $this->events[] = ['actor' => $actorUsername, 'pid' => $pid, 'reason' => $reason];
    }
}
