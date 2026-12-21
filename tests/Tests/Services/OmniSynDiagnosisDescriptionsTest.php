<?php

/**
 * DB-backed test of the OmniSyn module's diagnosis description store: the real SQL of
 * QueryUtilsDiagnosisDescriptions against icd10_dx_order_code, and agreement with the description core's
 * lookup_code_descriptions() returns for the same code (the text the fee sheet stores on Save).
 *
 * Assumes: the default test database with the standard code_types row ICD10 (ct_external = 1). It inserts rows for
 * one unique code and removes them in tearDown; no other row is read or changed.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services;

require_once dirname(__DIR__) . '/Isolated/Modules/OmniSyn/Support/autoload.php';

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\OmniSyn\Demo\QueryUtilsDiagnosisDescriptions;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class OmniSynDiagnosisDescriptionsTest extends TestCase
{
    private string $code = '';

    protected function setUp(): void
    {
        require_once dirname(__DIR__, 3) . '/custom/code_types.inc.php';

        // A code no real ICD10 release uses, unique per run.
        $this->code = 'ZQ' . random_int(10000, 99999);
        $this->removeRows();
        $rows = [
            // [revision, active, valid_for_coding, long_desc]
            [1, 1, '1', 'Old revision text'],
            [2, 1, '1', 'Newest valid text'],
            [3, 0, '1', 'Inactive newest text'],
            [4, 1, '0', 'Not valid for coding newest text'],
        ];
        foreach ($rows as [$revision, $active, $valid, $text]) {
            QueryUtils::sqlInsert(
                'INSERT INTO icd10_dx_order_code (dx_code, formatted_dx_code, valid_for_coding, short_desc, long_desc, active, revision) '
                . 'VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$this->code, $this->code, $valid, 'short', $text, $active, $revision]
            );
        }
    }

    protected function tearDown(): void
    {
        $this->removeRows();
    }

    private function removeRows(): void
    {
        if ($this->code !== '') {
            QueryUtils::sqlStatementThrowException(
                'DELETE FROM icd10_dx_order_code WHERE formatted_dx_code = ?',
                [$this->code]
            );
        }
    }

    private function store(): QueryUtilsDiagnosisDescriptions
    {
        return new QueryUtilsDiagnosisDescriptions(new NullLogger());
    }

    public function testReturnsTheNewestActiveValidLongDescription(): void
    {
        $this->assertSame('Newest valid text', $this->store()->describe('ICD10', $this->code));
    }

    public function testAnUnknownCodeGivesAnEmptyString(): void
    {
        $this->assertSame('', $this->store()->describe('ICD10', $this->code . 'X'));
    }

    public function testANonDiagnosisTypeGivesAnEmptyStringEvenForAStoredCode(): void
    {
        $this->assertSame('', $this->store()->describe('CPT4', $this->code));
        $this->assertSame('', $this->store()->describe('HCPCS', $this->code));
    }

    public function testTheTextEqualsWhatCoreLookupCodeDescriptionsReturns(): void
    {
        $core = lookup_code_descriptions('ICD10:' . $this->code . ':');
        $this->assertSame('Newest valid text', $core);
        $this->assertSame($core, $this->store()->describe('ICD10', $this->code));
    }
}
