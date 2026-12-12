<?php

/**
 * Opaque encounter reference: salted HMAC of site, pid and encounter number.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Mapping;

final readonly class EncounterRefFactory
{
    public function __construct(private string $salt, private string $siteId)
    {
    }

    public function forEncounter(int $pid, int $encounter): string
    {
        return 'ENC-' . substr(hash_hmac('sha256', 'encounter|' . $this->siteId . '|' . $pid . '|' . $encounter, $this->salt), 0, 24);
    }
}
