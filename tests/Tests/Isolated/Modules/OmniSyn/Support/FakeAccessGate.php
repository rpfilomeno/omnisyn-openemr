<?php

/**
 * Scriptable access gate: ACL flags, CSRF token, session user and active patient or encounter, with no session or database.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use OpenEMR\Modules\OmniSyn\Web\AccessGateInterface;
use OpenEMR\Modules\OmniSyn\Web\SessionUser;

final class FakeAccessGate implements AccessGateInterface
{
    public bool $mayCheck = true;
    public bool $mayManage = true;
    public ?SessionUser $user;
    public int $pid = 5;
    public int $encounter = 7;
    public string $validToken = 'csrf-ok';

    /** @var list<string> every token the code under test asked to validate */
    public array $tokensChecked = [];

    public function __construct()
    {
        $this->user = new SessionUser(42, 'clinic_user');
    }

    public function mayCheck(): bool
    {
        return $this->mayCheck;
    }

    public function mayManage(): bool
    {
        return $this->mayManage;
    }

    public function csrfValid(string $token): bool
    {
        $this->tokensChecked[] = $token;
        return $token !== '' && hash_equals($this->validToken, $token);
    }

    public function csrfToken(): string
    {
        return $this->validToken;
    }

    public function currentUser(): ?SessionUser
    {
        return $this->user;
    }

    public function activePid(): int
    {
        return $this->pid;
    }

    public function activeEncounter(): int
    {
        return $this->encounter;
    }
}
