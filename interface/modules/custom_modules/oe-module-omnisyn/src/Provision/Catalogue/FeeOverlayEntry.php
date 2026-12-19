<?php

/**
 * One fee the overlay gives a seeded code that the code list data files leave without a fee.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision\Catalogue;

final readonly class FeeOverlayEntry
{
    /**
     * @param string $typeKey the code type key, such as CPT4
     * @param string $fee decimal text, greater than zero, at most two decimals
     * @param string $superbill fee-sheet category to set when the row has none, or '' for none
     * @param string $source where the fee comes from (workbook sheet, column, scenario, dump twin)
     */
    public function __construct(
        public string $typeKey,
        public string $code,
        public string $fee,
        public string $superbill,
        public string $source,
    ) {
    }
}
