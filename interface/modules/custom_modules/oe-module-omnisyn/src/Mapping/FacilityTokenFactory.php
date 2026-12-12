<?php

/**
 * Opaque facility token used for both the JWT facility claim and the body facility_id.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Mapping;

final readonly class FacilityTokenFactory
{
    public function __construct(private string $salt, private string $siteId)
    {
    }

    public function forFacility(int $facilityId): string
    {
        return 'FAC-' . substr(hash_hmac('sha256', 'facility|' . $this->siteId . '|' . $facilityId, $this->salt), 0, 24);
    }
}
