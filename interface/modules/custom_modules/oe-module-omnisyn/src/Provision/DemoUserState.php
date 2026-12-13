<?php

/**
 * What a demo catalogue username is in the users table.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

enum DemoUserState
{
    /** No user has this name. */
    case Absent;
    /** Exactly one user has this name and it carries the demo marker. */
    case Demo;
    /** A user has this name and is not a marked demo user (or the name is ambiguous): never touched. */
    case Foreign;
}
