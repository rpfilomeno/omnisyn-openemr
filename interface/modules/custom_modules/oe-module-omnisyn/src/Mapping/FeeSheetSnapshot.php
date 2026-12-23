<?php

/**
 * Everything the mapper may read about one encounter's fee sheet.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Mapping;

final readonly class FeeSheetSnapshot
{
    /**
     * @param list<FeeSheetLine> $lines
     * @param int|float|null $grossSgd clerk-typed pass-through, sent as entered and always preferred
     * @param ClerkFields $clerk validated optional pass-through values, never computed
     * @param ?BillTotal $billTotal sum of the posted line fees, used for gross_sgd only when the Gross field was blank
     * @param bool $grossTyped the clerk typed something in Gross; a rejected value is dropped, never replaced by the sum
     */
    public function __construct(
        public int $pid,
        public int $encounter,
        public ?string $serviceDate,
        public int $facilityId,
        public array $lines,
        public ?string $claimType = null,
        public ?string $careSetting = null,
        public int|float|null $grossSgd = null,
        public ClerkFields $clerk = new ClerkFields(),
        public ?BillTotal $billTotal = null,
        public bool $grossTyped = false,
    ) {
    }
}
