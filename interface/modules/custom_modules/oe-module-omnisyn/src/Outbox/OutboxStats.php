<?php

/**
 * Waiting-event summary for the settings page; staleOverDay counts unrecorded rows older than 24 hours.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Outbox;

final readonly class OutboxStats
{
    public function __construct(public int $waiting, public ?int $lastHttpStatus, public int $staleOverDay = 0)
    {
    }
}
