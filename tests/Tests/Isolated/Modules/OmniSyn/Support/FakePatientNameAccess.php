<?php

/**
 * A fixed answer to "may this user read patient demographics", with a count of the questions.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use OpenEMR\Modules\OmniSyn\Web\PatientNameAccess;

final class FakePatientNameAccess implements PatientNameAccess
{
    public int $asked = 0;

    public function __construct(private readonly bool $allowed)
    {
    }

    public function mayReadPatientName(): bool
    {
        $this->asked++;
        return $this->allowed;
    }
}
