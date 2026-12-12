<?php

/**
 * The OpenEMR ACL and CSRF calls the access gate relies on, behind one seam.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Web;

use Symfony\Component\HttpFoundation\Session\SessionInterface;

interface AclBackend
{
    /**
     * Whether the signed-in user may use the fee sheet.
     */
    public function feeSheetAllowed(): bool;

    /**
     * Whether the signed-in user holds admin / manage_modules.
     */
    public function manageModulesAllowed(): bool;

    public function csrfTokenValid(string $token, SessionInterface $session): bool;

    public function csrfTokenFor(SessionInterface $session): string;
}
