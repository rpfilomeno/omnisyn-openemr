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
    /**
     * Each callable defaults to the real OpenEMR function; tests inject fakes.
     *
     * @param ?\Closure(string): mixed $formCheck given the form name, e.g. 'fee_sheet'
     * @param ?\Closure(string, string): bool $coreCheck given section and value, e.g. 'admin', 'manage_modules'
     * @param ?\Closure(string, SessionInterface): bool $csrfVerify given token and session
     * @param ?\Closure(SessionInterface): string $csrfCollect given the session
     */
    public function __construct(
        private ?\Closure $formCheck = null,
        private ?\Closure $coreCheck = null,
        private ?\Closure $csrfVerify = null,
        private ?\Closure $csrfCollect = null,
    ) {
    }

    public function feeSheetAllowed(): bool
    {
        $check = $this->formCheck ?? static fn (string $form): mixed => AclMain::aclCheckForm($form);
        return (bool) $check('fee_sheet');
    }

    public function manageModulesAllowed(): bool
    {
        $check = $this->coreCheck ?? static fn (string $section, string $value): bool => AclMain::aclCheckCore($section, $value);
        return $check('admin', 'manage_modules');
    }

    public function csrfTokenValid(string $token, SessionInterface $session): bool
    {
        $verify = $this->csrfVerify ?? static fn (string $t, SessionInterface $s): bool => CsrfUtils::verifyCsrfToken($t, $s);
        return $verify($token, $session);
    }

    public function csrfTokenFor(SessionInterface $session): string
    {
        $collect = $this->csrfCollect ?? static fn (SessionInterface $s): string => CsrfUtils::collectCsrfToken($s);
        return $collect($session);
    }
}
