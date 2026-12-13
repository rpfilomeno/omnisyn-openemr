<?php

/**
 * Hashes a password with the site's configured algorithm.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

interface PasswordHasher
{
    /**
     * @throws \RuntimeException when no hash could be made
     */
    public function hash(string $password): string;
}
