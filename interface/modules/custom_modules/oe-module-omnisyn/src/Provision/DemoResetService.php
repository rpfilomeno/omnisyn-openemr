<?php

/**
 * Resets the synthetic demo: deletes the demo patients and what depends on them, seeds them again, restores the demo
 * accounts and the missing demo role-map entries. Report and log carry counts only, never a name, id or secret.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

use Doctrine\DBAL\Exception as DbalException;
use OpenEMR\Common\Crypto\CryptoGenException;
use OpenEMR\Modules\OmniSyn\Mapping\EncounterRefFactory;
use Psr\Log\LoggerInterface;

final readonly class DemoResetService implements DemoResetRunner
{
    /**
     * @param ?string $residencyField the stored residency field id; the demo patients cannot be seeded again without it
     */
    public function __construct(
        private ResetLock $lock,
        private ResetTransaction $transaction,
        private DemoPatientPurger $purger,
        private DemoModuleRowStore $moduleRows,
        private DemoOverrideCleaner $overrides,
        private DemoSeeder $seeder,
        private DemoPatientStore $patients,
        private CodeStore $codes,
        private EncounterRefFactory $encounterRefs,
        private DemoUserResetter $users,
        private DemoRoleMapMerger $roleMap,
        private ResetAuditor $auditor,
        private LoggerInterface $logger,
        private ?string $residencyField,
    ) {
    }

    public function reset(string $actorUsername): DemoResetOutcome
    {
        if (!$this->lock->tryAcquire()) {
            $this->logger->warning('OmniSyn demo reset not started: another reset is running');
            return DemoResetOutcome::alreadyRunning();
        }
        try {
            return $this->resetLocked($actorUsername);
        } finally {
            $this->lock->release();
        }
    }

    private function resetLocked(string $actorUsername): DemoResetOutcome
    {
        // Read only: a refusal writes nothing, so a demo is never left half deleted for a reason known in advance.
        $pids = $this->purger->demoPatientPids();
        $refusal = $this->refusal($pids);
        if ($refusal !== null) {
            $this->logger->warning('OmniSyn demo reset refused', ['reason' => $refusal->value]);
            return DemoResetOutcome::refused($refusal);
        }
        try {
            [$result, $restored] = $this->transaction->run(fn(): array => $this->work($pids));
        } catch (DemoResetRefused $e) {
            $this->logger->warning('OmniSyn demo reset refused', ['reason' => $e->refusal->value]);
            return DemoResetOutcome::refused($e->refusal);
        } catch (CryptoGenException | DbalException | \JsonException | \RuntimeException | \Random\RandomException $e) {
            // The class only: a database exception message can carry SQL and bound values.
            $this->logger->error('OmniSyn demo reset failed and was rolled back', ['exception_class' => $e::class]);
            return DemoResetOutcome::failed();
        }
        // The transaction is committed. ACL groups are written by core's own ACL layer, outside it; idempotent.
        $result = $result->withGroupsFailed($this->users->assignGroups($restored));
        if ($result->groupsFailed > 0) {
            $this->logger->warning('OmniSyn demo reset left users without their ACL groups; press Reset again', ['groups_failed' => $result->groupsFailed]);
        }
        $this->audit($actorUsername, $result);
        return DemoResetOutcome::done($result);
    }

    /**
     * @param list<int> $pids
     */
    private function refusal(array $pids): ?DemoResetRefusal
    {
        $field = $this->residencyField;
        if ($field === null || DemoSeeder::isReservedColumn($field) || !$this->patients->hasColumn($field)) {
            return DemoResetRefusal::ResidencyFieldUnavailable;
        }
        if ($this->codes->typeId(DemoPatients::CODE_TYPE_KEY) === null) {
            return DemoResetRefusal::NoCodeType;
        }
        if ($this->purger->hasPubpidConflict()) {
            return DemoResetRefusal::PubpidConflict;
        }
        if ($this->purger->hasUnsupportedForms($pids)) {
            return DemoResetRefusal::UnsupportedForm;
        }
        return null;
    }

    /**
     * The whole database part, run inside one transaction. Throws when the demo patients are not all there at the
     * end, so the transaction rolls back instead of committing an empty or partial demo.
     *
     * @param list<int> $pids
     * @return array{DemoResetResult, DemoUserRestoreResult}
     */
    private function work(array $pids): array
    {
        // Checked again inside the transaction: a row added since the read only precheck refuses and rolls back.
        if ($this->purger->hasUnsupportedForms($pids)) {
            throw new DemoResetRefused(DemoResetRefusal::UnsupportedForm);
        }
        $refs = [];
        foreach ($this->purger->encounters($pids) as $visit) {
            $refs[] = $this->encounterRefs->forEncounter($visit['pid'], $visit['encounter']);
        }
        $deleted = $this->purger->purge($pids);
        $outbox = $this->moduleRows->removeOutbox($refs);
        $sync = $this->moduleRows->removePatientSync($pids);
        $overridesRemoved = $this->overrides->clean($pids);

        $codesMissing = $this->missingCodes();
        $report = $this->seeder->seed($this->residencyField);
        $created = 0;
        foreach (DemoPatients::all() as $patient) {
            if ($report->outcome(Step::Demo, 'patient.' . $patient->pubpid) !== Outcome::Applied) {
                throw new \RuntimeException('A demo patient was not created again.');
            }
            $created++;
        }

        $restored = $this->users->restoreRows();
        $roleMapAdded = 0;
        foreach ($this->roleMap->merge()->entries() as $entry) {
            if ($entry->outcome === Outcome::Applied && str_starts_with($entry->name, 'role_map.')) {
                $roleMapAdded++;
            }
        }
        return [
            new DemoResetResult(
                count($pids),
                $deleted,
                $created,
                $codesMissing,
                $outbox,
                $sync,
                $overridesRemoved,
                $restored->created,
                $restored->reset,
                $restored->skipped,
                $roleMapAdded,
                0,
            ),
            $restored,
        ];
    }

    private function missingCodes(): int
    {
        $typeId = $this->codes->typeId(DemoPatients::CODE_TYPE_KEY);
        if ($typeId === null) {
            return 0;
        }
        $missing = 0;
        foreach (DemoPatients::CODES as $code) {
            if (!$this->codes->exists($code, $typeId)) {
                $missing++;
            }
        }
        return $missing;
    }

    /**
     * After the commit. A failed audit write is logged with the event in full and changes nothing else: the reset
     * is done.
     */
    private function audit(string $actorUsername, DemoResetResult $result): void
    {
        try {
            $this->auditor->record($actorUsername, $result);
        } catch (CryptoGenException | DbalException | \JsonException | \RuntimeException | \Random\RandomException $e) {
            $this->logger->error('OmniSyn demo reset audit event could not be written', [
                'event' => EventAuditResetAuditor::EVENT,
                'actor' => $actorUsername,
                'counts' => $result->summary(),
                'exception_class' => $e::class,
            ]);
        }
    }
}
