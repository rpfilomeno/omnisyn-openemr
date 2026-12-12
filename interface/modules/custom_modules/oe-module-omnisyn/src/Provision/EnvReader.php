<?php

/**
 * Source of the provisioning variables, so tests can supply their own.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

interface EnvReader
{
    /**
     * The raw value, or null when the variable is unset or blank after trimming.
     */
    public function get(EnvVar $name): ?string;

    public function anySet(): bool;
}
