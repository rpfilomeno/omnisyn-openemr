<?php

/**
 * OutboxRepository against the real omnisyn_outbox table.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\OmniSyn;

use DateTimeImmutable;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\OmniSyn\Auth\ActingRole;
use OpenEMR\Modules\OmniSyn\Client\SkipReason;
use OpenEMR\Modules\OmniSyn\Outbox\OutboxEvent;
use OpenEMR\Modules\OmniSyn\Outbox\OutboxRepository;
use OpenEMR\Modules\OmniSyn\Outbox\OutboxRow;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeClock;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

#[Group('omnisyn')]
#[Group('omnisyn-db')]
final class OutboxRepositoryTest extends OmniSynDbTestCase
{
    private const PREFIX = 'omnisyn-test-outbox-';

    private OutboxRepository $repo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->deleteOwnRows();
        $this->repo = new OutboxRepository();
    }

    protected function tearDown(): void
    {
        $this->deleteOwnRows();
        parent::tearDown();
    }

    private function deleteOwnRows(): void
    {
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM omnisyn_outbox WHERE idempotency_key LIKE ?',
            [self::PREFIX . '%']
        );
    }

    private static function at(string $text): DateTimeImmutable
    {
        return new DateTimeImmutable($text . ' UTC');
    }

    private function event(string $suffix, SkipReason $reason = SkipReason::Timeout, ActingRole $role = ActingRole::ClinicClerk): OutboxEvent
    {
        return new OutboxEvent(
            'ENC-' . $suffix,
            $reason,
            '2027-01-15T12:00:00.000Z',
            self::PREFIX . $suffix,
            'user-' . $suffix,
            $role,
            'FAC-' . $suffix,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function raw(string $suffix): array
    {
        $rows = self::fetchRows(
            'SELECT * FROM omnisyn_outbox WHERE idempotency_key = ?',
            [self::PREFIX . $suffix]
        );
        $this->assertCount(1, $rows, 'one row for ' . $suffix);
        return $rows[0];
    }

    private function idOf(string $suffix): int
    {
        return self::asInt($this->raw($suffix)['id']);
    }

    /**
     * Inserts a row directly, so created_at and the state columns are exactly what the test says.
     */
    private function insertRaw(string $suffix, string $createdAt, ?string $recordedAt = null, string $reason = 'TIMEOUT', string $role = 'CLINIC_CLERK', ?int $status = null): int
    {
        return QueryUtils::sqlInsert(
            <<<'SQL'
            INSERT INTO omnisyn_outbox (
                encounter_ref,
                reason,
                occurred_at,
                idempotency_key,
                actor_user_id,
                actor_role,
                facility_token,
                attempts,
                next_attempt_at,
                last_http_status,
                recorded_at,
                created_at
            )
            VALUES (?, ?, '2027-01-15T12:00:00.000Z', ?, 'u', ?, 'FAC', 0, ?, ?, ?, ?)
            SQL,
            ['ENC-' . $suffix, $reason, self::PREFIX . $suffix, $role, $createdAt, $status, $recordedAt, $createdAt]
        );
    }

    /**
     * @param list<OutboxRow> $rows
     * @return list<string> the idempotency keys of our own rows, in the order returned
     */
    private function ownKeys(array $rows): array
    {
        $keys = [];
        foreach ($rows as $row) {
            if (str_starts_with($row->event->idempotencyKey, self::PREFIX)) {
                $keys[] = substr($row->event->idempotencyKey, strlen(self::PREFIX));
            }
        }
        return $keys;
    }

    #[Test]
    public function enqueueStoresTheEventExactlyAndReturnsTheNewId(): void
    {
        $now = self::at('2027-01-15 12:00:00');
        $id = $this->repo->enqueue($this->event('a', SkipReason::Http5xx, ActingRole::ClinicDoctor), $now);

        $this->assertIsInt($id);
        $row = $this->raw('a');
        $this->assertSame($id, self::asInt($row['id']));
        $this->assertSame('ENC-a', $row['encounter_ref']);
        $this->assertSame('HTTP_5XX', $row['reason']);
        $this->assertSame('2027-01-15T12:00:00.000Z', $row['occurred_at']);
        $this->assertSame('user-a', $row['actor_user_id']);
        $this->assertSame('CLINIC_DOCTOR', $row['actor_role']);
        $this->assertSame('FAC-a', $row['facility_token']);
        $this->assertSame(0, self::asInt($row['attempts']));
        $this->assertSame('2027-01-15 12:00:00', $row['next_attempt_at']);
        $this->assertSame('2027-01-15 12:00:00', $row['created_at']);
        $this->assertNull($row['recorded_at']);
        $this->assertNull($row['last_http_status']);
    }

    #[Test]
    public function aSecondEnqueueWithTheSameIdempotencyKeyReturnsNullAndLeavesOneUntouchedRow(): void
    {
        $first = $this->repo->enqueue($this->event('dup', SkipReason::Timeout), self::at('2027-01-15 12:00:00'));
        $this->assertIsInt($first);
        $this->repo->markFailed($first, self::at('2027-01-15 12:05:00'), 503);

        $second = $this->repo->enqueue($this->event('dup', SkipReason::NetworkError, ActingRole::ClinicDoctor), self::at('2027-01-16 08:00:00'));

        $this->assertNull($second);
        $count = self::asInt(QueryUtils::fetchSingleValue(
            'SELECT COUNT(*) AS n FROM omnisyn_outbox WHERE idempotency_key = ?',
            'n',
            [self::PREFIX . 'dup']
        ));
        $this->assertSame(1, $count);
        $row = $this->raw('dup');
        $this->assertSame('TIMEOUT', $row['reason'], 'the first event stays as it was');
        $this->assertSame('CLINIC_CLERK', $row['actor_role']);
        $this->assertSame(1, self::asInt($row['attempts']));
        $this->assertSame('2027-01-15 12:00:00', $row['created_at']);
    }

    #[Test]
    public function dueReturnsOldestFirstByIdAndHonoursTheLimit(): void
    {
        $now = self::at('2027-01-15 12:00:00');
        foreach (['o1', 'o2', 'o3'] as $suffix) {
            $this->repo->enqueue($this->event($suffix), $now);
        }
        $due = $this->repo->due($now, 1000);
        $this->assertSame(['o1', 'o2', 'o3'], $this->ownKeys($due), 'insertion (id) order');

        // Rows from outside this test, if any, sort first: widen the limit by their number.
        $others = count($due) - 3;
        $limited = $this->repo->due($now, $others + 2);
        $this->assertCount($others + 2, $limited);
        $this->assertSame(['o1', 'o2'], $this->ownKeys($limited));

        $this->assertSame([], $this->repo->due($now, 0));
    }

    #[Test]
    public function dueReturnsTheStoredFieldsOfEachRow(): void
    {
        $now = self::at('2027-01-15 12:00:00');
        $id = $this->repo->enqueue($this->event('f', SkipReason::SchemaMismatch, ActingRole::ClinicDoctor), $now);
        $this->assertIsInt($id);
        $this->repo->markFailed($id, $now, 502);

        $mine = null;
        foreach ($this->repo->due($now, 1000) as $row) {
            if ($row->id === $id) {
                $mine = $row;
            }
        }

        $this->assertInstanceOf(OutboxRow::class, $mine);
        $this->assertSame(1, $mine->attempts);
        $this->assertSame(502, $mine->lastHttpStatus);
        $this->assertSame('ENC-f', $mine->event->encounterRef);
        $this->assertSame(SkipReason::SchemaMismatch, $mine->event->reason);
        $this->assertSame('2027-01-15T12:00:00.000Z', $mine->event->occurredAt);
        $this->assertSame(self::PREFIX . 'f', $mine->event->idempotencyKey);
        $this->assertSame('user-f', $mine->event->actorUserId);
        $this->assertSame(ActingRole::ClinicDoctor, $mine->event->actorRole);
        $this->assertSame('FAC-f', $mine->event->facilityToken);
    }

    #[Test]
    public function dueLeavesOutRowsNotYetDueAndRowsAlreadyRecorded(): void
    {
        $now = self::at('2027-01-15 12:00:00');
        foreach (['p1', 'p2', 'p3'] as $suffix) {
            $this->repo->enqueue($this->event($suffix), $now);
        }
        $this->repo->markFailed($this->idOf('p2'), self::at('2027-01-15 12:00:01'), null);
        $this->repo->markRecorded($this->idOf('p3'), $now);

        $this->assertSame(['p1'], $this->ownKeys($this->repo->due($now, 1000)), 'p2 is one second early, p3 is recorded');
        $this->assertSame(['p1', 'p2'], $this->ownKeys($this->repo->due(self::at('2027-01-15 12:00:01'), 1000)), 'due at its exact time');
    }

    #[Test]
    public function markFailedCountsEachAttemptSchedulesTheNextAndKeepsTheLastStatus(): void
    {
        $now = self::at('2027-01-15 12:00:00');
        $id = $this->repo->enqueue($this->event('m'), $now);
        $this->assertIsInt($id);

        $this->repo->markFailed($id, self::at('2027-01-15 12:01:00'), 503);
        $row = $this->raw('m');
        $this->assertSame(1, self::asInt($row['attempts']));
        $this->assertSame('2027-01-15 12:01:00', $row['next_attempt_at']);
        $this->assertSame(503, self::asInt($row['last_http_status']));
        $this->assertNull($row['recorded_at']);

        $this->repo->markFailed($id, self::at('2027-01-15 12:03:00'), null);
        $row = $this->raw('m');
        $this->assertSame(2, self::asInt($row['attempts']));
        $this->assertSame('2027-01-15 12:03:00', $row['next_attempt_at']);
        $this->assertNull($row['last_http_status'], 'a failure without a status clears the last status');
        $this->assertSame('2027-01-15 12:00:00', $row['created_at'], 'created_at never moves');
    }

    #[Test]
    public function aRowIsNeverAbandonedHoweverManyAttemptsFailed(): void
    {
        $now = self::at('2027-01-15 12:00:00');
        $id = $this->repo->enqueue($this->event('n'), $now);
        $this->assertIsInt($id);
        for ($i = 0; $i < 30; $i++) {
            $this->repo->markFailed($id, $now, 500);
        }

        $this->assertSame(30, self::asInt($this->raw('n')['attempts']));
        $this->assertContains('n', $this->ownKeys($this->repo->due($now, 1000)));
    }

    #[Test]
    public function markRecordedStampsTheTimeAndTheRowLeavesTheQueue(): void
    {
        $now = self::at('2027-01-15 12:00:00');
        $id = $this->repo->enqueue($this->event('r'), $now);
        $this->assertIsInt($id);

        $this->repo->markRecorded($id, self::at('2027-01-15 12:30:00'));

        $row = $this->raw('r');
        $this->assertSame('2027-01-15 12:30:00', $row['recorded_at']);
        $this->assertSame(0, self::asInt($row['attempts']));
        $this->assertNotContains('r', $this->ownKeys($this->repo->due(self::at('2030-01-01 00:00:00'), 1000)));
    }

    #[Test]
    public function statsCountsWaitingRowsAndTheOnesOlderThanTwentyFourHoursAtTheExactBoundary(): void
    {
        $now = self::at('2027-01-15 12:00:00');
        $repo = new OutboxRepository(new FakeClock($now->getTimestamp()));
        $before = $repo->stats();

        $this->insertRaw('s1', '2027-01-14 11:59:59');                              // 24h + 1s: stale
        $this->insertRaw('s2', '2027-01-14 12:00:00');                              // exactly 24h: not stale
        $this->insertRaw('s3', '2027-01-14 12:00:01');                              // 24h - 1s: not stale
        $this->insertRaw('s4', '2027-01-01 00:00:00');                              // long ago: stale
        $this->insertRaw('s5', '2027-01-01 00:00:00', '2027-01-02 00:00:00');       // old but recorded: counted nowhere

        $after = $repo->stats();

        $this->assertSame(4, $after->waiting - $before->waiting);
        $this->assertSame(2, $after->staleOverDay - $before->staleOverDay);
    }

    #[Test]
    public function statsStaleCountFollowsTheInjectedClock(): void
    {
        $this->insertRaw('c1', '2027-01-14 12:00:00');
        $early = new OutboxRepository(new FakeClock(self::at('2027-01-15 12:00:00')->getTimestamp()));
        $late = new OutboxRepository(new FakeClock(self::at('2027-01-15 12:00:01')->getTimestamp()));

        $this->assertSame(1, $late->stats()->staleOverDay - $early->stats()->staleOverDay);
    }

    #[Test]
    public function statsReportsTheLastHttpStatusOfTheNewestWaitingRowThatHasOne(): void
    {
        $repo = new OutboxRepository();
        $this->insertRaw('l1', '2027-01-15 12:00:00', null, 'TIMEOUT', 'CLINIC_CLERK', 401);
        $this->insertRaw('l2', '2027-01-15 12:00:00', null, 'TIMEOUT', 'CLINIC_CLERK', 503);
        $this->insertRaw('l3', '2027-01-15 12:00:00');                               // no status: skipped over
        $this->insertRaw('l4', '2027-01-15 12:00:00', '2027-01-15 13:00:00', 'TIMEOUT', 'CLINIC_CLERK', 418); // recorded: ignored

        $this->assertSame(503, $repo->stats()->lastHttpStatus);
    }

    #[Test]
    public function withheldRowsWithAnUnknownReasonOrRoleAreCountedAsWaitingButNeverDelivered(): void
    {
        $now = self::at('2027-01-15 12:00:00');
        $repo = new OutboxRepository(new FakeClock($now->getTimestamp()));
        $before = $repo->stats();
        $this->insertRaw('w1', '2027-01-15 11:00:00', null, 'NOT_A_REASON');
        $this->insertRaw('w2', '2027-01-15 11:00:00', null, 'TIMEOUT', 'NOT_A_ROLE');
        $this->insertRaw('w3', '2027-01-14 11:00:00', null, 'NOT_A_REASON');         // also stale
        $this->insertRaw('w4', '2027-01-15 11:00:00');

        $after = $repo->stats();

        $this->assertSame(4, $after->waiting - $before->waiting);
        $this->assertSame(1, $after->staleOverDay - $before->staleOverDay);
        $this->assertSame(['w4'], $this->ownKeys($repo->due($now, 1000)), 'only the well-formed row is handed out');
    }

    #[Test]
    public function theDefaultClockIsTheSystemClock(): void
    {
        $repo = new OutboxRepository();
        $before = $repo->stats();
        $this->insertRaw('d1', (new DateTimeImmutable('-25 hours'))->format('Y-m-d H:i:s'));
        $this->insertRaw('d2', (new DateTimeImmutable('-23 hours'))->format('Y-m-d H:i:s'));

        $after = $repo->stats();

        $this->assertSame(2, $after->waiting - $before->waiting);
        $this->assertSame(1, $after->staleOverDay - $before->staleOverDay);
    }
}
