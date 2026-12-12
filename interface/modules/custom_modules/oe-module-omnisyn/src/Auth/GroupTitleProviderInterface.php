<?php

/**
 * Looks up the ACL group titles of a user.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Auth;

interface GroupTitleProviderInterface
{
    /**
     * @return list<string> empty when the user belongs to no group
     */
    public function titlesFor(string $username): array;
}
