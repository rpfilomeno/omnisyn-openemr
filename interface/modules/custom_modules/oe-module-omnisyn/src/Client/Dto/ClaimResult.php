<?php

/**
 * A decoded claim response.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Client\Dto;

final readonly class ClaimResult
{
    /**
     * @param list<string> $errCodes
     * @param list<Advisory> $advisories
     * @param list<ClerkItem> $blocking
     * @param list<ClerkItem> $corrections
     */
    public function __construct(
        public string $status,
        public array $errCodes,
        public string $siTemplate,
        public Settlement $settlement,
        public string $asOf,
        public string $provenance,
        public string $claimRef,
        public string $source,
        public ?string $encounterRef,
        public ?Task $hitlTask,
        public ?Unpriced $unpriced,
        public array $advisories,
        public array $blocking,
        public array $corrections,
        public ?ClaimDetail $detail = null,
    ) {
    }
}
