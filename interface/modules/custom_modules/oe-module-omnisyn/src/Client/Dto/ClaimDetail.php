<?php

/**
 * The optional, loosely typed `detail` object of a claim response: the few facts the result panel shows.
 * Every field is null when the response does not carry it (or carries it in an unexpected shape).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Client\Dto;

final readonly class ClaimDetail
{
    public function __construct(
        public int|float|null $mafAppliedSgd = null,
        public int|float|null $grossBeforeMafSgd = null,
        public ?string $employerPlan = null,
        public ?string $ipPlanId = null,
        public ?string $ipPlanName = null,
    ) {
    }

    /**
     * The bill before MAF, only when MAF applies (above 0, and not more than the gross) and the gross is present: the
     * one rule the panel and the printout share for the Bill figure. Null otherwise, and both then show the
     * settlement.total with no MAF row.
     */
    public function grossWhenMafApplies(): int|float|null
    {
        $maf = $this->mafAppliedSgd;
        $gross = $this->grossBeforeMafSgd;
        return $maf !== null && $gross !== null && $maf > 0 && $maf <= $gross ? $gross : null;
    }
}
