<?php

/**
 * A parsed set of clerk values and the notes about values that were dropped.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Mapping;

final readonly class ClerkParseResult
{
    /**
     * @param list<string> $notes
     */
    public function __construct(
        public ClerkFields $fields,
        public array $notes,
    ) {
    }
}
