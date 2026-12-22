<?php

/**
 * Plan omnisyn-saved-sheet-toolbar, criteria 9, 11 and 15 against the real omnisyn_encounter_panel table: the upsert on
 * the unique key, the delete when both values are empty, the parse on read and the isolation between encounters. The
 * class name QueryUtilsEncounterPanelRepository (namespace OpenEMR\Modules\OmniSyn\Panel, no constructor arguments)
 * is an assumption; the plan only names the interface.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\OmniSyn;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\OmniSyn\Panel\QueryUtilsEncounterPanelRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

#[Group('omnisyn')]
#[Group('omnisyn-db')]
final class EncounterPanelRepositoryTest extends OmniSynDbTestCase
{
    private const PID = 9_200_001;
    private const OTHER_PID = 9_200_002;
    private const ENCOUNTER = 9_300_001;
    private const OTHER_ENCOUNTER = 9_300_002;

    private QueryUtilsEncounterPanelRepository $repo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->deleteOwnRows();
        $this->repo = new QueryUtilsEncounterPanelRepository();
    }

    protected function tearDown(): void
    {
        $this->deleteOwnRows();
        parent::tearDown();
    }

    private function deleteOwnRows(): void
    {
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM omnisyn_encounter_panel WHERE pid IN (?, ?)',
            [self::PID, self::OTHER_PID]
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(int $pid, int $encounter): array
    {
        return self::fetchRows(
            'SELECT pid, encounter, claim_type, care_setting, updated_by, updated_at FROM omnisyn_encounter_panel WHERE pid = ? AND encounter = ?',
            [$pid, $encounter]
        );
    }

    #[Test]
    public function nothingStoredFindsNull(): void
    {
        $this->assertNull($this->repo->find(self::PID, self::ENCOUNTER));
    }

    #[Test]
    public function rememberStoresOneRowWithTheValuesTheUserAndTheTime(): void
    {
        $at = new \DateTimeImmutable('2026-03-04 05:06:07');

        $this->repo->remember(self::PID, self::ENCOUNTER, 'ONCOLOGY', 'INPATIENT', '42', $at);

        $rows = $this->rows(self::PID, self::ENCOUNTER);
        $this->assertCount(1, $rows);
        $this->assertSame('ONCOLOGY', $rows[0]['claim_type']);
        $this->assertSame('INPATIENT', $rows[0]['care_setting']);
        $this->assertSame('42', $rows[0]['updated_by']);
        $this->assertSame('2026-03-04 05:06:07', $rows[0]['updated_at']);
        $found = $this->repo->find(self::PID, self::ENCOUNTER);
        $this->assertNotNull($found);
        $this->assertSame('ONCOLOGY', $found->claimType);
        $this->assertSame('INPATIENT', $found->careSetting);
    }

    #[Test]
    public function aSecondRememberUpdatesTheSameRow(): void
    {
        $this->repo->remember(self::PID, self::ENCOUNTER, 'ONCOLOGY', 'INPATIENT', '42', new \DateTimeImmutable('2026-03-04 05:06:07'));
        $this->repo->remember(self::PID, self::ENCOUNTER, 'COB', null, '77', new \DateTimeImmutable('2026-03-05 06:07:08'));

        $rows = $this->rows(self::PID, self::ENCOUNTER);
        $this->assertCount(1, $rows, 'the unique key keeps one row per encounter');
        $this->assertSame('COB', $rows[0]['claim_type']);
        $this->assertNull($rows[0]['care_setting']);
        $this->assertSame('77', $rows[0]['updated_by']);
        $this->assertSame('2026-03-05 06:07:08', $rows[0]['updated_at']);
    }

    #[Test]
    public function rememberingTwoEmptyValuesDeletesTheRow(): void
    {
        $this->repo->remember(self::PID, self::ENCOUNTER, 'ONCOLOGY', 'INPATIENT', '42', new \DateTimeImmutable('2026-03-04 05:06:07'));
        $this->repo->remember(self::PID, self::OTHER_ENCOUNTER, 'COB', null, '42', new \DateTimeImmutable('2026-03-04 05:06:07'));

        $this->repo->remember(self::PID, self::ENCOUNTER, null, null, '42', new \DateTimeImmutable('2026-03-04 05:06:08'));

        $this->assertSame([], $this->rows(self::PID, self::ENCOUNTER));
        $this->assertNull($this->repo->find(self::PID, self::ENCOUNTER));
        $this->assertCount(1, $this->rows(self::PID, self::OTHER_ENCOUNTER), 'another encounter keeps its row');
    }

    #[Test]
    public function rememberingTwoEmptyValuesWithNoRowStoresNothing(): void
    {
        $this->repo->remember(self::PID, self::ENCOUNTER, null, null, '42', new \DateTimeImmutable('2026-03-04 05:06:07'));

        $this->assertSame([], $this->rows(self::PID, self::ENCOUNTER));
    }

    #[Test]
    public function rowsAreKeptApartByPatientAndEncounter(): void
    {
        $at = new \DateTimeImmutable('2026-03-04 05:06:07');
        $this->repo->remember(self::PID, self::ENCOUNTER, 'ONCOLOGY', 'INPATIENT', '42', $at);
        $this->repo->remember(self::PID, self::OTHER_ENCOUNTER, 'COB', 'OUTPATIENT', '42', $at);
        $this->repo->remember(self::OTHER_PID, self::ENCOUNTER, 'CDMP', 'DAY_SURGERY', '42', $at);

        $this->assertSame('ONCOLOGY', $this->repo->find(self::PID, self::ENCOUNTER)?->claimType);
        $this->assertSame('COB', $this->repo->find(self::PID, self::OTHER_ENCOUNTER)?->claimType);
        $this->assertSame('CDMP', $this->repo->find(self::OTHER_PID, self::ENCOUNTER)?->claimType);
    }

    #[Test]
    public function findDropsStoredValuesThatAreNotOnTheKnownLists(): void
    {
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO omnisyn_encounter_panel (pid, encounter, claim_type, care_setting, updated_by, updated_at) VALUES (?, ?, ?, ?, ?, NOW())',
            [self::PID, self::ENCOUNTER, 'NOPE', 'INPATIENT', '42']
        );
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO omnisyn_encounter_panel (pid, encounter, claim_type, care_setting, updated_by, updated_at) VALUES (?, ?, ?, ?, ?, NOW())',
            [self::PID, self::OTHER_ENCOUNTER, 'ONCOLOGY', '"><script>', '42']
        );

        $first = $this->repo->find(self::PID, self::ENCOUNTER);
        $second = $this->repo->find(self::PID, self::OTHER_ENCOUNTER);

        $this->assertNotNull($first);
        $this->assertNull($first->claimType);
        $this->assertSame('INPATIENT', $first->careSetting);
        $this->assertNotNull($second);
        $this->assertSame('ONCOLOGY', $second->claimType);
        $this->assertNull($second->careSetting);
    }

    #[Test]
    public function theUniqueKeyRejectsASecondRowForTheSameEncounter(): void
    {
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO omnisyn_encounter_panel (pid, encounter, claim_type, updated_by, updated_at) VALUES (?, ?, ?, ?, NOW())',
            [self::PID, self::ENCOUNTER, 'COB', '42']
        );

        $this->expectException(\Throwable::class);
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO omnisyn_encounter_panel (pid, encounter, claim_type, updated_by, updated_at) VALUES (?, ?, ?, ?, NOW())',
            [self::PID, self::ENCOUNTER, 'CDMP', '42']
        );
    }
}
