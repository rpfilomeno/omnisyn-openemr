<?php

/**
 * What the fee overlay step reads of one stored code.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

final readonly class StoredFee
{
    /**
     * @param int $codeId the codes.id of the row
     * @param ?string $fee codes.fee, null when never set
     * @param bool $hasStandardPrice whether a standard-level price row with a price exists
     * @param string $superbill codes.superbill, '' when empty
     */
    public function __construct(
        public int $codeId,
        public ?string $fee,
        public bool $hasStandardPrice,
        public string $superbill,
    ) {
    }

    /**
     * A fee is missing only when no fee and no standard price was ever set; an admin's value, 0.00 included, stays.
     */
    public function isFeeMissing(): bool
    {
        return $this->fee === null && !$this->hasStandardPrice;
    }
}
