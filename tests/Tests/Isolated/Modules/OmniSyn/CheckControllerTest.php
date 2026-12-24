<?php

/**
 * CheckController end to end on fakes: fail-open skips are queued as CHECK_SKIPPED with a stable Idempotency-Key, configuration faults are shown, local refusals send nothing, and only status BLOCKED blocks.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Client\CircuitSnapshot;
use OpenEMR\Modules\OmniSyn\Client\CircuitState;
use OpenEMR\Modules\OmniSyn\Client\SkipReason;
use OpenEMR\Modules\OmniSyn\Patient\PatientFacts;
use OpenEMR\Modules\OmniSyn\Web\SessionUser;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ControllerRig;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeHttpClient;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeTransportException;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Fixtures;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Wire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Throwable;

#[Group('isolated')]
#[Group('omnisyn')]
final class CheckControllerTest extends TestCase
{
    private const NOT_CHECKED = 'OmniSyn: not checked';

    /**
     * @return array<string, mixed>
     */
    private function runCheck(ControllerRig $rig): array
    {
        return ControllerRig::decode($rig->check()->handle($rig->checkPost(['source' => 'saved'])));
    }

    /**
     * @return iterable<string, array{ResponseInterface|Throwable, SkipReason}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function failOpenProvider(): iterable
    {
        yield 'timeout' => [FakeTransportException::timeout(), SkipReason::Timeout];
        yield 'network error' => [FakeTransportException::network(), SkipReason::NetworkError];
        yield 'HTTP 500' => [FakeHttpClient::json(500, ['message' => 'boom']), SkipReason::Http5xx];
        yield 'HTTP 503' => [FakeHttpClient::json(503, ['message' => 'down']), SkipReason::Http5xx];
    }

    #[Test]
    #[DataProvider('failOpenProvider')]
    public function anOutageFailsOpenAndQueuesOneCheckSkippedEventWithTheSameIdempotencyKey(ResponseInterface|Throwable $failure, SkipReason $reason): void
    {
        $rig = new ControllerRig($this);
        $rig->h->http->enqueue($rig->putOk(), $failure, ControllerRig::eventOk());

        $response = $rig->check()->handle($rig->checkPost(['source' => 'saved']));
        $body = ControllerRig::decode($response);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('skipped', $body['state']);
        $this->assertFalse($body['blocks']);
        $this->assertFalse($body['needs_confirm']);
        $this->assertIsString($body['html']);
        $this->assertStringContainsString(self::NOT_CHECKED, $body['html']);
        $this->assertStringContainsString($reason->value, $body['html']);
        $this->assertStringNotContainsString('Configuration fault', $body['html']);

        $events = $rig->outboxRepo->events();
        $this->assertCount(1, $events);
        $event = $events[0];
        $this->assertSame($reason, $event->reason);
        $this->assertSame($rig->encounterRef(), $event->encounterRef);
        $this->assertSame(
            $rig->keys->forEvent($event->encounterRef, $reason->value, $event->occurredAt),
            $event->idempotencyKey,
        );

        $this->assertSame(['PUT /integration/v1/patients/' . $rig->tokens->forPid(ControllerRig::PID), 'POST /integration/v1/claims/validate', 'POST /integration/v1/events'], $rig->sent());
        $posted = $rig->h->http->requests()[2];
        $this->assertSame($event->idempotencyKey, $posted->header('idempotency-key'));
        $this->assertSame($event->body(), $posted->json());
        $this->assertSame('CHECK_SKIPPED', $event->body()['kind']);
        $this->assertTrue($rig->outboxRepo->rows[1]['recorded'], 'a delivered event is marked recorded');
    }

    #[Test]
    public function aFailedDeliveryIsRetriedLaterWithTheSameKeyAndBody(): void
    {
        $rig = new ControllerRig($this);
        $rig->h->http->enqueue(
            $rig->putOk(),
            FakeTransportException::timeout(),
            FakeHttpClient::json(500, ['message' => 'events down']),
            ControllerRig::eventOk(),
        );

        $this->assertSame('skipped', $this->runCheck($rig)['state']);
        $this->assertFalse($rig->outboxRepo->rows[1]['recorded']);
        $this->assertSame(1, $rig->outboxRepo->rows[1]['attempts']);
        $this->assertSame(500, $rig->outboxRepo->rows[1]['lastStatus']);

        $rig->h->clock->advance(3600);
        $this->assertSame(1, $rig->runner->run());

        $requests = $rig->h->http->requests();
        $this->assertCount(4, $requests);
        $this->assertSame('/integration/v1/events', $requests[2]->path);
        $this->assertSame('/integration/v1/events', $requests[3]->path);
        $this->assertNotNull($requests[2]->header('idempotency-key'));
        $this->assertSame($requests[2]->header('idempotency-key'), $requests[3]->header('idempotency-key'));
        $this->assertSame($requests[2]->body, $requests[3]->body);
        $this->assertTrue($rig->outboxRepo->rows[1]['recorded']);
    }

    #[Test]
    public function anOpenCircuitSkipsTheCallQueuesTheEventAndSendsNothing(): void
    {
        $rig = new ControllerRig($this);
        // The first check syncs the patient and clears, so the second one goes straight to validate.
        $rig->h->http->enqueue($rig->putOk(), FakeHttpClient::json(200, $rig->claim('CLEARED')));
        $first = $this->runCheck($rig);
        $this->assertSame('checked', $first['state']);
        $afterFirst = $rig->h->http->requests();
        $this->assertCount(2, $afterFirst);

        $rig->h->store->put(new CircuitSnapshot(CircuitState::Open, 5, $rig->h->clock->timestamp(), null));
        $second = $this->runCheck($rig);

        $this->assertSame('skipped', $second['state']);
        $this->assertIsString($second['html']);
        $this->assertStringContainsString(self::NOT_CHECKED, $second['html']);
        $this->assertStringContainsString('CIRCUIT_OPEN', $second['html']);
        $this->assertEquals($afterFirst, $rig->h->http->requests(), 'an open circuit sends nothing');

        $events = $rig->outboxRepo->events();
        $this->assertCount(1, $events);
        $this->assertSame(SkipReason::CircuitOpen, $events[0]->reason);
        $this->assertSame(
            $rig->keys->forEvent($rig->encounterRef(), 'CIRCUIT_OPEN', $events[0]->occurredAt),
            $events[0]->idempotencyKey,
        );
        $this->assertFalse($rig->outboxRepo->rows[1]['recorded'], 'held while the circuit is open');
    }

    /**
     * @return iterable<string, array{int, SkipReason}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function configFaultProvider(): iterable
    {
        yield '401' => [401, SkipReason::Http401];
        yield '403' => [403, SkipReason::Http403];
    }

    #[Test]
    #[DataProvider('configFaultProvider')]
    public function aRejectedCredentialIsShownAsAConfigurationFaultAndQueuedWithItsStatusReason(int $status, SkipReason $reason): void
    {
        $rig = new ControllerRig($this);
        $rig->h->http->enqueue($rig->putOk(), FakeHttpClient::json($status, ['message' => 'nope']));
        $rig->h->http->setDefault(FakeHttpClient::json($status, ['message' => 'nope']));

        $body = $this->runCheck($rig);

        $this->assertSame('skipped', $body['state']);
        $this->assertFalse($body['blocks']);
        $this->assertIsString($body['html']);
        $this->assertStringContainsString('Configuration fault, contact an administrator', $body['html']);
        $this->assertStringContainsString(self::NOT_CHECKED, $body['html']);
        $this->assertStringContainsString($reason->value, $body['html']);

        $events = $rig->outboxRepo->events();
        $this->assertCount(1, $events);
        $this->assertSame($reason, $events[0]->reason);
        $this->assertStringNotContainsString(Wire::FAKE_KEY, (string) json_encode($body));
    }

    #[Test]
    public function theKillSwitchOffSendsNothingAndQueuesNothing(): void
    {
        $rig = new ControllerRig($this, false);

        $response = $rig->check()->handle($rig->checkPost(['source' => 'saved']));

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame([], $rig->sent());
        $this->assertSame([], $rig->outboxRepo->rows);
    }

    #[Test]
    public function anUnmappedUserGetsTheUnavailableBadgeAndNothingIsSentOrQueued(): void
    {
        $rig = new ControllerRig($this);
        $rig->gate->user = new SessionUser(9, 'nobody');

        $body = $this->runCheck($rig);

        $this->assertSame('unavailable', $body['state']);
        $this->assertFalse($body['blocks']);
        $this->assertIsString($body['html']);
        $this->assertStringContainsString('OmniSyn: not available for your role', $body['html']);
        $this->assertSame([], $rig->sent());
        $this->assertSame([], $rig->outboxRepo->rows, 'no check was attempted, so no CHECK_SKIPPED event');
    }

    /**
     * @return iterable<string, array{?PatientFacts}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function residencyProvider(): iterable
    {
        yield 'residency not recorded' => [new PatientFacts('1970-01-01', null)];
        yield 'residency blank' => [new PatientFacts('1970-01-01', '   ')];
        yield 'residency value not in the map' => [new PatientFacts('1970-01-01', 'Martian')];
    }

    #[Test]
    #[DataProvider('residencyProvider')]
    public function aMissingOrUnmappedResidencySendsNothingAndAsksForTheResidency(?PatientFacts $facts): void
    {
        $rig = new ControllerRig($this);
        $rig->facts->facts = $facts;

        $body = $this->runCheck($rig);

        $this->assertSame('residency', $body['state']);
        $this->assertFalse($body['blocks']);
        $this->assertIsString($body['html']);
        $this->assertStringContainsString('OmniSyn: patient residency not recorded', $body['html']);
        $this->assertSame([], $rig->sent());
        $this->assertSame([], $rig->outboxRepo->rows);
    }

    #[Test]
    public function aPatientThatCannotBeReadIsASetupStateAndSendsNothing(): void
    {
        $rig = new ControllerRig($this);
        $rig->facts->facts = null;

        $body = $this->runCheck($rig);

        $this->assertSame('setup', $body['state']);
        $this->assertSame([], $rig->sent());
    }

    #[Test]
    public function noEncounterInTheSessionIsASetupStateAndSendsNothing(): void
    {
        $rig = new ControllerRig($this);
        $rig->gate->encounter = 0;

        $this->assertSame('setup', $this->runCheck($rig)['state']);
        $this->assertSame([], $rig->sent());
    }

    #[Test]
    public function postedPidAndEncounterAreIgnored(): void
    {
        $rig = new ControllerRig($this);
        $rig->h->http->enqueue($rig->putOk(), FakeHttpClient::json(200, $rig->claim('CLEARED')));

        $rig->check()->handle($rig->checkPost(['source' => 'saved', 'pid' => '999', 'encounter' => '888']));

        $validate = $rig->h->http->requests()[1]->json();
        $this->assertIsArray($validate);
        $this->assertSame($rig->encounterRef(), $validate['encounter_ref']);
        $this->assertSame($rig->tokens->forPid(ControllerRig::PID), $validate['patient_token']);
    }

    #[Test]
    public function anUnconfiguredModuleAnswersSetupAndSendsNothing(): void
    {
        $rig = new ControllerRig($this, true, false);

        $body = ControllerRig::decode($rig->check()->handle($rig->checkPost(['source' => 'saved'])));

        $this->assertSame('setup', $body['state']);
        $this->assertSame([], $rig->sent());
    }

    #[Test]
    public function initReturnsTheToolbarAndSendsNothing(): void
    {
        $rig = new ControllerRig($this);

        $body = ControllerRig::decode($rig->check()->handle($rig->post(['action' => 'init'])));

        $this->assertSame('init', $body['state']);
        $this->assertIsString($body['html']);
        $this->assertStringContainsString('id="omnisyn-toolbar"', $body['html']);
        $this->assertStringContainsString('id="omnisyn-status"', $body['html']);
        $this->assertSame([], $rig->sent());
    }

    #[Test]
    public function blockedBlocks(): void
    {
        $rig = new ControllerRig($this);
        $blocking = [Fixtures::clerkItem('ERR-03', 'Blocked reason text', 'Blocked recommendation text', 'BLOCK', 1)];
        $rig->h->http->enqueue($rig->putOk(), FakeHttpClient::json(200, $rig->claim('BLOCKED', ['blocking' => $blocking])));

        $body = $this->runCheck($rig);

        $this->assertSame('checked', $body['state']);
        $this->assertTrue($body['blocks']);
        $this->assertFalse($body['needs_confirm']);
        $this->assertIsString($body['html']);
        $this->assertStringContainsString('Blocked reason text', $body['html']);
        $this->assertSame([], $rig->outboxRepo->rows, 'a real answer queues nothing');
    }

    #[Test]
    public function referredWithBlockingItemsDoesNotBlock(): void
    {
        $rig = new ControllerRig($this);
        $blocking = [Fixtures::clerkItem('ERR-27', 'Referred item reason', 'Referred item recommendation', 'BLOCK', 1)];
        $rig->h->http->enqueue($rig->putOk(), FakeHttpClient::json(200, $rig->claim('REFERRED', ['blocking' => $blocking])));

        $body = $this->runCheck($rig);

        $this->assertSame('checked', $body['state']);
        $this->assertFalse($body['blocks'], 'blocking[] never blocks on its own, only status BLOCKED does');
        $this->assertFalse($body['needs_confirm']);
        $this->assertIsString($body['html']);
        $this->assertStringContainsString('Referred item reason', $body['html']);
    }

    #[Test]
    public function anAdvisoryNeedsConfirmationButDoesNotBlock(): void
    {
        $rig = new ControllerRig($this);
        $advisory = [['code' => 'ERR-33', 'message' => 'Advisory text', 'checklist' => ['Step one'], 'recommendation' => 'Do it', 'resolution' => 'ADVISORY']];
        $rig->h->http->enqueue($rig->putOk(), FakeHttpClient::json(200, $rig->claim('ADVISORY', ['advisories' => $advisory])));

        $body = $this->runCheck($rig);

        $this->assertFalse($body['blocks']);
        $this->assertTrue($body['needs_confirm']);
    }

    #[Test]
    public function aPostedFeeSheetIsCheckedFromThePostedLinesNotTheSavedOnes(): void
    {
        $rig = new ControllerRig($this);
        $rig->h->http->enqueue($rig->putOk(), FakeHttpClient::json(200, $rig->claim('CLEARED')));

        $rig->check()->handle($rig->checkPost([
            'source' => 'post',
            'bill' => [
                ['code_type' => 'TOSP', 'code' => '2C', 'units' => '1'],
                ['code_type' => 'TOSP', 'code' => '9Z', 'units' => '1', 'del' => '1'],
            ],
        ]));

        $validate = $rig->h->http->requests()[1]->json();
        $this->assertIsArray($validate);
        $this->assertSame(['2C'], $validate['tosp_codes'], 'deleted rows are not sent and the saved 1B is not used');
    }

    #[Test]
    public function aWorkingCheckNeverQueuesAndNeverEchoesTheKeyOrToken(): void
    {
        $rig = new ControllerRig($this);
        $rig->h->http->enqueue($rig->putOk(), FakeHttpClient::json(200, $rig->claim('CLEARED')));

        $response = $rig->check()->handle($rig->checkPost(['source' => 'saved']));

        $content = (string) $response->getContent();
        $this->assertStringNotContainsString(Wire::FAKE_KEY, $content);
        $bearer = $rig->h->http->requests()[1]->bearer();
        $this->assertNotNull($bearer);
        $this->assertStringNotContainsString($bearer, $content);
        $this->assertSame([], $rig->outboxRepo->rows);
    }
}
