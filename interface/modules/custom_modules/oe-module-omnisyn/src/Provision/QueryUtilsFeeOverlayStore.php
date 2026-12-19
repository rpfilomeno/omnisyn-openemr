<?php

/**
 * FeeOverlayStore over codes and prices.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

use OpenEMR\Common\Database\QueryUtils;

final readonly class QueryUtilsFeeOverlayStore implements FeeOverlayStore
{
    public function find(string $code, int $typeId): ?StoredFee
    {
        $rows = QueryUtils::fetchRecords(
            <<<'SQL'
            SELECT c.id AS id, c.fee AS fee, c.superbill AS superbill,
                (
                    SELECT COUNT(*) FROM prices p
                    WHERE p.pr_id = c.id AND p.pr_level = 'standard' AND p.pr_price IS NOT NULL
                ) AS price_rows
            FROM codes c
            WHERE c.code = ? AND c.code_type = ?
            ORDER BY c.id
            LIMIT 1
            SQL,
            [$code, $typeId]
        );
        $row = $rows[0] ?? null;
        $id = $row === null ? null : self::toInt($row['id'] ?? null);
        if ($row === null || $id === null) {
            return null;
        }
        $fee = $row['fee'] ?? null;
        $superbill = $row['superbill'] ?? null;
        return new StoredFee(
            $id,
            is_string($fee) || is_int($fee) || is_float($fee) ? (string) $fee : null,
            (self::toInt($row['price_rows'] ?? null) ?? 0) > 0,
            is_string($superbill) ? $superbill : '',
        );
    }

    public function fillFee(int $codeId, string $fee): void
    {
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            UPDATE codes SET fee = ?
            WHERE id = ? AND fee IS NULL
            SQL,
            [$fee, $codeId]
        );
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            UPDATE prices SET pr_price = ?
            WHERE pr_id = ? AND pr_level = 'standard' AND pr_price IS NULL
            SQL,
            [$fee, (string) $codeId]
        );
        $present = QueryUtils::fetchSingleValue(
            <<<'SQL'
            SELECT COUNT(*) AS present FROM prices
            WHERE pr_id = ? AND pr_level = 'standard'
            SQL,
            'present',
            [(string) $codeId]
        );
        // Count-then-insert is not atomic: it relies on the surrounding provisioning transaction.
        if ((self::toInt($present) ?? 0) > 0) {
            return;
        }
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            INSERT INTO prices (pr_id, pr_selector, pr_level, pr_price)
            VALUES (?, '', 'standard', ?)
            SQL,
            [(string) $codeId, $fee]
        );
    }

    private static function toInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && $value !== '' && ctype_digit($value)) {
            return intval($value);
        }
        return null;
    }

    public function fillSuperbill(int $codeId, string $superbill): void
    {
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            UPDATE codes SET superbill = ?
            WHERE id = ? AND (superbill IS NULL OR superbill = '')
            SQL,
            [$superbill, $codeId]
        );
    }
}
