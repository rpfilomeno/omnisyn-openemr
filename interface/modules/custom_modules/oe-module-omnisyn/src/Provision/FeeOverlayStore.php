<?php

/**
 * Narrow store for the fee overlay step: read the fee state of one code, fill what is missing.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

interface FeeOverlayStore
{
    /**
     * The fee state of one code, or null when the code does not exist under the code type.
     */
    public function find(string $code, int $typeId): ?StoredFee;

    /**
     * Sets codes.fee and the standard price of a code whose fee is missing (see StoredFee::isFeeMissing()).
     */
    public function fillFee(int $codeId, string $fee): void;

    /**
     * Sets the fee-sheet category of a code that has none.
     */
    public function fillSuperbill(int $codeId, string $superbill): void;
}
