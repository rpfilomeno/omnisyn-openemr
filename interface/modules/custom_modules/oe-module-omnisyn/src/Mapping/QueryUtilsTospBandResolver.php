<?php

/**
 * TospBandResolver over the codes and code_types tables. One batched read for all codes of a check.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Mapping;

use Doctrine\DBAL\Exception as DbalException;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use Psr\Log\LoggerInterface;

final readonly class QueryUtilsTospBandResolver implements TospBandResolver
{
    /**
     * @param string $manifestPath data/catalogue/manifest.json, the source of the band vocabulary
     */
    public function __construct(private LoggerInterface $logger, private string $manifestPath)
    {
    }

    /**
     * One read for all codes. When the database or the manifest cannot be read the cause is logged and no band is
     * known, so every code is sent unchanged, exactly as before the band translation existed; the check itself is not
     * broken by it.
     */
    public function bands(array $codes, array $codeTypes): array
    {
        $codes = array_values(array_unique($codes));
        if ($codes === [] || $codeTypes === []) {
            return [];
        }
        // Only the placeholder lists are built at run time; every value is bound.
        $sql = str_replace(
            ['@types', '@codes'],
            [$this->placeholders(count($codeTypes)), $this->placeholders(count($codes))],
            <<<'SQL'
            SELECT c.code AS code, c.code_text_short AS short_text
            FROM codes c
            JOIN code_types t ON t.ct_id = c.code_type
            WHERE c.active = 1 AND t.ct_key IN (@types) AND c.code IN (@codes)
            ORDER BY c.id
            SQL
        );
        try {
            $vocabulary = TospBand::load($this->manifestPath);
            $rows = QueryUtils::fetchRecords($sql, [...$codeTypes, ...$codes]);
        } catch (SqlQueryException | DbalException | \UnexpectedValueException $e) {
            $this->logger->error('The TOSP bands of the fee sheet codes could not be read; the codes are sent unchanged', ['exception' => $e]);
            return [];
        }
        $bands = [];
        foreach ($rows as $row) {
            $code = $row['code'] ?? null;
            $shortText = $row['short_text'] ?? null;
            if (!is_string($code) || !is_string($shortText) || isset($bands[strtoupper($code)])) {
                continue;
            }
            $band = $vocabulary->fromShortText($shortText);
            if ($band !== null) {
                $bands[strtoupper($code)] = $band;
            }
        }
        return $bands;
    }

    private function placeholders(int $count): string
    {
        return implode(', ', array_fill(0, $count, '?'));
    }
}
