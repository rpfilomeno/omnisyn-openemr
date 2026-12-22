<?php

/**
 * BillingLineReader over the billing and code_types tables.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Print;

use OpenEMR\Common\Database\QueryUtils;

final readonly class QueryUtilsBillingLineReader implements BillingLineReader
{
    public function savedLines(int $pid, int $encounter): array
    {
        $rows = QueryUtils::fetchRecords(
            <<<'SQL'
            SELECT
                b.code_type,
                b.code,
                b.modifier,
                b.code_text,
                b.fee
            FROM billing AS b
            INNER JOIN code_types AS ct ON ct.ct_key = b.code_type
            WHERE b.pid = ?
                AND b.encounter = ?
                AND b.activity = 1
                AND ct.ct_diag = 0
            ORDER BY b.id
            SQL,
            [$pid, $encounter]
        );
        $items = [];
        foreach ($rows as $row) {
            $items[] = new BillItem(
                self::text($row['code_type'] ?? null),
                self::text($row['code'] ?? null),
                self::text($row['modifier'] ?? null),
                self::text($row['code_text'] ?? null),
                self::fee($row['fee'] ?? null),
            );
        }
        return $items;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }

    private static function fee(mixed $value): ?string
    {
        if (is_string($value) && $value !== '') {
            return $value;
        }
        if (is_int($value)) {
            return (string) $value;
        }
        return is_float($value) ? sprintf('%.2F', $value) : null;
    }
}
