<?php

/**
 * Plan omnisyn-saved-sheet-toolbar, criterion 16 against the real database: after Reset demo the omnisyn_encounter_panel
 * rows of the demo patients are gone and a row planted for a patient that is not a demo patient remains.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\OmniSyn;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\OmniSyn\Provision\DemoPatients;
use OpenEMR\Modules\OmniSyn\Provision\DemoResetStatus;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

#[Group('omnisyn')]
#[Group('omnisyn-db')]
final class EncounterPanelResetDbTest extends DemoResetDbTestCase
{
    private function plant(int $pid, int $encounter, string $claim): void
    {
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO omnisyn_encounter_panel (pid, encounter, claim_type, care_setting, updated_by, updated_at) VALUES (?, ?, ?, ?, ?, NOW())',
            [$pid, $encounter, $claim, 'OUTPATIENT', '42']
        );
    }

    #[Test]
    public function aResetRemovesThePanelRowsOfTheDemoPatientsAndKeepsThoseOfOtherPatients(): void
    {
        $this->provisionDemo();
        $demo = self::demoPidsByPubpid();
        $this->assertSame(DemoPatients::pubpids(), array_keys($demo));
        $real = $this->createPatient('REAL-PANEL-1', 'Real', 'Panel');
        $realEncounter = $this->addChartRows($real);
        $demoEncounterA = $this->addChartRows($demo['SYN-P01']);
        $demoEncounterB = $this->addChartRows($demo['SYN-P02']);
        $this->plant($demo['SYN-P01'], $demoEncounterA, 'ONCOLOGY');
        $this->plant($demo['SYN-P02'], $demoEncounterB, 'COB');
        $this->plant($real, $realEncounter, 'CDMP');

        $outcome = $this->resetDemo();

        $this->assertSame(DemoResetStatus::Done, $outcome->status);
        $this->assertSame(0, self::rowCount('omnisyn_encounter_panel', 'pid IN (?, ?)', [$demo['SYN-P01'], $demo['SYN-P02']]), 'the demo rows are gone');
        $this->assertSame(0, self::rowCount('omnisyn_encounter_panel', 'encounter IN (?, ?)', [$demoEncounterA, $demoEncounterB]));
        $kept = self::fetchRows('SELECT claim_type FROM omnisyn_encounter_panel WHERE pid = ? AND encounter = ?', [$real, $realEncounter]);
        $this->assertCount(1, $kept, 'the row of the other patient remains');
        $this->assertSame('CDMP', $kept[0]['claim_type']);
    }
}
