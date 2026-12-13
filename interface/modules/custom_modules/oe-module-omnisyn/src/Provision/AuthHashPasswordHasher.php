<?php

/**
 * PasswordHasher over core AuthHash, which honours the site's configured algorithm.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

use OpenEMR\Common\Auth\AuthHash;

final readonly class AuthHashPasswordHasher implements PasswordHasher
{
    public function hash(string $password): string
    {
        $hash = (new AuthHash())->passwordHash($password);
        if ($hash === '') {
            throw new \RuntimeException('No password hash could be made.');
        }
        return $hash;
    }
}
