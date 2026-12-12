<?php

/**
 * Request guard and the three JSON endpoints: kill switch, ACL, POST-only and CSRF are refused before any work, and nothing reaches the HTTP client.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Web\RequestGuard;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ControllerRig;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeAccessGate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

#[Group('isolated')]
#[Group('omnisyn')]
final class ControllerSecurityTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function endpointProvider(): iterable
    {
        yield 'check' => ['check'];
        yield 'tasks' => ['tasks'];
        yield 'test connection' => ['test_connection'];
    }

    private function assertNothingHappened(ControllerRig $rig): void
    {
        $this->assertSame([], $rig->sent(), 'no request may reach the OmniSyn HTTP client');
        $this->assertSame([], $rig->outboxRepo->rows, 'no outbox event may be queued');
    }

    #[Test]
    #[DataProvider('endpointProvider')]
    public function aWrongCsrfTokenIsForbiddenAndSendsNothing(string $endpoint): void
    {
        $rig = new ControllerRig($this);

        $response = $rig->handle($endpoint, $rig->post(['csrf_token_form' => 'forged-token'] + ControllerRig::validFields($endpoint), false));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(['state' => 'forbidden'], ControllerRig::decode($response));
        $this->assertSame(['forged-token'], $rig->gate->tokensChecked);
        $this->assertNothingHappened($rig);
    }

    #[Test]
    #[DataProvider('endpointProvider')]
    public function aMissingCsrfTokenIsForbiddenAndSendsNothing(string $endpoint): void
    {
        $rig = new ControllerRig($this);

        $response = $rig->handle($endpoint, $rig->post(ControllerRig::validFields($endpoint), false));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(['state' => 'forbidden'], ControllerRig::decode($response));
        $this->assertSame([''], $rig->gate->tokensChecked, 'an absent token reaches the gate as an empty string');
        $this->assertNothingHappened($rig);
    }

    #[Test]
    #[DataProvider('endpointProvider')]
    public function aUserWithoutTheAclIsForbiddenEvenWithAValidToken(string $endpoint): void
    {
        $rig = new ControllerRig($this);
        $rig->revokeAcl($endpoint);

        $response = $rig->handle($endpoint, $rig->post(ControllerRig::validFields($endpoint)));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(['state' => 'forbidden'], ControllerRig::decode($response));
        $this->assertNothingHappened($rig);
    }

    #[Test]
    #[DataProvider('endpointProvider')]
    public function noSessionUserIsForbidden(string $endpoint): void
    {
        $rig = new ControllerRig($this);
        $rig->gate->user = null;

        $response = $rig->handle($endpoint, $rig->post(ControllerRig::validFields($endpoint)));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertNothingHappened($rig);
    }

    #[Test]
    #[DataProvider('endpointProvider')]
    public function aGetRequestIsRefusedEvenWithAValidTokenInTheQuery(string $endpoint): void
    {
        $rig = new ControllerRig($this);

        $response = $rig->handle($endpoint, $rig->get(ControllerRig::validFields($endpoint)));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(['state' => 'forbidden'], ControllerRig::decode($response));
        $this->assertSame([], $rig->gate->tokensChecked, 'the token is not even looked at for a non-POST');
        $this->assertNothingHappened($rig);
    }

    #[Test]
    #[DataProvider('endpointProvider')]
    public function theKillSwitchAnswers404AndSendsNothing(string $endpoint): void
    {
        $rig = new ControllerRig($this, false);

        $response = $rig->handle($endpoint, $rig->post(ControllerRig::validFields($endpoint)));

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(['state' => 'disabled'], ControllerRig::decode($response));
        $this->assertNothingHappened($rig);
    }

    #[Test]
    public function theGuardAcceptsExactlyAValidPostFromAnAllowedUser(): void
    {
        $gate = new FakeAccessGate();
        $guard = new RequestGuard(true, true, $gate);
        $valid = Request::create('/x', 'POST', ['csrf_token_form' => 'csrf-ok']);

        $this->assertNull($guard->denyCheck($valid));
        $this->assertNull($guard->denyManage($valid));
        $this->assertTrue($guard->isConfigured());
    }

    #[Test]
    public function checkAndManageUseTheirOwnPermission(): void
    {
        $gate = new FakeAccessGate();
        $guard = new RequestGuard(true, true, $gate);
        $valid = Request::create('/x', 'POST', ['csrf_token_form' => 'csrf-ok']);

        $gate->mayCheck = false;
        $this->assertSame(403, $guard->denyCheck($valid)?->getStatusCode());
        $this->assertNull($guard->denyManage($valid));

        $gate->mayCheck = true;
        $gate->mayManage = false;
        $freshGuard = new RequestGuard(true, true, $gate);
        $this->assertNull($freshGuard->denyCheck($valid));
        $this->assertSame(403, $freshGuard->denyManage($valid)?->getStatusCode());
    }

    #[Test]
    public function theKillSwitchWinsOverEveryOtherAnswer(): void
    {
        $gate = new FakeAccessGate();
        $gate->mayCheck = false;
        $gate->user = null;
        $guard = new RequestGuard(false, false, $gate);

        $this->assertSame(404, $guard->denyCheck(Request::create('/x', 'GET'))?->getStatusCode());
        $this->assertSame(404, $guard->denyManage(Request::create('/x', 'POST'))?->getStatusCode());
        $this->assertFalse($guard->isConfigured());
    }

    #[Test]
    public function putPatchAndDeleteAreRefusedLikeGet(): void
    {
        $guard = new RequestGuard(true, true, new FakeAccessGate());

        foreach (['PUT', 'PATCH', 'DELETE', 'HEAD'] as $method) {
            $request = Request::create('/x', $method, ['csrf_token_form' => 'csrf-ok']);
            $this->assertSame(403, $guard->denyCheck($request)?->getStatusCode(), $method);
        }
    }
}
