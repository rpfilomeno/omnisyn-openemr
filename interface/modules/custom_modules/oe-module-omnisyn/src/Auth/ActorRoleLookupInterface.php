<?php

/**
 * Resolves the role an OpenEMR user holds now, for events that are delivered later.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Auth;

interface ActorRoleLookupInterface
{
    /**
     * Null when the user no longer exists, is inactive, or has no mapped role.
     */
    public function currentRole(string $userId): ?ActingRole;
}
