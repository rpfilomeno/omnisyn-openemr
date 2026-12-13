<?php

/**
 * How a demo reset call ended.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

enum DemoResetStatus
{
    /** Committed. */
    case Done;
    /** Another reset holds the lock; nothing was read or written. */
    case AlreadyRunning;
    /** A precondition failed; nothing was written. */
    case Refused;
    /** A step failed and the transaction was rolled back. */
    case Failed;
}
