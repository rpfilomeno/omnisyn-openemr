<?php

/**
 * Formats an amount for the patient printout: one style for every figure. A whole amount has no decimals, any other has at least two; digits are never rounded and there is no thousands separator.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Print;

final class PrintMoney
{
    public static function format(int|float|string $amount): string
    {
        $text = is_float($amount) ? self::floatText($amount) : trim((string) $amount);
        if (preg_match('/^(-?\d+)(?:\.(\d+))?$/D', $text, $m) !== 1) {
            return $text;
        }
        $fraction = rtrim($m[2] ?? '', '0');
        if ($fraction === '') {
            return $m[1];
        }
        return $m[1] . '.' . str_pad($fraction, 2, '0');
    }

    private static function floatText(float $amount): string
    {
        $text = (string) $amount;
        if (!str_contains(strtoupper($text), 'E')) {
            return $text;
        }
        return rtrim(rtrim(sprintf('%.8F', $amount), '0'), '.');
    }
}
