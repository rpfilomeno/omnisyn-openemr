<?php

/**
 * What the toolbar shows on a fee sheet that has saved lines.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Panel;

final readonly class SavedSheet
{
    /**
     * @param ?string $gross the summed fees as shown in the field, or null when a fee is missing or malformed
     * @param ?string $claimType a known claim type, or null
     * @param ?string $careSetting a known care setting, or null
     */
    public function __construct(
        public ?string $gross,
        public ?string $claimType,
        public ?string $careSetting,
    ) {
    }
}
