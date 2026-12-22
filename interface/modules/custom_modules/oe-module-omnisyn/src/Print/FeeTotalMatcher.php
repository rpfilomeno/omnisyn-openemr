<?php

/**
 * Checks, in whole cents, whether saved fee-sheet fees add up to the OmniSyn bill total. The sum is used for the
 * check only: it is never printed and never replaces a figure OmniSyn returned.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Print;

final readonly class FeeTotalMatcher
{
    /**
     * @param list<BillItem> $items
     * @param int|float|null $total settlement.total as returned
     */
    public function matches(array $items, int|float|null $total): bool
    {
        if ($items === [] || $total === null) {
            return false;
        }
        $expected = self::cents(is_int($total) ? (string) $total : sprintf('%.6F', $total));
        if ($expected === null) {
            return false;
        }
        $sum = 0;
        foreach ($items as $item) {
            $cents = $item->fee === null ? null : self::cents($item->fee);
            if ($cents === null) {
                return false;
            }
            $sum += $cents;
        }
        return $sum === $expected;
    }

    /**
     * Whole cents of a plain non-negative decimal text, or null when the text is not one or has a fraction of a cent.
     */
    private static function cents(string $text): ?int
    {
        if (preg_match('/^(\d{1,12})(?:\.(\d+))?$/D', trim($text), $m) !== 1) {
            return null;
        }
        $fraction = rtrim($m[2] ?? '', '0');
        if (strlen($fraction) > 2) {
            return null;
        }
        return (int) $m[1] * 100 + (int) str_pad($fraction, 2, '0');
    }
}
