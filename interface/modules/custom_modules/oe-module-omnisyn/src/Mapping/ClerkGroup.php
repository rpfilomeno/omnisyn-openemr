<?php

/**
 * A group of pass-through inputs shown for some claim types.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Mapping;

final readonly class ClerkGroup
{
    /**
     * @param list<string> $claimTypes claim types that show the group; empty means always shown
     * @param list<ClerkField> $fields
     */
    public function __construct(
        public string $id,
        public string $legend,
        public array $claimTypes,
        public array $fields,
    ) {
    }
}
