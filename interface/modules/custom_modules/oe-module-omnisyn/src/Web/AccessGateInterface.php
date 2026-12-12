<?php

/**
 * ACL, CSRF and session facts the controllers need. Implemented over OpenEMR.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Web;

interface AccessGateInterface
{
    /**
     * Same gate as the fee sheet itself.
     */
    public function mayCheck(): bool;

    /**
     * admin / manage_modules
     */
    public function mayManage(): bool;

    public function csrfValid(string $token): bool;

    public function csrfToken(): string;

    public function currentUser(): ?SessionUser;

    public function activePid(): int;

    public function activeEncounter(): int;
}
