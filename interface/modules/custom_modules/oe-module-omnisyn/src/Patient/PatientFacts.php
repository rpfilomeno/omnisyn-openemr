<?php

/**
 * The only two patient facts the module reads, neither is sent as stored.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Patient;

final readonly class PatientFacts
{
    public function __construct(
        public ?string $dateOfBirth,
        public ?string $residencyValue,
    ) {
    }
}
