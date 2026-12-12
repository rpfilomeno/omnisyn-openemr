<?php

/**
 * A blocking or correction item exactly as OmniSyn returned it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Client\Dto;

final readonly class ClerkItem
{
    public function __construct(
        public string $code,
        public string $category,
        public string $reason,
        public string $recommendation,
        public string $resolution,
        public ?string $autoApplied,
        public int|float $priority,
    ) {
    }
}
