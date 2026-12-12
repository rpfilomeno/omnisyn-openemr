<?php

/**
 * Makes sure the patient exists at OmniSyn before a check. Fails closed locally when setup is incomplete.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Patient;

use OpenEMR\Modules\OmniSyn\Auth\ActingUser;
use OpenEMR\Modules\OmniSyn\Client\Dto\Skipped;
use OpenEMR\Modules\OmniSyn\Client\IdempotencyKeyFactory;
use OpenEMR\Modules\OmniSyn\Client\OmniSynClientInterface;
use OpenEMR\Modules\OmniSyn\Mapping\PatientAttributeMapper;
use OpenEMR\Modules\OmniSyn\Mapping\PatientTokenFactory;

final readonly class PatientSyncService
{
    public function __construct(
        private PatientFactsReaderInterface $facts,
        private PatientAttributeMapper $mapper,
        private PatientTokenFactory $tokens,
        private PatientSyncRepositoryInterface $state,
        private OmniSynClientInterface $client,
        private IdempotencyKeyFactory $canonical,
        private ?string $residencyFieldId,
    ) {
    }

    /**
     * No PUT and no later validate happen unless age and residency can both be sourced.
     */
    public function ensure(ActingUser $user, int $pid, bool $force = false): PatientSyncOutcome
    {
        $facts = $this->facts->read($pid, $this->residencyFieldId);
        if ($facts === null) {
            return PatientSyncOutcome::setupIncomplete(SetupIssue::PatientNotFound);
        }
        $mapped = $this->mapper->map($facts);
        if ($mapped->body === null || $mapped->issue !== null) {
            return PatientSyncOutcome::setupIncomplete($mapped->issue ?? SetupIssue::AgeUnavailable);
        }
        $token = $this->tokens->forPid($pid);
        $hash = hash('sha256', $token . '|' . $this->canonical->canonicalJson($mapped->body));
        if (!$force && $this->state->storedHash($pid) === $hash) {
            return PatientSyncOutcome::ready($token);
        }
        $result = $this->client->putPatient($user, $token, $mapped->body);
        if ($result instanceof Skipped) {
            return PatientSyncOutcome::skipped($result);
        }
        $this->state->store($pid, $token, $hash);
        return PatientSyncOutcome::ready($token);
    }
}
