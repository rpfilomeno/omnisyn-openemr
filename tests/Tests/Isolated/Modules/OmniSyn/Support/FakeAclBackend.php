<?php

/**
 * AclBackend fake with independent answers per question.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use OpenEMR\Modules\OmniSyn\Web\AclBackend;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final class FakeAclBackend implements AclBackend
{
    public bool $feeSheet = false;
    public bool $manage = false;
    public string $validToken = 'tok-good';

    /** @var list<array{string, SessionInterface}> */
    public array $csrfChecks = [];

    public function feeSheetAllowed(): bool
    {
        return $this->feeSheet;
    }

    public function manageModulesAllowed(): bool
    {
        return $this->manage;
    }

    public function csrfTokenValid(string $token, SessionInterface $session): bool
    {
        $this->csrfChecks[] = [$token, $session];
        return $token === $this->validToken;
    }

    public function csrfTokenFor(SessionInterface $session): string
    {
        return $this->validToken;
    }
}
