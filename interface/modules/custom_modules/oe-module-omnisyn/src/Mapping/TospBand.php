<?php

/**
 * The TOSP bands the OmniSyn engine prices, and how a seeded procedure code names its band.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Mapping;

final readonly class TospBand
{
    /** Exactly the bands that appear as "TOSP <band>" in the short text of the seeded procedure codes. */
    public const BANDS = ['1A', '1B', '1C', '2A', '2B', '2C', '3A', '3B', '3C', '4A', '4B', '4C', '5A', '5B', '5C', '6A', '6B', '6C', '7A', '7B', '7C', 'MSP'];

    private const PREFIX = 'TOSP ';

    /**
     * The band named by a code's short text, or null when the text is not exactly "TOSP <band>".
     */
    public static function fromShortText(string $shortText): ?string
    {
        if (!str_starts_with($shortText, self::PREFIX)) {
            return null;
        }
        $band = substr($shortText, strlen(self::PREFIX));
        return in_array($band, self::BANDS, true) ? $band : null;
    }
}
