<?php

/**
 * The OpenEMR user on whose behalf a call is made. Holds opaque values only.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Auth;

final readonly class ActingUser
{
    /**
     * @param string $userId OpenEMR users.id as an opaque string
     * @param string $facilityToken opaque facility token
     */
    public function __construct(
        public string $userId,
        public ActingRole $role,
        public string $facilityToken,
    ) {
    }
}
