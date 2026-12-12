<?php

/**
 * Outcome of one delivery attempt.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Outbox;

enum DeliveryResult
{
    case Recorded;
    case Failed;
    /** The circuit is open and no request was sent. */
    case Held;
    /** The acting user is no longer mapped to a role: nothing was sent and the row is kept. */
    case Withheld;
}
