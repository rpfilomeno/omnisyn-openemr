<?php

/**
 * Patient cost estimate endpoint: re-reads a stored claim result and renders the printout. Writes nothing to
 * OmniSyn. The patient name, facility and saved fee-sheet lines are read from OpenEMR and appear in this
 * response only: never in a request to OmniSyn, in a log, in the outbox or on the on-screen panel. The patient token,
 * which OmniSyn already receives, also appears on paper and in this response, always, besides the OmniSyn requests;
 * it is never logged.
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
use OpenEMR\Modules\OmniSyn\Client\Dto\Skipped;
use OpenEMR\Modules\OmniSyn\Client\OmniSynClientInterface;
use OpenEMR\Modules\OmniSyn\Mapping\EncounterGatewayInterface;
use OpenEMR\Modules\OmniSyn\Mapping\EncounterRefFactory;
use OpenEMR\Modules\OmniSyn\Mapping\PatientTokenFactory;
use OpenEMR\Modules\OmniSyn\Patient\PatientNameReader;
use OpenEMR\Modules\OmniSyn\Print\BillingLineReader;
use OpenEMR\Modules\OmniSyn\Print\FacilityReader;
use OpenEMR\Modules\OmniSyn\Print\PrintAuditor;
use OpenEMR\Modules\OmniSyn\Print\PrintRefusalAuditor;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

final readonly class PrintController
{
    private const REF_PATTERN = '/^[A-Za-z0-9_-]{1,64}$/D';

    /**
     * @param string $stylesheetUrl root-relative URL of the print stylesheet, loaded by the printout document
     * @param ?PatientNameAccess $nameAccess the patient demographics check; with none the name is never read
     * @param ?PrintRefusalAuditor $refusals records refused attempts by reason code
     */
    public function __construct(
        private RequestGuard $guard,
        private AccessGateInterface $gate,
        private ActingUserResolver $actingUsers,
        private EncounterGatewayInterface $encounters,
        private EncounterRefFactory $encounterRefs,
        private OmniSynClientInterface $client,
        private PatientTokenFactory $tokens,
        private PatientNameReader $names,
        private FacilityReader $facilities,
        private BillingLineReader $billing,
        private PrintAuditor $auditor,
        private Environment $twig,
        private ClockInterface $clock,
        private string $stylesheetUrl = '',
        private ?PatientNameAccess $nameAccess = null,
        private ?PrintRefusalAuditor $refusals = null,
    ) {
    }

    public function handle(Request $request): JsonResponse
    {
        $denied = $this->guard->denyCheck($request);
        if ($denied !== null) {
            $this->audit('denied');
            return $this->noStore($denied);
        }
        $claimRef = $request->request->getString('claim_ref');
        if (!$this->guard->isConfigured() || preg_match(self::REF_PATTERN, $claimRef) !== 1) {
            return $this->refusal(Response::HTTP_BAD_REQUEST, 'invalid-request');
        }
        $user = $this->gate->currentUser();
        $pid = $this->gate->activePid();
        $encounter = $this->gate->activeEncounter();
        $header = $pid > 0 && $encounter > 0 ? $this->encounters->header($pid, $encounter) : null;
        if ($user === null || $header === null) {
            return $this->refusal(Response::HTTP_FORBIDDEN, 'no-encounter');
        }
        $acting = $this->actingUsers->resolve($user, $header->facilityId);
        if ($acting === null) {
            return $this->refusal(Response::HTTP_FORBIDDEN, 'no-role');
        }

        // The claim reference comes from the browser: it is trusted only for the encounter open in this session.
        $claim = $this->client->getClaim($acting, $claimRef);
        if ($claim instanceof Skipped) {
            return $this->refusal(Response::HTTP_SERVICE_UNAVAILABLE, 'unavailable');
        }
        if ($claim->encounterRef !== $this->encounterRefs->forEncounter($pid, $encounter)) {
            return $this->refusal(Response::HTTP_FORBIDDEN, 'foreign-claim');
        }
        if ($claim->status === 'BLOCKED' || $claim->status === 'UNPRICED') {
            return $this->refusal(Response::HTTP_CONFLICT, 'not-printable');
        }

        $token = $this->tokens->forPid($pid);
        // The printout must always carry the token; without a usable one nothing is rendered or audited as printed.
        if (trim($token) === '') {
            return $this->refusal(Response::HTTP_CONFLICT, 'no-token');
        }

        $view = PrintViewModel::from(
            $claim,
            $this->facilities->forFacility($header->facilityId),
            // Without the demographics permission the name is not even read.
            $this->nameAccess?->mayReadPatientName() === true ? $this->names->fullName($pid) : null,
            $token,
            $this->billing->savedLines($pid, $encounter),
            $header->serviceDate,
            $this->clock->now(),
            $this->claimType($request),
        );
        $note = $view->itemsListed ? '' : trim($this->twig->render('omnisyn/print_note.html.twig'));
        // The browser asks first whether the items would be listed: nothing is rendered or audited when not.
        if (!$view->itemsListed && $request->request->getString('require_items') === '1') {
            return $this->noStore(new JsonResponse([
                'withheld' => true,
                'items_listed' => false,
                'note' => $note,
            ]));
        }
        $html = $this->twig->render('omnisyn/patient_estimate.html.twig', [
            'view' => $view,
            'stylesheetUrl' => $this->stylesheetUrl,
        ]);
        $this->auditor->recordPrint($user->username, $pid, $claimRef);

        return $this->noStore(new JsonResponse([
            'html' => $html,
            'items_listed' => $view->itemsListed,
            'note' => $note,
        ]));
    }

    /**
     * The claim type the clerk chose is shown on paper only, and only when it is one of the known values.
     */
    private function claimType(Request $request): ?string
    {
        $claimType = trim($request->request->getString('claim_type'));
        return in_array($claimType, ResultPresenter::CLAIM_TYPES, true) ? $claimType : null;
    }

    /**
     * A generic refusal: no detail about the cause, no exception text, no patient data.
     */
    private function refusal(int $status, string $reason): JsonResponse
    {
        $this->audit($reason);
        return $this->noStore(new JsonResponse(['state' => 'invalid'], $status));
    }

    /**
     * One audit event per refused attempt: a reason code only, nothing from the request or the claim.
     */
    private function audit(string $reason): void
    {
        $this->refusals?->recordRefusal($this->gate->currentUser()->username ?? '', $this->gate->activePid(), $reason);
    }

    private function noStore(JsonResponse $response): JsonResponse
    {
        $response->headers->set('Cache-Control', 'no-store');
        return $response;
    }
}
