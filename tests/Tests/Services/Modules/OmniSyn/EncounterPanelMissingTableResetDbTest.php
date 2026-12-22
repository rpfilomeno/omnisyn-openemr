<?php

/**
 * Plan omnisyn-saved-sheet-toolbar, criterion A: a demo reset on a site whose omnisyn_encounter_panel table does not exist yet (module not re-provisioned) completes like one with the table. The table is dropped inside each test and recreated from table.sql in a finally block.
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
use OpenEMR\Modules\OmniSyn\Provision\DemoResetResult;
use OpenEMR\Modules\OmniSyn\Provision\DemoResetStatus;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

#[Group('omnisyn')]
#[Group('omnisyn-db')]
final class EncounterPanelMissingTableResetDbTest extends DemoResetDbTestCase
{
    private static function dropPanelTable(): void
    {
        QueryUtils::sqlStatementThrowException('DROP TABLE IF EXISTS `omnisyn_encounter_panel`');
        QueryUtils::clearSchemaCache();
    }

    private static function recreatePanelTable(): void
    {
        self::installTableSql();
        QueryUtils::clearSchemaCache();
    }

    /**
     * Plants one chart, one outbox row and one sync row on the first demo patient.
     */
    private function plantDemoChart(): void
    {
        $demo = self::demoPidsByPubpid();
        $this->assertSame(DemoPatients::pubpids(), array_keys($demo));
        $pid = $demo['SYN-P01'];
        $encounter = $this->addChartRows($pid);
        $this->addOutboxRow($this->encounterRef($pid, $encounter), 'panel-missing-' . $pid);
        $this->addSyncRow($pid);
    }

    /**
     * @return array<string, mixed> the fields of the result that do not depend on how often a reset ran before
     */
    private static function comparable(DemoResetResult $result): array
    {
        return [
            'patientsDeleted' => $result->patientsDeleted,
            'deletedByTable' => $result->deletedByTable,
            'patientsCreated' => $result->patientsCreated,
            'outboxRemoved' => $result->outboxRemoved,
            'syncRemoved' => $result->syncRemoved,
            'overridesRemoved' => $result->overridesRemoved,
            'groupsFailed' => $result->groupsFailed,
        ];
    }

    #[Test]
    public function aResetWithoutThePanelTableCompletesWithTheSameResultAsWithIt(): void
    {
        $this->provisionDemo();
        // A priming reset with the table present removes whatever demo chart the database already holds, so both
        // measured resets start from the same state: freshly seeded patients plus the rows planted below.
        $this->assertSame(DemoResetStatus::Done, $this->resetDemo()->status);
        $this->plantDemoChart();
        $with = $this->resetDemo();
        $this->assertSame(DemoResetStatus::Done, $with->status);
        $expected = self::comparable($this->resultOf($with));
        $this->assertSame(1, $expected['outboxRemoved']);
        $this->assertSame(1, $expected['syncRemoved']);

        $this->plantDemoChart();
        $eventsBefore = $this->demoResetEvents();
        self::dropPanelTable();
        try {
            $this->assertFalse(QueryUtils::existsTable('omnisyn_encounter_panel'));
            $without = $this->resetDemo();
        } finally {
            self::recreatePanelTable();
        }

        $this->assertSame(DemoResetStatus::Done, $without->status);
        $this->assertSame($expected, self::comparable($this->resultOf($without)));
        $this->assertSame($eventsBefore + 1, $this->demoResetEvents(), 'the reset was audited once, so it was not rolled back');
        $this->assertTrue(QueryUtils::existsTable('omnisyn_encounter_panel'), 'the table is back for the other tests');
    }

    #[Test]
    public function aResetWithoutThePanelTableRecreatesTheDemoPatientsAndRemovesTheOldRows(): void
    {
        $this->provisionDemo();
        $encountersBefore = self::rowCount('form_encounter', 'pid = ?', [self::demoPidsByPubpid()['SYN-P01']]);
        $this->plantDemoChart();
        $this->assertSame($encountersBefore + 1, self::rowCount('form_encounter', 'pid = ?', [self::demoPidsByPubpid()['SYN-P01']]), 'the planted encounter is there');

        self::dropPanelTable();
        try {
            $outcome = $this->resetDemo();
        } finally {
            self::recreatePanelTable();
        }

        $this->assertSame(DemoResetStatus::Done, $outcome->status);
        $result = $this->resultOf($outcome);
        $this->assertSame(count(DemoPatients::all()), $result->patientsDeleted);
        $this->assertSame(count(DemoPatients::all()), $result->patientsCreated);
        $this->assertSame(DemoPatients::pubpids(), array_keys(self::demoPidsByPubpid()), 'the demo patients exist again');
        $this->assertSame(0, self::rowCount('omnisyn_outbox', 'idempotency_key LIKE ?', ['panel-missing-%']), 'the demo outbox row is gone');
        $this->assertSame(0, self::rowCount('omnisyn_patient_sync', 'patient_token = ? AND attrs_hash = ?', ['tok', 'hash']), 'the planted sync row is gone');
        foreach (self::demoPidsByPubpid() as $pubpid => $pid) {
            $this->assertSame(0, self::rowCount('form_encounter', 'pid = ?', [$pid]), $pubpid . ' starts without encounters');
        }
    }
}
