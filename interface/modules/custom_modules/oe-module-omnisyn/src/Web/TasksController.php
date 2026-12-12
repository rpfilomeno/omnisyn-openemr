<?php

/**
 * Read-only refresh of a stored claim result or its tasks. Writes nothing to OmniSyn.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Web;

use OpenEMR\Modules\OmniSyn\Auth\ActingUserResolver;
use OpenEMR\Modules\OmniSyn\Client\Dto\Checked;
use OpenEMR\Modules\OmniSyn\Client\Dto\Skipped;
use OpenEMR\Modules\OmniSyn\Client\OmniSynClientInterface;
use OpenEMR\Modules\OmniSyn\Mapping\EncounterGatewayInterface;
use OpenEMR\Modules\OmniSyn\Mapping\EncounterRefFactory;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class TasksController
{
    private const REF_PATTERN = '/^[A-Za-z0-9_-]{1,64}$/D';

    public function __construct(
        private RequestGuard $guard,
        private AccessGateInterface $gate,
        private ActingUserResolver $actingUsers,
        private EncounterGatewayInterface $encounters,
        private EncounterRefFactory $encounterRefs,
        private OmniSynClientInterface $client,
        private ResultPresenter $presenter,
    ) {
    }

    public function handle(Request $request): JsonResponse
    {
        $denied = $this->guard->denyCheck($request);
        if ($denied !== null) {
            return $denied;
        }
        if (!$this->guard->isConfigured()) {
            return new JsonResponse($this->presenter->local(ResultPresenter::STATE_SETUP)->toArray());
        }
        $claimRef = $request->request->getString('claim_ref');
        if (preg_match(self::REF_PATTERN, $claimRef) !== 1) {
            return new JsonResponse(['state' => 'invalid'], Response::HTTP_BAD_REQUEST);
        }
        $user = $this->gate->currentUser();
        $pid = $this->gate->activePid();
        $encounter = $this->gate->activeEncounter();
        $header = $pid > 0 && $encounter > 0 ? $this->encounters->header($pid, $encounter) : null;
        if ($header === null) {
            // No encounter in the session: nothing a claim could be verified against.
            return new JsonResponse(['state' => 'invalid'], Response::HTTP_FORBIDDEN);
        }
        $acting = $user === null ? null : $this->actingUsers->resolve($user, $header->facilityId);
        if ($acting === null) {
            return new JsonResponse($this->presenter->local(ResultPresenter::STATE_UNAVAILABLE)->toArray());
        }

        // The claim reference comes from the browser, so it is trusted only when the claim it names
        // belongs to the encounter open in this session (pid and encounter come from the session).
        $claim = $this->client->getClaim($acting, $claimRef);
        if ($claim instanceof Skipped) {
            return new JsonResponse($this->presenter->present($claim)->toArray());
        }
        if ($claim->encounterRef !== $this->encounterRefs->forEncounter($pid, $encounter)) {
            return new JsonResponse(['state' => 'invalid'], Response::HTTP_FORBIDDEN);
        }
        if ($request->request->getString('action') === 'claim') {
            return new JsonResponse($this->presenter->present(new Checked($claim))->toArray());
        }
        $tasks = $this->client->getTasks($acting, $claimRef);
        if ($tasks instanceof Skipped) {
            return new JsonResponse($this->presenter->present($tasks)->toArray());
        }
        return new JsonResponse(['state' => 'tasks', 'html' => $this->presenter->tasks($tasks)]);
    }
}
