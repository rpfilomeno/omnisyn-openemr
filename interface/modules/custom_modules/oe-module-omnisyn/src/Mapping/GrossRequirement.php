<?php

/**
 * Says whether a validate body needs a gross amount, mirroring the OmniSyn routing that prices from a gross.
 *
 * The module never computes, defaults or sums a gross: this only decides whether the clerk must supply one.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Mapping;

final readonly class GrossRequirement
{
    /** The claim type that prices from line items instead of a gross. */
    public const EXEMPT_CLAIM_TYPE = 'ONCOLOGY';
    /** The scheme that prices from line items instead of a gross. */
    public const EXEMPT_SCHEME = 'CDL';

    private const WORKPLACE = 'WORKPLACE';
    private const WORK_INJURY = 'WORK_INJURY';
    private const CDMP = 'CDMP';

    /**
     * Mirrors the engine order: the statutory override (workplace accident, unless the claim type is WORK_INJURY,
     * which the WICA workflow handles) and CDMP with a chronicity are routed before oncology, so they still need a
     * gross. Everything else with ONCOLOGY or scheme CDL prices from line items. A blank claim type is not exempt.
     *
     * @param array<string, mixed> $body the mapped validate body
     */
    public function isRequired(array $body): bool
    {
        $claimType = $body['claim_type'] ?? null;
        $scheme = $body['scheme'] ?? null;
        $exempt = $claimType === self::EXEMPT_CLAIM_TYPE || $scheme === self::EXEMPT_SCHEME;
        if (!$exempt) {
            return true;
        }
        if (($body['accident_flag'] ?? null) === self::WORKPLACE && $claimType !== self::WORK_INJURY) {
            return true;
        }
        $chronicity = $body['cdmp_chronicity'] ?? null;
        return $scheme === self::CDMP && is_string($chronicity) && $chronicity !== '';
    }

    /**
     * True when the body must carry a gross and does not.
     *
     * @param array<string, mixed> $body
     */
    public function isMissing(array $body): bool
    {
        return $this->isRequired($body) && !array_key_exists('gross_sgd', $body);
    }
}
