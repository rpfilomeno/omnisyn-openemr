<?php

/**
 * DbCircuitStateStore against the real omnisyn_circuit table.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\OmniSyn;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\OmniSyn\Client\CircuitSnapshot;
use OpenEMR\Modules\OmniSyn\Client\CircuitState;
use OpenEMR\Modules\OmniSyn\Client\DbCircuitStateStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

#[Group('omnisyn')]
#[Group('omnisyn-db')]
final class DbCircuitStateStoreTest extends OmniSynDbTestCase
{
    /** @var list<array<string, mixed>> */
    private array $backup = [];

    private DbCircuitStateStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->backup = self::backupTable('omnisyn_circuit');
        QueryUtils::sqlStatementThrowException('DELETE FROM omnisyn_circuit');
        $this->store = new DbCircuitStateStore();
    }

    protected function tearDown(): void
    {
        self::restoreTable('omnisyn_circuit', $this->backup);
        parent::tearDown();
    }

    private function token(): ?string
    {
        $value = QueryUtils::fetchSingleValue('SELECT probe_token FROM omnisyn_circuit WHERE id = 1', 'probe_token');
        return is_string($value) ? $value : null;
    }

    private function rowCount(): int
    {
        return self::countRows('omnisyn_circuit');
    }

    #[Test]
    public function anEmptyTableReadsAsClosed(): void
    {
        $snapshot = $this->store->get();

        $this->assertSame(CircuitState::Closed, $snapshot->state);
        $this->assertSame(0, $snapshot->consecutiveFailures);
        $this->assertNull($snapshot->openedAt);
        $this->assertNull($snapshot->probeStartedAt);
        $this->assertSame(0, $this->rowCount(), 'reading never creates the row');
    }

    /**
     * @return iterable<string, array{CircuitSnapshot}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function snapshotsProvider(): iterable
    {
        yield 'closed' => [new CircuitSnapshot(CircuitState::Closed, 0, null, null)];
        yield 'closed with failures' => [new CircuitSnapshot(CircuitState::Closed, 4, null, null)];
        yield 'open' => [new CircuitSnapshot(CircuitState::Open, 5, 1_800_000_000, null)];
        yield 'half open' => [new CircuitSnapshot(CircuitState::HalfOpen, 5, 1_800_000_000, 1_800_000_061)];
    }

    #[Test]
    #[DataProvider('snapshotsProvider')]
    public function putThenGetRoundTripsEveryField(CircuitSnapshot $snapshot): void
    {
        $this->store->put($snapshot);

        $this->assertEquals($snapshot, (new DbCircuitStateStore())->get(), 'a second store instance sees the same state');
        $this->assertSame(1, $this->rowCount());
    }

    #[Test]
    public function putOverwritesTheSingleRowThroughTheStateTransitions(): void
    {
        $steps = [
            new CircuitSnapshot(CircuitState::Closed, 3, null, null),
            new CircuitSnapshot(CircuitState::Open, 5, 1_800_000_000, null),
            new CircuitSnapshot(CircuitState::HalfOpen, 5, 1_800_000_000, 1_800_000_070),
            new CircuitSnapshot(CircuitState::Closed, 0, null, null),
        ];
        foreach ($steps as $step) {
            $this->store->put($step);
            $this->assertEquals($step, $this->store->get());
            $this->assertSame(1, $this->rowCount());
        }
        $stored = QueryUtils::fetchRecords('SELECT id, state, consecutive_failures, opened_at, probe_started_at FROM omnisyn_circuit');
        $this->assertCount(1, $stored);
        $this->assertSame('CLOSED', $stored[0]['state']);
        $this->assertSame(1, self::asInt($stored[0]['id']));
        $this->assertNull($stored[0]['opened_at']);
        $this->assertNull($stored[0]['probe_started_at']);
    }

    #[Test]
    public function anUnknownStoredStateReadsAsClosed(): void
    {
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO omnisyn_circuit (id, state, consecutive_failures) VALUES (1, 'SIDEWAYS', 2)"
        );

        $snapshot = $this->store->get();

        $this->assertSame(CircuitState::Closed, $snapshot->state);
        $this->assertSame(2, $snapshot->consecutiveFailures);
    }

    #[Test]
    public function aCooledDownOpenCircuitIsClaimedByExactlyOneOfTwoClaimers(): void
    {
        $this->store->put(new CircuitSnapshot(CircuitState::Open, 5, 1_000, null));
        $other = new DbCircuitStateStore();

        $first = $this->store->claimProbe(1_100, 60);
        $second = $other->claimProbe(1_100, 60);

        $this->assertTrue($first);
        $this->assertFalse($second, 'the probe is already claimed in this same second');
        $this->assertEquals(new CircuitSnapshot(CircuitState::HalfOpen, 5, 1_000, 1_100), $this->store->get());
    }

    #[Test]
    public function theLoserLeavesTheWinnersTokenInPlace(): void
    {
        $this->store->put(new CircuitSnapshot(CircuitState::Open, 5, 1_000, null));
        $this->assertTrue($this->store->claimProbe(1_100, 60));
        $winner = $this->token();
        $this->assertIsString($winner);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $winner);

        $this->assertFalse((new DbCircuitStateStore())->claimProbe(1_100, 60));
        $this->assertFalse((new DbCircuitStateStore())->claimProbe(1_159, 60), 'still inside the probe window');

        $this->assertSame($winner, $this->token());
        $this->assertSame(1_100, self::asInt(QueryUtils::fetchSingleValue('SELECT probe_started_at FROM omnisyn_circuit WHERE id = 1', 'probe_started_at')));
    }

    #[Test]
    public function aStaleProbeCanBeTakenOverAndTheEarlierClaimerNoLongerHoldsTheToken(): void
    {
        $this->store->put(new CircuitSnapshot(CircuitState::Open, 5, 1_000, null));
        $this->assertTrue($this->store->claimProbe(1_100, 60));
        $first = $this->token();

        $later = new DbCircuitStateStore();
        $this->assertTrue($later->claimProbe(1_160, 60), 'the first probe is exactly a cooldown old');
        $second = $this->token();

        $this->assertNotNull($first);
        $this->assertNotNull($second);
        $this->assertNotSame($first, $second, 'the earlier claimer\'s token was replaced');
        $this->assertEquals(new CircuitSnapshot(CircuitState::HalfOpen, 5, 1_000, 1_160), $this->store->get());
        $this->assertFalse($this->store->claimProbe(1_160, 60), 'the previous winner now loses');
        $this->assertSame($second, $this->token());
    }

    #[Test]
    public function theCooldownBoundaryIsInclusive(): void
    {
        $this->store->put(new CircuitSnapshot(CircuitState::Open, 5, 1_000, null));

        $this->assertFalse($this->store->claimProbe(1_059, 60), 'one second short');
        $this->assertSame(CircuitState::Open, $this->store->get()->state);
        $this->assertNull($this->token(), 'a failed claim writes nothing');

        $this->assertTrue($this->store->claimProbe(1_060, 60), 'opened_at equals the cutoff');
    }

    #[Test]
    public function aClosedCircuitAndAMissingRowCannotBeClaimed(): void
    {
        $this->assertFalse($this->store->claimProbe(5_000, 60), 'no row');

        $this->store->put(new CircuitSnapshot(CircuitState::Closed, 0, null, null));
        $this->assertFalse($this->store->claimProbe(5_000, 60));
        $this->assertEquals(new CircuitSnapshot(CircuitState::Closed, 0, null, null), $this->store->get());
        $this->assertNull($this->token());
    }

    #[Test]
    public function anOldTokenDoesNotMakeAFreshClosedCircuitClaimable(): void
    {
        $this->store->put(new CircuitSnapshot(CircuitState::Open, 5, 1_000, null));
        $this->assertTrue($this->store->claimProbe(1_100, 60));
        $this->store->put(new CircuitSnapshot(CircuitState::Closed, 0, null, null));

        $this->assertFalse((new DbCircuitStateStore())->claimProbe(9_999, 60), 'a closed circuit has nothing to claim');
        $this->assertSame(CircuitState::Closed, $this->store->get()->state);
    }
}
