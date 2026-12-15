<?php

/**
 * CatalogueExtras over prices, icd10_dx_order_code, list_options and code_types.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision\Catalogue;

use OpenEMR\Common\Database\QueryUtils;

final readonly class QueryUtilsCatalogueExtras implements CatalogueExtras
{
    private const SUPERBILL_LIST = 'superbill';

    public function insertPrice(int $codeId, string $price): void
    {
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            INSERT INTO prices (pr_id, pr_selector, pr_level, pr_price)
            VALUES (?, '', 'standard', ?)
            SQL,
            [(string) $codeId, $price]
        );
    }

    public function tableExists(string $table): bool
    {
        return QueryUtils::existsTable($table);
    }

    public function diagnosisExists(string $formattedCode): bool
    {
        $count = QueryUtils::fetchSingleValue(
            <<<'SQL'
            SELECT COUNT(*) AS present FROM icd10_dx_order_code
            WHERE formatted_dx_code = ? AND active = 1
            SQL,
            'present',
            [$formattedCode]
        );
        return is_numeric($count) && (int) $count > 0;
    }

    public function insertDiagnosis(DiagnosisEntry $diagnosis): void
    {
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            INSERT INTO icd10_dx_order_code (dx_code, formatted_dx_code, valid_for_coding, short_desc, long_desc, active, revision)
            VALUES (?, ?, '1', ?, ?, 1, 0)
            SQL,
            [$diagnosis->dxCode, $diagnosis->formattedCode, $diagnosis->shortText, $diagnosis->longText]
        );
    }

    public function superbillExists(string $optionId): bool
    {
        $count = QueryUtils::fetchSingleValue(
            <<<'SQL'
            SELECT COUNT(*) AS present FROM list_options
            WHERE list_id = ? AND option_id = ?
            SQL,
            'present',
            [self::SUPERBILL_LIST, $optionId]
        );
        return is_numeric($count) && (int) $count > 0;
    }

    public function insertSuperbill(CatalogueSuperbill $option): void
    {
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            INSERT INTO list_options (list_id, option_id, title, seq, activity)
            VALUES (?, ?, ?, ?, 1)
            SQL,
            [self::SUPERBILL_LIST, $option->optionId, $option->title, $option->sequence]
        );
    }

    public function activateCodeType(string $typeKey): bool
    {
        $active = QueryUtils::fetchSingleValue(
            <<<'SQL'
            SELECT ct_active FROM code_types
            WHERE ct_key = ?
            SQL,
            'ct_active',
            [$typeKey]
        );
        if (!is_numeric($active) || (int) $active !== 0) {
            return false;
        }
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            UPDATE code_types SET ct_active = 1
            WHERE ct_key = ? AND ct_active = 0
            SQL,
            [$typeKey]
        );
        return true;
    }
}
