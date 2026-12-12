<?php

/**
 * TasksController: pid and encounter come from the session, a claim of another encounter is refused with no tasks rendered, and only read endpoints are ever called.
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
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Fixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class TasksControllerTest extends TestCase
{
    private const TASK_REASON = 'The accident is not yet confirmed.';

    /**
     * @return array<string, mixed>
     */
    private static function tasksBody(): array
    {
        return [
            'claim_ref' => ControllerRig::CLAIM_REF,
            'tasks' => [[
                'task_id' => '7',
                'task_ref' => 'TASK-DEMO-0007',
                'task_type' => 'CONFIRM_ACCIDENT',
                'state' => 'PENDING',
                'reason' => self::TASK_REASON,
                'recommendation' => 'Ask the employer for the incident report reference.',
            ]],
        ];
    }

    private function assertOnlyReads(ControllerRig $rig): void
    {
        foreach ($rig->h->http->requests() as $request) {
            $this->assertSame('GET', $request->method, 'the task view never writes: ' . $request->method . ' ' . $request->path);
            $this->assertStringNotContainsString('/events', $request->path);
            $this->assertStringNotContainsString('/validate', $request->path);
            $this->assertStringNotContainsString('/patients', $request->path);
            $this->assertStringNotContainsString('decided_by', $request->body . $request->query);
        }
    }

    #[Test]
    public function aClaimOfTheSessionEncounterShowsItsTasksThroughReadEndpointsOnly(): void
    {
        $rig = new ControllerRig($this);
        $rig->h->http->enqueue(
            FakeHttpClient::json(200, $rig->claim('REFERRED')),
            FakeHttpClient::json(200, self::tasksBody()),
        );

        $response = $rig->tasks()->handle($rig->post(['claim_ref' => ControllerRig::CLAIM_REF]));
        $body = ControllerRig::decode($response);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('tasks', $body['state']);
        $this->assertIsString($body['html']);
        $this->assertStringContainsString(self::TASK_REASON, $body['html']);
        $this->assertSame(['GET /integration/v1/claims/CLM-DEMO-0001', 'GET /integration/v1/tasks'], $rig->sent());
        $this->assertSame('claim_ref=CLM-DEMO-0001', $rig->h->http->requests()[1]->query);
        $this->assertOnlyReads($rig);
        $this->assertSame([], $rig->outboxRepo->rows);
    }

    #[Test]
    public function theClaimActionRefreshesTheClaimWithoutFetchingTasks(): void
    {
        $rig = new ControllerRig($this);
        $rig->h->http->enqueue(FakeHttpClient::json(200, $rig->claim('CLEARED')));

        $body = ControllerRig::decode($rig->tasks()->handle($rig->post(['claim_ref' => ControllerRig::CLAIM_REF, 'action' => 'claim'])));

        $this->assertSame('checked', $body['state']);
        $this->assertSame(['GET /integration/v1/claims/CLM-DEMO-0001'], $rig->sent());
        $this->assertOnlyReads($rig);
    }

    #[Test]
    public function aClaimOfAnotherEncounterIsRefusedAndNoTasksAreRequestedOrRendered(): void
    {
        $rig = new ControllerRig($this);
        // Fixtures::ENCOUNTER_REF is not the reference of the session encounter.
        $this->assertNotSame(Fixtures::ENCOUNTER_REF, $rig->encounterRef());
        $rig->h->http->enqueue(
            FakeHttpClient::json(200, Fixtures::claim('REFERRED')),
            FakeHttpClient::json(200, self::tasksBody()),
        );

        $response = $rig->tasks()->handle($rig->post(['claim_ref' => ControllerRig::CLAIM_REF]));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(['state' => 'invalid'], ControllerRig::decode($response), 'no html, no tasks, nothing from the claim');
        $this->assertStringNotContainsString(self::TASK_REASON, (string) $response->getContent());
        $this->assertSame(['GET /integration/v1/claims/CLM-DEMO-0001'], $rig->sent(), 'tasks are never requested for a foreign claim');
    }

    #[Test]
    public function aClaimOfAnotherEncounterIsRefusedForTheClaimActionToo(): void
    {
        $rig = new ControllerRig($this);
        $rig->h->http->enqueue(FakeHttpClient::json(200, Fixtures::claim('CLEARED')));

        $response = $rig->tasks()->handle($rig->post(['claim_ref' => ControllerRig::CLAIM_REF, 'action' => 'claim']));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(['state' => 'invalid'], ControllerRig::decode($response));
    }

    #[Test]
    public function aClaimWithoutAnEncounterRefIsRefused(): void
    {
        $rig = new ControllerRig($this);
        $rig->h->http->enqueue(FakeHttpClient::json(200, $rig->claim('CLEARED', ['encounter_ref' => null])), FakeHttpClient::json(200, self::tasksBody()));

        $response = $rig->tasks()->handle($rig->post(['claim_ref' => ControllerRig::CLAIM_REF]));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertCount(1, $rig->h->http->requests());
    }

    #[Test]
    public function postedPidAndEncounterAreIgnoredTheSessionDecides(): void
    {
        $rig = new ControllerRig($this);
        // A claim that belongs to the encounter the browser claims to have open, not the session one.
        $forged = $rig->refs->forEncounter(999, 888);
        $rig->h->http->enqueue(
            FakeHttpClient::json(200, $rig->claim('REFERRED', ['encounter_ref' => $forged])),
            FakeHttpClient::json(200, self::tasksBody()),
        );

        $response = $rig->tasks()->handle($rig->post(['claim_ref' => ControllerRig::CLAIM_REF, 'pid' => '999', 'encounter' => '888']));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertCount(1, $rig->h->http->requests());
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function badRefProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'space' => ['CLM 1'];
        yield 'path traversal' => ['../events'];
        yield 'query smuggling' => ['CLM-1?x=1'];
        yield 'too long' => [str_repeat('A', 65)];
        yield 'markup' => ['<script>'];
    }

    #[Test]
    #[DataProvider('badRefProvider')]
    public function aMalformedClaimRefIsABadRequestAndSendsNothing(string $ref): void
    {
        $rig = new ControllerRig($this);

        $response = $rig->tasks()->handle($rig->post(['claim_ref' => $ref]));

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(['state' => 'invalid'], ControllerRig::decode($response));
        $this->assertSame([], $rig->sent());
    }

    #[Test]
    public function noEncounterInTheSessionIsRefusedAndSendsNothing(): void
    {
        $rig = new ControllerRig($this);
        $rig->gate->encounter = 0;

        $response = $rig->tasks()->handle($rig->post(['claim_ref' => ControllerRig::CLAIM_REF]));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(['state' => 'invalid'], ControllerRig::decode($response));
        $this->assertSame([], $rig->sent());
    }

    #[Test]
    public function noPatientInTheSessionIsRefusedAndSendsNothing(): void
    {
        $rig = new ControllerRig($this);
        $rig->gate->pid = 0;

        $response = $rig->tasks()->handle($rig->post(['claim_ref' => ControllerRig::CLAIM_REF]));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame([], $rig->sent());
    }

    #[Test]
    public function anEncounterTheGatewayDoesNotKnowIsRefusedAndSendsNothing(): void
    {
        $rig = new ControllerRig($this);
        $rig->gate->encounter = 8;

        $response = $rig->tasks()->handle($rig->post(['claim_ref' => ControllerRig::CLAIM_REF]));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame([], $rig->sent());
    }

    #[Test]
    public function anUnmappedUserSeesTheUnavailableBadgeAndSendsNothing(): void
    {
        $rig = new ControllerRig($this);
        $rig->gate->user = new SessionUser(9, 'nobody');

        $body = ControllerRig::decode($rig->tasks()->handle($rig->post(['claim_ref' => ControllerRig::CLAIM_REF])));

        $this->assertSame('unavailable', $body['state']);
        $this->assertSame([], $rig->sent());
    }

    #[Test]
    public function anUnconfiguredModuleAnswersSetupAndSendsNothing(): void
    {
        $rig = new ControllerRig($this, true, false);

        $body = ControllerRig::decode($rig->tasks()->handle($rig->post(['claim_ref' => ControllerRig::CLAIM_REF])));

        $this->assertSame('setup', $body['state']);
        $this->assertSame([], $rig->sent());
    }

    #[Test]
    public function anOutageOnTheClaimLookupIsShownAsNotCheckedAndNeverQueuesAnEvent(): void
    {
        $rig = new ControllerRig($this);
        $rig->h->http->enqueue(FakeHttpClient::json(503, ['message' => 'down']));

        $response = $rig->tasks()->handle($rig->post(['claim_ref' => ControllerRig::CLAIM_REF]));
        $body = ControllerRig::decode($response);

        $this->assertSame('skipped', $body['state']);
        $this->assertIsString($body['html']);
        $this->assertStringContainsString('OmniSyn: not checked', $body['html']);
        $this->assertSame(['GET /integration/v1/claims/CLM-DEMO-0001'], $rig->sent());
        $this->assertSame([], $rig->outboxRepo->rows);
    }
}
