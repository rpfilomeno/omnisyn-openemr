<?php

/**
 * Access gate backed by AclMain, CsrfUtils and the active session.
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

final readonly class OpenEmrAccessGate implements AccessGateInterface
{
    public function __construct(private SessionInterface $session)
    {
    }

    public function mayCheck(): bool
    {
        return (bool) AclMain::aclCheckForm('fee_sheet');
    }

    public function mayManage(): bool
    {
        return AclMain::aclCheckCore('admin', 'manage_modules');
    }

    public function csrfValid(string $token): bool
    {
        return CsrfUtils::verifyCsrfToken($token, $this->session);
    }

    public function csrfToken(): string
    {
        return CsrfUtils::collectCsrfToken($this->session);
    }

    public function currentUser(): ?SessionUser
    {
        $id = $this->session->get('authUserID');
        $name = $this->session->get('authUser');
        if (!is_numeric($id) || (int) $id <= 0 || !is_string($name) || $name === '') {
            return null;
        }
        return new SessionUser((int) $id, $name);
    }

    public function activePid(): int
    {
        $pid = $this->session->get('pid');
        return is_numeric($pid) ? (int) $pid : 0;
    }

    public function activeEncounter(): int
    {
        $encounter = $this->session->get('encounter');
        return is_numeric($encounter) ? (int) $encounter : 0;
    }
}
