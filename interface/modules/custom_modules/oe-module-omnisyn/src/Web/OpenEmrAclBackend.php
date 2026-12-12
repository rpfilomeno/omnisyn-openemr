<?php

/**
 * AclBackend over AclMain and CsrfUtils.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Web;

use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final readonly class OpenEmrAclBackend implements AclBackend
{
    public function feeSheetAllowed(): bool
    {
        return (bool) AclMain::aclCheckForm('fee_sheet');
    }

    public function manageModulesAllowed(): bool
    {
        return AclMain::aclCheckCore('admin', 'manage_modules');
    }

    public function csrfTokenValid(string $token, SessionInterface $session): bool
    {
        return CsrfUtils::verifyCsrfToken($token, $session);
    }

    public function csrfTokenFor(SessionInterface $session): string
    {
        return CsrfUtils::collectCsrfToken($session);
    }
}
