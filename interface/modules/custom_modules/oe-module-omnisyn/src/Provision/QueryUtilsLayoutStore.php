<?php

/**
 * LayoutStore over patient_data and layout_options.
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

final readonly class QueryUtilsLayoutStore implements LayoutStore
{
    private const FORM_ID = 'DEM';
    private const ANCHOR_FIELD = 'language';
    private const TEXT_DATA_TYPE = 2;

    public function columnExists(string $field): bool
    {
        QueryUtils::clearSchemaCache();
        return in_array($field, QueryUtils::listTableFields('patient_data'), true);
    }

    public function addColumn(string $field): void
    {
        if (preg_match('/^[A-Za-z0-9_]+$/D', $field) !== 1) {
            throw new \InvalidArgumentException('The field id is not a plain identifier.');
        }
        QueryUtils::sqlStatementThrowException('ALTER TABLE ' . QueryUtils::escapeTableName('patient_data') . ' ADD `' . $field . '` TEXT');
        QueryUtils::clearSchemaCache();
    }

    public function layoutRowExists(string $field): bool
    {
        $count = QueryUtils::fetchSingleValue(
            <<<'SQL'
            SELECT COUNT(*) AS present FROM layout_options
            WHERE form_id = ? AND field_id = ?
            SQL,
            'present',
            [self::FORM_ID, $field]
        );
        return is_numeric($count) && (int) $count > 0;
    }

    public function demographicsGroup(): ?string
    {
        $group = QueryUtils::fetchSingleValue(
            <<<'SQL'
            SELECT group_id FROM layout_options
            WHERE form_id = ? AND field_id = ?
            ORDER BY seq
            LIMIT 1
            SQL,
            'group_id',
            [self::FORM_ID, self::ANCHOR_FIELD]
        );
        if (is_string($group) && $group !== '') {
            return $group;
        }
        $lowest = QueryUtils::fetchSingleValue(
            <<<'SQL'
            SELECT MIN(group_id) AS lowest FROM layout_options
            WHERE form_id = ?
            SQL,
            'lowest',
            [self::FORM_ID]
        );
        return is_string($lowest) && $lowest !== '' ? $lowest : null;
    }

    public function addTextField(string $field, string $title, string $group): void
    {
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            INSERT INTO layout_options (
                form_id, field_id, group_id, title, seq, data_type, uor, source
            )
            SELECT
                ?,
                ?,
                ?,
                ?,
                COALESCE(MAX(seq), 0) + 1,
                ?,
                1,
                'F'
            FROM layout_options
            WHERE form_id = ? AND group_id = ?
            SQL,
            [self::FORM_ID, $field, $group, $title, self::TEXT_DATA_TYPE, self::FORM_ID, $group]
        );
    }
}
