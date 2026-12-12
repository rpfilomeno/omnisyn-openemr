<?php

/**
 * Patient facts reader and sync-state fakes.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use OpenEMR\Modules\OmniSyn\Patient\PatientFacts;
use OpenEMR\Modules\OmniSyn\Patient\PatientFactsReaderInterface;

final class FakePatientFactsReader implements PatientFactsReaderInterface
{
    public function __construct(public ?PatientFacts $facts)
    {
    }

    public function read(int $pid, ?string $residencyFieldId): ?PatientFacts
    {
        return $this->facts;
    }
}
