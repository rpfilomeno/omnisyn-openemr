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

final class FeeSheetPostParser
{
    /**
     * Rows flagged for deletion or already billed are skipped. Prices are never read.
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
