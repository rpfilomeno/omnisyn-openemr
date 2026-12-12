<?php

/**
 * Reads the provisioning variables from the process environment. The only reader in the module.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

final readonly class ProcessEnvReader implements EnvReader
{
    public function get(EnvVar $name): ?string
    {
        $value = getenv($name->value);
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        return $value;
    }

    public function anySet(): bool
    {
        foreach (EnvVar::cases() as $name) {
            if ($this->get($name) !== null) {
                return true;
            }
        }
        return false;
    }
}
