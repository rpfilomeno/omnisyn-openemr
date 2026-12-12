<?php

/**
 * PatientSyncRepository against the real omnisyn_patient_sync table.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\OmniSyn;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\OmniSyn\Patient\PatientSyncRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

#[Group('omnisyn')]
#[Group('omnisyn-db')]
final class PatientSyncRepositoryTest extends OmniSynDbTestCase
{
    private const PID_A = 9_100_001;
    private const PID_B = 9_100_002;

    private PatientSyncRepository $repo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->deleteOwnRows();
        $this->repo = new PatientSyncRepository();
    }

    protected function tearDown(): void
    {
        $this->deleteOwnRows();
        parent::tearDown();
    }

    private function deleteOwnRows(): void
    {
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM omnisyn_patient_sync WHERE pid IN (?, ?)',
            [self::PID_A, self::PID_B]
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(int $pid): array
    {
        return self::fetchRows(
            'SELECT pid, patient_token, attrs_hash, synced_at FROM omnisyn_patient_sync WHERE pid = ?',
            [$pid]
        );
    }

    #[Test]
    public function aPatientNeverSyncedHasNoStoredHash(): void
    {
        $this->assertNull($this->repo->storedHash(self::PID_A));
    }

    #[Test]
    public function storeThenStoredHashRoundTripsAndKeepsTheTokenAndATimestamp(): void
    {
        $this->repo->store(self::PID_A, 'SYN-A', 'hash-one');

        $this->assertSame('hash-one', $this->repo->storedHash(self::PID_A));
        $rows = $this->rows(self::PID_A);
        $this->assertCount(1, $rows);
        $this->assertSame('SYN-A', $rows[0]['patient_token']);
        $this->assertSame('hash-one', $rows[0]['attrs_hash']);
        $seconds = QueryUtils::fetchSingleValue(
            'SELECT ABS(TIMESTAMPDIFF(SECOND, synced_at, NOW())) AS s FROM omnisyn_patient_sync WHERE pid = ?',
            's',
            [self::PID_A]
        );
        $this->assertLessThan(120, self::asInt($seconds), 'synced_at is the time of the store');
    }

    #[Test]
    public function storingAgainReplacesTheTokenAndHashOfTheSameRow(): void
    {
        $this->repo->store(self::PID_A, 'SYN-A', 'hash-one');
        $this->repo->store(self::PID_A, 'SYN-A2', 'hash-two');

        $this->assertSame('hash-two', $this->repo->storedHash(self::PID_A));
        $rows = $this->rows(self::PID_A);
        $this->assertCount(1, $rows);
        $this->assertSame('SYN-A2', $rows[0]['patient_token']);
    }

    #[Test]
    public function patientsAreKeptApart(): void
    {
        $this->repo->store(self::PID_A, 'SYN-A', 'hash-a');
        $this->repo->store(self::PID_B, 'SYN-B', 'hash-b');

        $this->assertSame('hash-a', $this->repo->storedHash(self::PID_A));
        $this->assertSame('hash-b', $this->repo->storedHash(self::PID_B));
        $this->repo->store(self::PID_B, 'SYN-B', 'hash-b2');
        $this->assertSame('hash-a', $this->repo->storedHash(self::PID_A));
    }

    #[Test]
    public function aSecondRepositoryInstanceSeesTheStoredHash(): void
    {
        $this->repo->store(self::PID_A, 'SYN-A', 'hash-one');

        $this->assertSame('hash-one', (new PatientSyncRepository())->storedHash(self::PID_A));
    }
}
