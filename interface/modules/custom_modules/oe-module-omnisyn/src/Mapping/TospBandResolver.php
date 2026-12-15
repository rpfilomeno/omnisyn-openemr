<?php

/**
 * Finds the TOSP band of billing codes, because the OmniSyn engine knows bands and not individual procedure codes.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Mapping;

interface TospBandResolver
{
    /**
     * @param list<string> $codes billing codes of fee-sheet lines
     * @param list<string> $codeTypes the code type keys that hold TOSP codes, upper case
     * @return array<string, string> upper case code => band, only for a code whose short text names a band
     */
    public function bands(array $codes, array $codeTypes): array;
}
