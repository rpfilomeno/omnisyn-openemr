<?php

/**
 * One fee-sheet line. Prices and free text are deliberately not carried; only the bill total is computed apart from the lines.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Mapping;

final readonly class FeeSheetLine
{
    public function __construct(
        public string $codeType,
        public string $code,
        public string $modifier,
        public int $units,
        public string $justify,
    ) {
    }
}
