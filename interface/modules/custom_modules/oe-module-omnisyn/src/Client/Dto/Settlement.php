<?php

/**
 * Settlement amounts exactly as returned. Null is not assessed and is never turned into zero.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Client\Dto;

final readonly class Settlement
{
    public function __construct(
        public int|float|null $corp,
        public int|float|null $subsidy,
        public int|float|null $ip,
        public int|float|null $medisave,
        public int|float|null $cash,
        public int|float|null $total,
        public int|float $knownTotalSgd,
        public int|float $preventedLeakageSgd,
    ) {
    }
}
