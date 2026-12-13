<?php

/**
 * One synthetic demo patient of the fixed catalogue.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

final readonly class DemoPatient
{
    public function __construct(
        public string $pubpid,
        public string $firstName,
        public string $lastName,
        public int $age,
        public string $residency,
    ) {
    }
}
