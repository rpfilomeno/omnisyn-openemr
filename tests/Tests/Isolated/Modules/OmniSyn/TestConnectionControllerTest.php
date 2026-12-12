<?php

/**
 * TestConnectionController: an unmapped admin is refused locally with no request, a mapped one sends a single ping, and no secret reaches the response.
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
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Wire;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class TestConnectionControllerTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private static function pingOk(): array
    {
        return ['ok' => true, 'integration' => Wire::INTEGRATION_ID, 'server_time' => '2026-11-27T09:30:00.000Z', 'rule_year' => '2026-11-27'];
    }

    #[Test]
    public function anUnmappedAdminIsRefusedLocallyAndNothingIsSent(): void
    {
        $rig = new ControllerRig($this);
        $rig->gate->user = new SessionUser(1, 'admin');

        $response = $rig->testConnection()->handle($rig->post());
        $body = ControllerRig::decode($response);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertFalse($body['ok']);
        $this->assertIsString($body['html']);
        $this->assertStringContainsString('No request was sent', $body['html']);
        $this->assertStringContainsString('not mapped to an OmniSyn role', $body['html']);
        $this->assertSame([], $rig->sent());
    }

    #[Test]
    public function aMappedAdminSendsOnePingAndSeesConnected(): void
    {
        $rig = new ControllerRig($this);
        $rig->gate->user = new SessionUser(1, 'mapped_admin');
        $rig->h->http->enqueue(FakeHttpClient::json(200, self::pingOk()));

        $response = $rig->testConnection()->handle($rig->post());
        $body = ControllerRig::decode($response);

        $this->assertTrue($body['ok']);
        $this->assertIsString($body['html']);
        $this->assertStringContainsString('Connected to OmniSyn', $body['html']);
        $this->assertSame(['GET /integration/v1/ping'], $rig->sent());
        $request = $rig->h->http->requests()[0];
        $this->assertSame(Wire::INTEGRATION_ID, $request->header('x-omnisyn-integration'));
        $this->assertSame('', $request->body, 'a heartbeat has no body');
    }

    #[Test]
    public function aRejectedCredentialIsAConfigurationFaultAndTheResponseHoldsNoSecret(): void
    {
        $rig = new ControllerRig($this);
        $rig->h->http->enqueue(FakeHttpClient::json(401, ['message' => 'bad key']));

        $response = $rig->testConnection()->handle($rig->post());
        $body = ControllerRig::decode($response);

        $this->assertFalse($body['ok']);
        $this->assertIsString($body['html']);
        $this->assertStringContainsString('Could not reach OmniSyn', $body['html']);
        $this->assertStringContainsString('HTTP_401', $body['html']);
        $this->assertStringContainsString('Configuration fault, check the integration id and key', $body['html']);
        $content = (string) $response->getContent();
        $this->assertStringNotContainsString(Wire::FAKE_KEY, $content);
        $bearer = $rig->h->http->requests()[0]->bearer();
        $this->assertNotNull($bearer);
        $this->assertStringNotContainsString($bearer, $content);
        $this->assertSame([], $rig->outboxRepo->rows, 'a connection test never queues a CHECK_SKIPPED event');
    }

    #[Test]
    public function anOutageIsNotAConfigurationFault(): void
    {
        $rig = new ControllerRig($this);
        $rig->h->http->enqueue(FakeTransportException::timeout());

        $body = ControllerRig::decode($rig->testConnection()->handle($rig->post()));

        $this->assertFalse($body['ok']);
        $this->assertIsString($body['html']);
        $this->assertStringContainsString('TIMEOUT', $body['html']);
        $this->assertStringNotContainsString('Configuration fault', $body['html']);
    }

    #[Test]
    public function anUnconfiguredModuleReportsNotConfiguredAndSendsNothing(): void
    {
        $rig = new ControllerRig($this, true, false);

        $body = ControllerRig::decode($rig->testConnection()->handle($rig->post()));

        $this->assertFalse($body['ok']);
        $this->assertIsString($body['html']);
        $this->assertStringContainsString('NOT_CONFIGURED', $body['html']);
        $this->assertSame([], $rig->sent());
    }

    #[Test]
    public function aClerkWithoutTheManagePermissionCannotPing(): void
    {
        $rig = new ControllerRig($this);
        $rig->gate->mayManage = false;

        $response = $rig->testConnection()->handle($rig->post());

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame([], $rig->sent());
    }
}
