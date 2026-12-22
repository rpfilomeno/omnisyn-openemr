<?php

/**
 * Returns a fixed patient name and counts the reads.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use OpenEMR\Modules\OmniSyn\Patient\PatientNameReader;

final class FakePatientNameReader implements PatientNameReader
{
    /** @var list<int> */
    public array $reads = [];

    public function __construct(private readonly ?string $name)
    {
    }

    public function fullName(int $pid): ?string
    {
        $this->reads[] = $pid;
        return $this->name;
    }
}
