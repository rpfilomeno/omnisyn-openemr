<?php

/**
 * Returns a fixed facility for every id.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use OpenEMR\Modules\OmniSyn\Print\Facility;
use OpenEMR\Modules\OmniSyn\Print\FacilityReader;

final class FakeFacilityReader implements FacilityReader
{
    /** @var list<int> */
    public array $reads = [];

    public function __construct(private readonly ?Facility $facility)
    {
    }

    public function forFacility(int $facilityId): ?Facility
    {
        $this->reads[] = $facilityId;
        return $this->facility;
    }
}
