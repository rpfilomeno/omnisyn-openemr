<?php

/**
 * Logs only method, route template, status, claim_ref, timing and skip reason.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Client;

use Psr\Log\LoggerInterface;

final readonly class RequestLogger
{
    public function __construct(private LoggerInterface $logger)
    {
    }

    /**
     * Never receives headers, tokens, keys or bodies, so it cannot log them.
     */
    public function log(string $method, string $route, int $status, ?string $claimRef, int $elapsedMs, ?SkipReason $skip): void
    {
        $context = [
            'method' => $method,
            'route' => $route,
            'status' => $status,
            'elapsed_ms' => $elapsedMs,
        ];
        if ($claimRef !== null) {
            $context['claim_ref'] = $claimRef;
        }
        if ($skip !== null) {
            $context['skip_reason'] = $skip->value;
            $this->logger->warning('OmniSyn request skipped', $context);
            return;
        }
        $this->logger->info('OmniSyn request', $context);
    }
}
