<?php

/**
 * One billing code line of a demo scenario.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Demo;

final readonly class DemoScenarioCode
{
    /**
     * @param string $type the code type key, such as CPT4, HCPCS or ICD10
     * @param bool $siteLocal true when an admin creates the code by hand, so the seed does not hold it
     * @param string $description the stored description of a diagnosis code, shown on its fee sheet line; empty when none
     * @param string $fee the line fee the fee sheet gets for this scenario, a plain decimal; empty to keep the catalogue price
     */
    public function __construct(
        public string $type,
        public string $code,
        public bool $siteLocal = false,
        public string $description = '',
        public string $fee = '',
    ) {
    }

    public function withDescription(string $description): self
    {
        return new self($this->type, $this->code, $this->siteLocal, $description, $this->fee);
    }
}
