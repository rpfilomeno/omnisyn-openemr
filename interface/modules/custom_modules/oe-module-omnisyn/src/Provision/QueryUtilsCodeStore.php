<?php

/**
 * CodeStore over code_types and codes.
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
use OpenEMR\Modules\OmniSyn\Provision\Catalogue\CodeEntry;

final readonly class QueryUtilsCodeStore implements CodeStore
{
    public function typeId(string $typeKey): ?int
    {
        $id = QueryUtils::fetchSingleValue(
            <<<'SQL'
            SELECT ct_id FROM code_types
            WHERE ct_key = ?
            SQL,
            'ct_id',
            [$typeKey]
        );
        return is_numeric($id) ? (int) $id : null;
    }

    public function exists(string $code, int $typeId): bool
    {
        $count = QueryUtils::fetchSingleValue(
            <<<'SQL'
            SELECT COUNT(*) AS present FROM codes
            WHERE code = ? AND code_type = ?
            SQL,
            'present',
            [$code, $typeId]
        );
        return is_numeric($count) && (int) $count > 0;
    }

    public function existingCodes(int $typeId): array
    {
        $existing = [];
        $codes = QueryUtils::fetchTableColumn(
            <<<'SQL'
            SELECT code FROM codes
            WHERE code_type = ?
            SQL,
            'code',
            [$typeId]
        );
        foreach ($codes as $code) {
            if (is_string($code)) {
                $existing[strtolower($code)] = true;
            }
        }
        return $existing;
    }

    public function insertEntry(CodeEntry $entry, int $typeId): int
    {
        return QueryUtils::sqlInsert(
            <<<'SQL'
            INSERT INTO codes (
                code, code_type, code_text, code_text_short, modifier, units, fee, superbill, related_code, taxrates,
                active, reportable, financial_reporting
            )
            VALUES (?, ?, ?, ?, '', 1, ?, ?, '', '', 1, 1, 1)
            SQL,
            [$entry->code, $typeId, $entry->text, $entry->shortText, $entry->fee, $entry->superbill]
        );
    }
}
