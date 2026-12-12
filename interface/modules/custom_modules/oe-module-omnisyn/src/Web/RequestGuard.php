<?php

/**
 * Kill switch, ACL and CSRF checks shared by every POST endpoint.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Web;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class RequestGuard
{
    public function __construct(
        private bool $enabled,
        private bool $configured,
        private AccessGateInterface $gate,
    ) {
    }

    /**
     * False while the base URL, integration id or key is missing: no request can be built.
     */
    public function isConfigured(): bool
    {
        return $this->configured;
    }

    /**
     * @return JsonResponse|null a refusal, or null when the request may proceed
     */
    public function denyCheck(Request $request): ?JsonResponse
    {
        return $this->deny($request, $this->gate->mayCheck());
    }

    public function denyManage(Request $request): ?JsonResponse
    {
        return $this->deny($request, $this->gate->mayManage());
    }

    private function deny(Request $request, bool $allowed): ?JsonResponse
    {
        // With the kill switch off no controller does any work and nothing is sent anywhere.
        if (!$this->enabled) {
            return new JsonResponse(['state' => 'disabled'], Response::HTTP_NOT_FOUND);
        }
        if (!$allowed || $this->gate->currentUser() === null) {
            return new JsonResponse(['state' => 'forbidden'], Response::HTTP_FORBIDDEN);
        }
        if (!$request->isMethod('POST') || !$this->gate->csrfValid($request->request->getString('csrf_token_form'))) {
            return new JsonResponse(['state' => 'forbidden'], Response::HTTP_FORBIDDEN);
        }
        return null;
    }
}
