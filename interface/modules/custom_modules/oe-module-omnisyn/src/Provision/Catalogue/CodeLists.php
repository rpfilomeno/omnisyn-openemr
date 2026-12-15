<?php

/**
 * The code lists and the tables that take their non-code parts, always together: a seeder either has both or neither.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision\Catalogue;

final readonly class CodeLists
{
    public function __construct(
        public CatalogueDataset $dataset,
        public CatalogueExtras $extras,
    ) {
    }
}
