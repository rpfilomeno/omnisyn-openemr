<?php

/**
 * The six contract operations. Network outcomes are returned as values, not thrown.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Client;

use OpenEMR\Modules\OmniSyn\Auth\ActingUser;
use OpenEMR\Modules\OmniSyn\Client\Dto\CheckOutcome;
use OpenEMR\Modules\OmniSyn\Client\Dto\ClaimResult;
use OpenEMR\Modules\OmniSyn\Client\Dto\EventResult;
use OpenEMR\Modules\OmniSyn\Client\Dto\PatientPutResult;
use OpenEMR\Modules\OmniSyn\Client\Dto\PingResult;
use OpenEMR\Modules\OmniSyn\Client\Dto\Skipped;
use OpenEMR\Modules\OmniSyn\Client\Dto\TasksResult;

interface OmniSynClientInterface
{
    /**
     * Heartbeat. Bypasses and never moves the circuit breaker.
     */
    public function ping(ActingUser $user): PingResult|Skipped;

    /**
     * @param array<string, mixed> $body allow-listed patient attributes
     */
    public function putPatient(ActingUser $user, string $patientToken, array $body): PatientPutResult|Skipped;

    /**
     * @param array<string, mixed> $body allow-listed validate body
     */
    public function validate(ActingUser $user, array $body): CheckOutcome;

    public function getClaim(ActingUser $user, string $claimRef): ClaimResult|Skipped;

    public function getTasks(ActingUser $user, string $claimRef): TasksResult|Skipped;

    /**
     * @param array<string, mixed> $body allow-listed event body
     */
    public function postSkippedEvent(ActingUser $user, array $body, string $idempotencyKey): EventResult|Skipped;
}
