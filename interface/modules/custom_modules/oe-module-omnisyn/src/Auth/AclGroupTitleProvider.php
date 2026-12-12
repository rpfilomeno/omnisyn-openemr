<?php

/**
 * Reads ACL group titles from OpenEMR.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Auth;

use OpenEMR\Common\Acl\AclExtended;

final class AclGroupTitleProvider implements GroupTitleProviderInterface
{
    public function titlesFor(string $username): array
    {
        $titles = AclExtended::aclGetGroupTitles($username);
        if (!is_array($titles)) {
            return [];
        }
        $out = [];
        foreach ($titles as $title) {
            if (is_string($title)) {
                $out[] = $title;
            }
        }
        return $out;
    }
}
