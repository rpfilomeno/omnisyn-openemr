<?php

/**
 * One enterable pass-through key: wire name, kind, bound or allowed values, label.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Mapping;

final readonly class ClerkField
{
    /**
     * @param list<string> $options allowed values of an enum or pick-list, else empty
     * @param int|float $max upper bound of a numeric kind, else 0
     */
    public function __construct(
        public string $key,
        public ClerkFieldKind $kind,
        public string $label,
        public array $options = [],
        public int|float $max = 0,
    ) {
    }
}
