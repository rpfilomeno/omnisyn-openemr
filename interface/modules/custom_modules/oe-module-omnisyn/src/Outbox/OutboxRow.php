<?php

/**
 * A stored outbox event with its delivery state.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Outbox;

final readonly class OutboxRow
{
    public function __construct(
        public int $id,
        public OutboxEvent $event,
        public int $attempts,
        public ?int $lastHttpStatus,
    ) {
    }
}
