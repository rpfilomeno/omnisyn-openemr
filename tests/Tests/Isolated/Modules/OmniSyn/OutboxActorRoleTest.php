<?php

/**
 * Outbox delivery re-resolves the acting user's role: an unmapped user withholds the event, a mapped one is sent with the role held now.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Auth\ActingRole;
use OpenEMR\Modules\OmniSyn\Auth\ActingUser;
use OpenEMR\Modules\OmniSyn\Client\Dto\Skipped;
use OpenEMR\Modules\OmniSyn\Client\IdempotencyKeyFactory;
use OpenEMR\Modules\OmniSyn\Client\SkipReason;
use OpenEMR\Modules\OmniSyn\Outbox\DeliveryResult;
use OpenEMR\Modules\OmniSyn\Outbox\OutboxRunner;
use OpenEMR\Modules\OmniSyn\Outbox\SkippedEventOutbox;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeActorRoleLookup;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeHttpClient;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Harness;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\InMemoryOutboxRepository;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\RecordedRequest;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ReferenceJwt;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Wire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class OutboxActorRoleTest extends TestCase
{
    private const REF_A = 'ENC-aaaaaaaaaaaaaaaaaaaaaaaa';
    private const REF_B = 'ENC-bbbbbbbbbbbbbbbbbbbbbbbb';
    private const REF_C = 'ENC-cccccccccccccccccccccccc';

    private Harness $h;
    private InMemoryOutboxRepository $repo;
    private FakeActorRoleLookup $actors;
    private SkippedEventOutbox $outbox;

    protected function setUp(): void
    {
        $this->h = new Harness($this);
        $this->repo = new InMemoryOutboxRepository();
        $this->actors = new FakeActorRoleLookup();
        $this->outbox = new SkippedEventOutbox($this->repo, $this->h->clientInstance(), new IdempotencyKeyFactory(), $this->h->clock, 900, $this->actors);
    }

    private function user(string $id, ActingRole $role = ActingRole::ClinicClerk): ActingUser
    {
        return new ActingUser($id, $role, Wire::FACILITY_TOKEN);
    }

    private static function eventOk(): \GuzzleHttp\Psr7\Response
    {
        return FakeHttpClient::json(201, ['recorded' => true, 'event_id' => 'evt-1']);
    }

    private function runner(): OutboxRunner
    {
        return new OutboxRunner(true, $this->repo, $this->outbox, $this->h->clock, 20);
    }

    #[Test]
    public function anUnmappedUserWithholdsTheEventSendsNothingAndKeepsTheRow(): void
    {
        $this->outbox->record($this->user('42'), self::REF_A, new Skipped(SkipReason::Timeout), false);
        $row = $this->repo->due($this->h->clock->now(), 10)[0];
        $now = $this->h->clock->timestamp();

        $result = $this->outbox->deliver($row);

        $this->assertSame(DeliveryResult::Withheld, $result);
        $this->assertSame([], $this->h->http->requests(), 'no HTTP request, not even a ping');
        $this->assertSame(['42'], $this->actors->asked);
        $stored = $this->repo->rows[$row->id];
        $this->assertFalse($stored['recorded']);
        $this->assertSame(1, $stored['attempts']);
        $this->assertNull($stored['lastStatus'], 'there is no HTTP status to report');
        $this->assertSame($now + 60, $stored['next']->getTimestamp());
        $this->assertSame($row->event, $stored['event'], 'the event itself is untouched');
        $this->assertSame(1, $this->repo->stats()->waiting, 'still counted as waiting');
    }

    /**
     * @return iterable<string, array{int, int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function backoffProvider(): iterable
    {
        yield 'first withhold waits 60 s' => [0, 60];
        yield 'second waits 120 s' => [1, 120];
        yield 'fourth waits 480 s' => [3, 480];
        yield 'fifth is capped at 900 s' => [4, 900];
        yield 'many stay capped' => [30, 900];
    }

    #[Test]
    #[DataProvider('backoffProvider')]
    public function aWithheldRowBacksOffLikeAFailedOne(int $attemptsSoFar, int $delay): void
    {
        $this->outbox->record($this->user('42'), self::REF_A, new Skipped(SkipReason::Timeout), false);
        $this->repo->reschedule(1, $attemptsSoFar, $this->h->clock->now());
        $row = $this->repo->due($this->h->clock->now(), 10)[0];
        $now = $this->h->clock->timestamp();

        $this->assertSame(DeliveryResult::Withheld, $this->outbox->deliver($row));

        $stored = $this->repo->rows[1];
        $this->assertSame($attemptsSoFar + 1, $stored['attempts']);
        $this->assertSame($now + $delay, $stored['next']->getTimestamp());
        $this->assertSame([], $this->repo->due($this->h->clock->now(), 10), 'not due again before the backoff ends');
    }

    #[Test]
    public function aMappedUserIsSentWithTheRoleHeldNowAndTheStoredSubjectAndKey(): void
    {
        $this->outbox->record($this->user('42', ActingRole::ClinicClerk), self::REF_A, new Skipped(SkipReason::Timeout), false);
        $this->actors->roles = ['42' => ActingRole::ClinicDoctor];
        $this->h->http->enqueue(self::eventOk());
        $row = $this->repo->due($this->h->clock->now(), 10)[0];

        $result = $this->outbox->deliver($row);

        $this->assertSame(DeliveryResult::Recorded, $result);
        $request = $this->h->http->requests()[0];
        $this->assertSame('/integration/v1/events', $request->path);
        $bearer = $request->bearer();
        $this->assertNotNull($bearer);
        $this->assertSame('42', ReferenceJwt::claimString($bearer, 'sub'));
        $this->assertSame('CLINIC_DOCTOR', ReferenceJwt::claimString($bearer, 'role'), 'the current role, not the one stored with the row');
        $this->assertSame(Wire::FACILITY_TOKEN, ReferenceJwt::claimString($bearer, 'facility'));
        $this->assertSame($row->event->idempotencyKey, $request->header('idempotency-key'));
        $this->assertSame($row->event->body(), $request->json());
        $this->assertTrue($this->repo->rows[1]['recorded']);
    }

    #[Test]
    public function aMappedUserWhoseRoleIsUnchangedStillGetsThatRole(): void
    {
        $this->actors->roles = ['42' => ActingRole::ClinicClerk];
        $this->h->http->enqueue(self::eventOk());

        $this->outbox->record($this->user('42', ActingRole::ClinicDoctor), self::REF_A, new Skipped(SkipReason::Timeout));

        $bearer = $this->h->http->requests()[0]->bearer();
        $this->assertNotNull($bearer);
        $this->assertSame('CLINIC_CLERK', ReferenceJwt::claimString($bearer, 'role'), 'the lookup decides, even for the immediate delivery');
    }

    #[Test]
    public function anUnmappedUserIsAlsoWithheldOnTheImmediateDelivery(): void
    {
        $this->outbox->record($this->user('42'), self::REF_A, new Skipped(SkipReason::Timeout));

        $this->assertSame([], $this->h->http->requests());
        $this->assertCount(1, $this->repo->events(), 'the event is queued');
        $this->assertFalse($this->repo->rows[1]['recorded']);
        $this->assertSame(1, $this->repo->rows[1]['attempts']);
    }

    #[Test]
    public function aRecordToldNotToDeliverQueuesTheEventAndSendsNothing(): void
    {
        $this->actors->roles = ['42' => ActingRole::ClinicClerk];

        $this->outbox->record($this->user('42'), self::REF_A, new Skipped(SkipReason::Timeout), false);

        $this->assertSame([], $this->h->http->requests());
        $this->assertSame([], $this->actors->asked, 'the role is not even looked up');
        $this->assertCount(1, $this->repo->events());
        $this->assertFalse($this->repo->rows[1]['recorded']);
        $this->assertSame(0, $this->repo->rows[1]['attempts']);
        $this->assertCount(1, $this->repo->due($this->h->clock->now(), 10), 'due right away for the background runner');
    }

    #[Test]
    public function theRunnerContinuesPastAWithheldRow(): void
    {
        $this->actors->roles = ['43' => ActingRole::ClinicClerk, '44' => ActingRole::ClinicDoctor];
        $this->outbox->record($this->user('43'), self::REF_A, new Skipped(SkipReason::Timeout), false);
        $this->outbox->record($this->user('42'), self::REF_B, new Skipped(SkipReason::Timeout), false);
        $this->outbox->record($this->user('44'), self::REF_C, new Skipped(SkipReason::Timeout), false);
        $this->h->http->setDefault(self::eventOk());

        $recorded = $this->runner()->run();

        $this->assertSame(2, $recorded, 'the withheld row is not counted and does not stop the batch');
        $this->assertCount(2, $this->h->http->requests());
        $this->assertTrue($this->repo->rows[1]['recorded']);
        $this->assertFalse($this->repo->rows[2]['recorded']);
        $this->assertSame(1, $this->repo->rows[2]['attempts']);
        $this->assertTrue($this->repo->rows[3]['recorded']);
        $subjects = array_map(static function (RecordedRequest $request): string {
            $bearer = $request->bearer();
            return $bearer === null ? '' : ReferenceJwt::claimString($bearer, 'sub');
        }, $this->h->http->requests());
        $this->assertSame(['43', '44'], $subjects);
        $this->assertSame(1, $this->repo->stats()->waiting);
    }

    #[Test]
    public function aWithheldRowIsDeliveredLaterOnceTheUserIsMappedAgain(): void
    {
        $this->outbox->record($this->user('42'), self::REF_A, new Skipped(SkipReason::Timeout), false);
        $key = $this->repo->events()[0]->idempotencyKey;
        $this->assertSame(0, $this->runner()->run());
        $this->assertSame([], $this->h->http->requests());

        $this->h->clock->advance(61);
        $this->actors->roles = ['42' => ActingRole::ClinicClerk];
        $this->h->http->enqueue(self::eventOk());

        $this->assertSame(1, $this->runner()->run());

        $this->assertSame($key, $this->h->http->requests()[0]->header('idempotency-key'));
        $this->assertTrue($this->repo->rows[1]['recorded']);
        $this->assertSame(0, $this->repo->stats()->waiting);
    }

    #[Test]
    public function withoutALookupTheStoredRoleIsUsed(): void
    {
        $outbox = new SkippedEventOutbox($this->repo, $this->h->clientInstance(), new IdempotencyKeyFactory(), $this->h->clock, 900);
        $this->h->http->enqueue(self::eventOk());

        $outbox->record($this->user('42', ActingRole::ClinicDoctor), self::REF_A, new Skipped(SkipReason::Timeout));

        $bearer = $this->h->http->requests()[0]->bearer();
        $this->assertNotNull($bearer);
        $this->assertSame('CLINIC_DOCTOR', ReferenceJwt::claimString($bearer, 'role'));
        $this->assertSame('42', ReferenceJwt::claimString($bearer, 'sub'));
    }
}
