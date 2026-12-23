<?php

/**
 * Turns the posted bill[] array of the fee sheet form into typed lines.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Mapping;

use OpenEMR\Modules\OmniSyn\Print\FeeTotalMatcher;

final class FeeSheetPostParser
{
    /**
     * Rows flagged for deletion or already billed are skipped. Prices are not carried on the lines; see billTotal().
     *
     * @param array<array-key, mixed> $bill the posted bill[] array
     * @return list<FeeSheetLine>
     */
    public function parse(array $bill): array
    {
        $lines = [];
        foreach ($bill as $row) {
            if (!is_array($row)) {
                continue;
            }
            if ($this->flagged($row['del'] ?? null) || $this->flagged($row['billed'] ?? null)) {
                continue;
            }
            $codeType = $this->text($row['code_type'] ?? null);
            $code = $this->text($row['code'] ?? null);
            if ($codeType === '' || $code === '') {
                continue;
            }
            $units = filter_var($row['units'] ?? null, FILTER_VALIDATE_INT);
            $lines[] = new FeeSheetLine(
                $codeType,
                $code,
                $this->text($row['mod'] ?? null),
                is_int($units) && $units > 0 ? $units : 1,
                $this->text($row['justify'] ?? null),
            );
        }
        return $lines;
    }

    /**
     * Sum of price x units of the rows the form would save as billable fees, in whole cents. A row counts when it is
     * not flagged for deletion, has a code type and code, and is not a diagnosis (code type ICD*, or price X). Billed
     * rows count, as they do in the saved-sheet total. An empty price is 0, as core saves it, unless every counted row is empty, which gives no total. Only the sum is
     * returned: no price or fee is kept per line.
     *
     * @param array<array-key, mixed> $bill the posted bill[] array
     */
    public function billTotal(array $bill): BillTotal
    {
        $total = 0;
        $counted = false;
        $priced = false;
        foreach ($bill as $row) {
            if (!is_array($row) || $this->flagged($row['del'] ?? null)) {
                continue;
            }
            $codeType = $this->text($row['code_type'] ?? null);
            if ($codeType === '' || $this->text($row['code'] ?? null) === '' || str_starts_with(strtoupper($codeType), 'ICD')) {
                continue;
            }
            $price = $this->text($row['price'] ?? null);
            if (strtoupper($price) === 'X') {
                continue;
            }
            $counted = true;
            $priced = $priced || $price !== '';
            $cents = $price === '' ? 0 : FeeTotalMatcher::cents($price);
            if ($cents === null) {
                return BillTotal::unreadable();
            }
            $units = filter_var($row['units'] ?? null, FILTER_VALIDATE_INT);
            $units = is_int($units) && $units > 0 ? $units : 1;
            // Checked before multiplying and adding, so a huge units value cannot overflow an int.
            if ($cents > 0 && $units > intdiv(BillTotal::MAX_CENTS, $cents)) {
                return BillTotal::outOfRange();
            }
            $total += $cents * $units;
            if ($total > BillTotal::MAX_CENTS) {
                return BillTotal::outOfRange();
            }
        }
        // Rows that all have an empty price give no total: the sheet has no fee to send.
        return $counted && $priced ? BillTotal::ofCents($total) : BillTotal::none();
    }

    private function flagged(mixed $value): bool
    {
        if (is_string($value)) {
            return $value !== '' && $value !== '0';
        }
        if (is_int($value) || is_float($value)) {
            return $value != 0;
        }
        return $value === true;
    }

    private function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }
}
