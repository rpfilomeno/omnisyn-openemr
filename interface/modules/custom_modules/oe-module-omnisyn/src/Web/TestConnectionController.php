<?php

/**
 * Admin Test connection button: one heartbeat, outside the circuit breaker.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Web;

use OpenEMR\Modules\OmniSyn\Auth\ActingRole;
use OpenEMR\Modules\OmniSyn\Auth\ActingUser;
use OpenEMR\Modules\OmniSyn\Client\Dto\Skipped;
use OpenEMR\Modules\OmniSyn\Client\OmniSynClientInterface;
use OpenEMR\Modules\OmniSyn\Mapping\FacilityTokenFactory;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Twig\Environment;

final readonly class TestConnectionController
{
    public function __construct(
        private RequestGuard $guard,
        private AccessGateInterface $gate,
        private OmniSynClientInterface $client,
        private FacilityTokenFactory $facilities,
        private Environment $twig,
    ) {
    }

    public function handle(Request $request): JsonResponse
    {
        // Disabled while the kill switch is off: the guard answers 404 and no call is made.
        $denied = $this->guard->denyManage($request);
        if ($denied !== null) {
            return $denied;
        }
        $user = $this->gate->currentUser();
        if (!$this->guard->isConfigured()) {
            return new JsonResponse([
                'ok' => false,
                'html' => $this->twig->render('omnisyn/connection_result.html.twig', ['ok' => false, 'reason' => 'NOT_CONFIGURED', 'configurationFault' => false]),
            ]);
        }
        if ($user === null) {
            return new JsonResponse(['ok' => false], 403);
        }
        // A heartbeat needs a token; the least privileged role is used for it.
        $acting = new ActingUser((string) $user->id, ActingRole::ClinicClerk, $this->facilities->forFacility(0));
        $result = $this->client->ping($acting);
        $ok = !$result instanceof Skipped;
        return new JsonResponse([
            'ok' => $ok,
            'html' => $this->twig->render('omnisyn/connection_result.html.twig', [
                'ok' => $ok,
                'reason' => $result instanceof Skipped ? $result->reason->value : '',
                'configurationFault' => $result instanceof Skipped && $result->isConfigurationFault(),
            ]),
        ]);
    }
}
