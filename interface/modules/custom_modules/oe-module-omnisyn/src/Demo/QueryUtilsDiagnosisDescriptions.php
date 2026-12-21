<?php

/**
 * Reads ICD10 descriptions from the table the core code search uses.
 *
 * It returns the same field as core's lookup_code_descriptions() does by default (the long description), under
 * the same filters, so the text on screen is the text the core fee sheet stores on Save.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Demo;

use Doctrine\DBAL\Exception as DbalException;
use OpenEMR\Common\Database\QueryUtils;
use Psr\Log\LoggerInterface;

final readonly class QueryUtilsDiagnosisDescriptions implements DiagnosisDescriptions
{
    public function __construct(private LoggerInterface $logger)
    {
    }

    public function describe(string $type, string $code): string
    {
        if ($type !== 'ICD10' || $code === '') {
            return '';
        }
        try {
            $text = QueryUtils::fetchSingleValue(
                <<<'SQL'
                SELECT long_desc FROM icd10_dx_order_code
                WHERE formatted_dx_code = ? AND active = '1' AND valid_for_coding = '1'
                ORDER BY revision DESC
                LIMIT 1
                SQL,
                'long_desc',
                [$code]
            );
        } catch (DbalException $e) {
            $this->logger->warning('OmniSyn: could not read a diagnosis description', ['exception' => $e]);
            return '';
        }
        return is_string($text) ? $text : '';
    }
}
