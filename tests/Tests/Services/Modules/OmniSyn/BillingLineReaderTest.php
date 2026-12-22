<?php

/**
 * QueryUtilsBillingLineReader against real billing rows (synthetic patients and encounters only). Plan
 * omnisyn-result-panel-design, criterion 23: only saved, active, non-diagnosis rows of the open patient and
 * encounter, in id order, with the fee as stored.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\OmniSyn;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\OmniSyn\Print\BillItem;
use OpenEMR\Modules\OmniSyn\Print\QueryUtilsBillingLineReader;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

#[Group('omnisyn')]
#[Group('omnisyn-db')]
final class BillingLineReaderTest extends OmniSynDbTestCase
{
    /** Marks the fixture rows (justify column), so cleanup removes only those. */
    private const MARKER = 'omnisyn-db-test-billing';
    private const PID = 9_400_001;
    private const OTHER_PID = 9_400_002;
    private const ENCOUNTER = 9_500_001;
    private const OTHER_ENCOUNTER = 9_500_002;

    private QueryUtilsBillingLineReader $reader;

    protected function setUp(): void
    {
        parent::setUp();
        $this->deleteOwnRows();
        $this->reader = new QueryUtilsBillingLineReader();
    }

    protected function tearDown(): void
    {
        $this->deleteOwnRows();
        parent::tearDown();
    }

    private function deleteOwnRows(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM billing WHERE justify = ?', [self::MARKER]);
    }

    private function insertLine(int $pid, int $encounter, string $codeType, string $code, string $text, string $fee, int $activity = 1, string $modifier = '', int $billed = 0): void
    {
        QueryUtils::sqlInsert(
            'INSERT INTO billing (date, code_type, code, pid, encounter, code_text, billed, activity, modifier, units, fee, justify) VALUES (NOW(), ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?)',
            [$codeType, $code, $pid, $encounter, $text, $billed, $activity, $modifier, $fee, self::MARKER]
        );
    }

    #[Test]
    public function onlyActiveNonDiagnosisRowsOfTheOpenPatientAndEncounterComeBackInIdOrder(): void
    {
        $this->insertLine(self::PID, self::ENCOUNTER, 'CPT4', '99213', 'second inserted first', '800.00');
        $this->insertLine(self::PID, self::ENCOUNTER, 'CPT4', '99214', 'inserted second', '700.00', modifier: '25');
        $this->insertLine(self::PID, self::ENCOUNTER, 'ICD10', 'J06.9', 'a diagnosis', '0.00');
        $this->insertLine(self::PID, self::ENCOUNTER, 'CPT4', '99215', 'deleted line', '9.00', activity: 0);
        $this->insertLine(self::OTHER_PID, self::ENCOUNTER, 'CPT4', '99216', 'other patient', '9.00');
        $this->insertLine(self::PID, self::OTHER_ENCOUNTER, 'CPT4', '99217', 'other encounter', '9.00');
        $this->insertLine(self::PID, self::ENCOUNTER, 'CPT4', '99218', 'already billed', '1.50', billed: 1);

        $lines = $this->reader->savedLines(self::PID, self::ENCOUNTER);

        $this->assertSame(['99213', '99214', '99218'], array_map(static fn (BillItem $i): string => $i->code, $lines));
        $this->assertSame(['second inserted first', 'inserted second', 'already billed'], array_map(static fn (BillItem $i): string => $i->codeText, $lines));
        $this->assertSame(['800.00', '700.00', '1.50'], array_map(static fn (BillItem $i): ?string => $i->fee, $lines), 'the fee as stored, billed and unbilled lines alike');
        $this->assertSame(['', '25', ''], array_map(static fn (BillItem $i): string => $i->modifier, $lines));
        $this->assertSame(['CPT4', 'CPT4', 'CPT4'], array_map(static fn (BillItem $i): string => $i->codeType, $lines));
    }

    #[Test]
    public function anEncounterWithNoSavedLinesGivesAnEmptyList(): void
    {
        $this->insertLine(self::OTHER_PID, self::ENCOUNTER, 'CPT4', '99216', 'other patient', '9.00');

        $this->assertSame([], $this->reader->savedLines(self::PID, self::ENCOUNTER));
        $this->assertSame([], $this->reader->savedLines(self::PID, self::OTHER_ENCOUNTER));
    }

    #[Test]
    public function aNullFeeIsReportedAsNullNotZero(): void
    {
        QueryUtils::sqlInsert(
            'INSERT INTO billing (date, code_type, code, pid, encounter, code_text, billed, activity, units, fee, justify) VALUES (NOW(), ?, ?, ?, ?, ?, 0, 1, 1, NULL, ?)',
            ['CPT4', '99213', self::PID, self::ENCOUNTER, 'no fee', self::MARKER]
        );

        $lines = $this->reader->savedLines(self::PID, self::ENCOUNTER);

        $this->assertCount(1, $lines);
        $this->assertNull($lines[0]->fee);
    }
}
