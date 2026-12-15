<?php

/**
 * One billing code the seed adds, exactly what is written.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision\Catalogue;

final readonly class CodeEntry
{
    /**
     * @param string $typeKey the code type key, such as CPT4
     * @param ?string $fee decimal text, or null when the code carries no fee
     */
    public function __construct(
        public string $typeKey,
        public string $code,
        public string $text,
        public string $shortText,
        public ?string $fee,
        public string $superbill,
    ) {
    }
}
