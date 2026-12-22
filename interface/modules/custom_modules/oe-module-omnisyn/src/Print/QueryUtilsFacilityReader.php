<?php

/**
 * FacilityReader over the facility table.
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

final readonly class QueryUtilsFacilityReader implements FacilityReader
{
    public function forFacility(int $facilityId): ?Facility
    {
        $rows = QueryUtils::fetchRecords(
            <<<'SQL'
            SELECT
                `name`,
                street,
                city,
                `state`,
                postal_code,
                phone
            FROM facility
            WHERE id = ?
            LIMIT 1
            SQL,
            [$facilityId]
        );
        $row = $rows[0] ?? null;
        if (!is_array($row)) {
            return null;
        }
        $parts = array_values(array_filter([
            self::text($row['street'] ?? null),
            self::text($row['city'] ?? null),
            self::text($row['state'] ?? null),
            self::text($row['postal_code'] ?? null),
        ], static fn (string $part): bool => $part !== ''));
        return new Facility(
            self::nullable(self::text($row['name'] ?? null)),
            self::nullable(implode(', ', $parts)),
            self::nullable(self::text($row['phone'] ?? null)),
        );
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }

    private static function nullable(string $value): ?string
    {
        return $value === '' ? null : $value;
    }
}
