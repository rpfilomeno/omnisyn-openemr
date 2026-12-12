<?php

/**
 * Why a claim could not be priced.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Client\Dto;

final readonly class Unpriced
{
    /**
     * @param list<string> $missingCodes
     */
    public function __construct(
        public string $scheme,
        public string $reason,
        public array $missingCodes,
        public string $fillWith,
    ) {
    }
}
