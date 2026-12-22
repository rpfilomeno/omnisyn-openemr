<?php

/**
 * Reads the saved, non-diagnosis billing rows of one encounter for the patient printout.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Print;

interface BillingLineReader
{
    /**
     * Only rows that are saved in the billing table: active, of this patient and encounter, not diagnoses,
     * in id order.
     *
     * @return list<BillItem>
     */
    public function savedLines(int $pid, int $encounter): array;
}
