<?php

/**
 * The bearer token of every outgoing request names the session user and the role resolved for that user.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Web\SessionUser;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ControllerRig;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeHttpClient;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeTransportException;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\RecordedRequest;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ReferenceJwt;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Wire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class ActingTokenIdentityTest extends TestCase
{
    /**
     * @return iterable<string, array{int, string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function userProvider(): iterable
    {
        yield 'clerk 42' => [42, 'clinic_user', 'CLINIC_CLERK'];
        yield 'clerk 9001' => [9001, 'clinic_user', 'CLINIC_CLERK'];
        yield 'doctor 77' => [77, 'doctor_user', 'CLINIC_DOCTOR'];
    }

    private function assertToken(RecordedRequest $request, string $sub, string $role): void
    {
        $bearer = $request->bearer();
        $this->assertNotNull($bearer, $request->method . ' ' . $request->path . ' carries a bearer token');
        $this->assertTrue(ReferenceJwt::verify($bearer, Wire::FAKE_KEY), 'signed with the integration key');
        $this->assertSame($sub, ReferenceJwt::claimString($bearer, 'sub'), $request->path);
        $this->assertSame($role, ReferenceJwt::claimString($bearer, 'role'), $request->path);
    }

    /**
     * @param list<RecordedRequest> $requests
     */
    private function assertAll(array $requests, int $expectedCount, string $sub, string $role): void
    {
        $this->assertCount($expectedCount, $requests);
        foreach ($requests as $request) {
            $this->assertToken($request, $sub, $role);
        }
    }

    #[Test]
    #[DataProvider('userProvider')]
    public function theCheckRequestsCarryTheSessionUserAndTheResolvedRole(int $id, string $username, string $role): void
    {
        $rig = new ControllerRig($this);
        $rig->gate->user = new SessionUser($id, $username);
        $rig->h->http->enqueue($rig->putOk(), FakeHttpClient::json(200, $rig->claim('CLEARED')));

        $rig->check()->handle($rig->checkPost(['source' => 'post']));

        $this->assertAll($rig->h->http->requests(), 2, (string) $id, $role);
    }

    #[Test]
    #[DataProvider('userProvider')]
    public function theTaskRequestsCarryTheSessionUserAndTheResolvedRole(int $id, string $username, string $role): void
    {
        $rig = new ControllerRig($this);
        $rig->gate->user = new SessionUser($id, $username);
        $rig->h->http->enqueue(
            FakeHttpClient::json(200, $rig->claim('REFERRED')),
            FakeHttpClient::json(200, ['claim_ref' => ControllerRig::CLAIM_REF, 'tasks' => []]),
        );

        $rig->tasks()->handle($rig->post(['claim_ref' => ControllerRig::CLAIM_REF]));

        $this->assertAll($rig->h->http->requests(), 2, (string) $id, $role);
    }

    #[Test]
    #[DataProvider('userProvider')]
    public function theConnectionTestCarriesTheSessionUserAndTheResolvedRole(int $id, string $username, string $role): void
    {
        $rig = new ControllerRig($this);
        $rig->gate->user = new SessionUser($id, $username);
        $rig->h->http->enqueue(FakeHttpClient::json(200, ['ok' => true, 'integration' => Wire::INTEGRATION_ID, 'server_time' => '2026-11-27T09:30:00.000Z', 'rule_year' => '2026-11-27']));

        $rig->testConnection()->handle($rig->post());

        $this->assertAll($rig->h->http->requests(), 1, (string) $id, $role);
    }

    #[Test]
    #[DataProvider('userProvider')]
    public function theImmediateAndTheLaterEventDeliveryCarryTheUserWhoSkippedTheCheck(int $id, string $username, string $role): void
    {
        $rig = new ControllerRig($this);
        $rig->gate->user = new SessionUser($id, $username);
        $rig->h->http->enqueue(
            $rig->putOk(),
            FakeTransportException::timeout(),
            FakeHttpClient::json(500, ['message' => 'events down']),
            ControllerRig::eventOk(),
        );

        $rig->check()->handle($rig->checkPost(['source' => 'post']));
        $this->assertSame((string) $id, $rig->outboxRepo->events()[0]->actorUserId);
        $this->assertSame($role, $rig->outboxRepo->events()[0]->actorRole->value);

        // A different person is now in the session: the retry still names the original actor.
        $rig->gate->user = new SessionUser(5000, 'doctor_user');
        $rig->h->clock->advance(3600);
        $this->assertSame(1, $rig->runner->run());

        $requests = $rig->h->http->requests();
        $this->assertCount(4, $requests);
        foreach ([2, 3] as $index) {
            $this->assertSame('/integration/v1/events', $requests[$index]->path);
            $this->assertToken($requests[$index], (string) $id, $role);
        }
    }

    #[Test]
    public function aDifferentSessionUserGivesADifferentSubject(): void
    {
        $subjects = [];
        foreach ([[42, 'clinic_user'], [43, 'clinic_user']] as [$id, $username]) {
            $rig = new ControllerRig($this);
            $rig->gate->user = new SessionUser($id, $username);
            $rig->h->http->enqueue($rig->putOk(), FakeHttpClient::json(200, $rig->claim('CLEARED')));
            $rig->check()->handle($rig->checkPost(['source' => 'post']));
            $bearer = $rig->h->http->requests()[1]->bearer();
            $this->assertNotNull($bearer);
            $subjects[] = ReferenceJwt::claimString($bearer, 'sub');
        }

        $this->assertSame(['42', '43'], $subjects);
    }
}
