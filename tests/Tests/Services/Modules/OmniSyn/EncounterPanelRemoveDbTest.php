<?php

/**
 * Plan omnisyn-saved-sheet-toolbar, criterion C: removeEncounterPanels removes only the rows of the given patients and returns how many it removed.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\OmniSyn;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\OmniSyn\Provision\QueryUtilsDemoModuleRowStore;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

#[Group('omnisyn')]
#[Group('omnisyn-db')]
final class EncounterPanelRemoveDbTest extends OmniSynDbTestCase
{
    private const PID_A = 9_400_001;
    private const PID_B = 9_400_002;
    private const PID_C = 9_400_003;

    protected function setUp(): void
    {
        parent::setUp();
        $this->deleteOwnRows();
    }

    protected function tearDown(): void
    {
        $this->deleteOwnRows();
        parent::tearDown();
    }

    private function deleteOwnRows(): void
    {
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM omnisyn_encounter_panel WHERE pid IN (?, ?, ?)',
            [self::PID_A, self::PID_B, self::PID_C]
        );
    }

    private function plant(int $pid, int $encounter, string $claim): void
    {
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO omnisyn_encounter_panel (pid, encounter, claim_type, care_setting, updated_by, updated_at) VALUES (?, ?, ?, ?, ?, NOW())',
            [$pid, $encounter, $claim, 'OUTPATIENT', '42']
        );
    }

    private function remaining(int $pid): int
    {
        return count(self::fetchRows('SELECT id FROM omnisyn_encounter_panel WHERE pid = ?', [$pid]));
    }

    #[Test]
    public function itRemovesOnlyTheRowsOfTheGivenPatientsAndReturnsTheNumberRemoved(): void
    {
        $this->plant(self::PID_A, 9_500_001, 'ONCOLOGY');
        $this->plant(self::PID_A, 9_500_002, 'COB');
        $this->plant(self::PID_B, 9_500_003, 'CDMP');
        $this->plant(self::PID_C, 9_500_004, 'ONCOLOGY');

        $removed = (new QueryUtilsDemoModuleRowStore())->removeEncounterPanels([self::PID_A, self::PID_B]);

        $this->assertSame(3, $removed);
        $this->assertSame(0, $this->remaining(self::PID_A));
        $this->assertSame(0, $this->remaining(self::PID_B));
        $kept = self::fetchRows('SELECT encounter, claim_type FROM omnisyn_encounter_panel WHERE pid = ?', [self::PID_C]);
        $this->assertCount(1, $kept, 'the row of the patient that was not named remains');
        $this->assertSame('ONCOLOGY', $kept[0]['claim_type']);
        $this->assertSame(9_500_004, self::asInt($kept[0]['encounter']));
    }

    #[Test]
    public function aPatientWithoutRowsAndAnEmptyListRemoveNothing(): void
    {
        $this->plant(self::PID_C, 9_500_004, 'ONCOLOGY');
        $store = new QueryUtilsDemoModuleRowStore();

        $this->assertSame(0, $store->removeEncounterPanels([self::PID_A]));
        $this->assertSame(0, $store->removeEncounterPanels([]));

        $this->assertSame(1, $this->remaining(self::PID_C));
    }
}
