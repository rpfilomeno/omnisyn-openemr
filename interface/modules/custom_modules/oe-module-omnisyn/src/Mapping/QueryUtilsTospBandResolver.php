<?php

/**
 * TospBandResolver over the codes and code_types tables. At most one indexed read per distinct code.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Mapping;

use OpenEMR\Common\Database\QueryUtils;

final readonly class QueryUtilsTospBandResolver implements TospBandResolver
{
    public function bands(array $codes, array $codeTypes): array
    {
        $bands = [];
        foreach (array_unique($codes) as $code) {
            $rows = QueryUtils::fetchRecords(
                <<<'SQL'
                SELECT t.ct_key AS type_key, c.code_text_short AS short_text
                FROM codes c
                JOIN code_types t ON t.ct_id = c.code_type
                WHERE c.code = ? AND c.active = 1
                ORDER BY c.id
                SQL,
                [$code]
            );
            foreach ($rows as $row) {
                $typeKey = $row['type_key'] ?? null;
                $shortText = $row['short_text'] ?? null;
                if (!is_string($typeKey) || !is_string($shortText) || !in_array(strtoupper($typeKey), $codeTypes, true)) {
                    continue;
                }
                $band = TospBand::fromShortText($shortText);
                if ($band !== null) {
                    $bands[strtoupper($code)] = $band;
                    break;
                }
            }
        }
        return $bands;
    }
}
