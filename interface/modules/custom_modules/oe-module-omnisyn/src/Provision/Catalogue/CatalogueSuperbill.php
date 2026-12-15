<?php

/**
 * One fee-sheet category (a superbill list option) of the code lists.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision\Catalogue;

final readonly class CatalogueSuperbill
{
    public function __construct(
        public string $optionId,
        public string $title,
        public int $sequence,
    ) {
    }
}
