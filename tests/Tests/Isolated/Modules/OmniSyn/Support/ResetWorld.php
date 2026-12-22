<?php

/**
 * One in-memory stand-in for the lock, the transaction, the auditor, the patient and code stores and the module row store of a reset.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use OpenEMR\Modules\OmniSyn\Provision\Catalogue\CodeEntry;
use OpenEMR\Modules\OmniSyn\Provision\CodeStore;
use OpenEMR\Modules\OmniSyn\Provision\DemoModuleRowStore;
use OpenEMR\Modules\OmniSyn\Provision\DemoPatientStore;
use OpenEMR\Modules\OmniSyn\Provision\DemoResetResult;
use OpenEMR\Modules\OmniSyn\Provision\ResetAuditor;
use OpenEMR\Modules\OmniSyn\Provision\ResetLock;
use OpenEMR\Modules\OmniSyn\Provision\ResetTransaction;

final class ResetWorld implements ResetLock, ResetTransaction, ResetAuditor, DemoPatientStore, CodeStore, DemoModuleRowStore
{
    public bool $lockFree = true;
    public bool $hasResidencyColumn = true;
    public bool $hasCodeType = true;
    /** @var list<string> */
    public array $existingCodes = [];
    /** @var array<string, int> pubpid => pid of patients that exist now */
    public array $patients = [];
    public int $nextPid = 1000;
    public ?string $failCreateFor = null;
    public int $outboxRemoved = 0;
    public int $syncRemoved = 0;
    public ?\Throwable $auditFailure = null;
    /** @var list<string> actor|comment of every audit call */
    public array $audits = [];
    /** @var list<DemoResetResult> */
    public array $auditResults = [];
    /** @var list<list<string>> refs passed to removeOutbox */
    public array $outboxRefs = [];
    /** @var list<list<int>> pids passed to removePatientSync */
    public array $syncPids = [];
    /** @var list<string> codes inserted */
    public array $insertedCodes = [];
    /** @var list<list<int>> pids passed to removeEncounterPanels (plan omnisyn-saved-sheet-toolbar; the method name is assumed) */
    public array $panelPids = [];
    public int $panelsRemoved = 0;

    public function __construct(public readonly ResetEventLog $log)
    {
    }

    public function tryAcquire(): bool
    {
        $this->log->add($this->lockFree ? 'lock.acquired' : 'lock.busy');
        return $this->lockFree;
    }

    public function release(): void
    {
        $this->log->add('lock.release');
    }

    public function run(\Closure $work): mixed
    {
        $this->log->add('tx.begin');
        try {
            $result = $work();
        } catch (\Throwable $e) {
            $this->log->add('tx.rollback');
            throw $e;
        }
        $this->log->add('tx.commit');
        return $result;
    }

    public function record(string $actorUsername, DemoResetResult $result): void
    {
        $this->log->add('audit');
        $this->audits[] = $actorUsername . '|' . $result->summary();
        $this->auditResults[] = $result;
        if ($this->auditFailure !== null) {
            throw $this->auditFailure;
        }
    }

    public function hasColumn(string $column): bool
    {
        $this->log->add('patients.hasColumn');
        return $this->hasResidencyColumn;
    }

    public function findPid(string $pubpid): ?int
    {
        return $this->patients[$pubpid] ?? null;
    }

    public function create(string $pubpid, string $firstName, string $lastName, string $dateOfBirth, string $sex, string $residencyColumn, string $residencyValue): int
    {
        if ($this->failCreateFor === $pubpid) {
            throw new \RuntimeException('SQLSTATE[23000] secret sql text for ' . $pubpid);
        }
        $this->log->add('patients.create:' . $pubpid);
        $this->patients[$pubpid] = $this->nextPid++;
        return $this->patients[$pubpid];
    }

    public function typeId(string $typeKey): ?int
    {
        return $this->hasCodeType ? 4 : null;
    }

    public function exists(string $code, int $typeId): bool
    {
        return in_array($code, $this->existingCodes, true);
    }

    public function existingCodes(int $typeId): array
    {
        $existing = [];
        foreach ($this->existingCodes as $code) {
            $existing[strtolower($code)] = true;
        }
        return $existing;
    }

    public function insertEntry(CodeEntry $entry, int $typeId): int
    {
        $this->log->add('codes.insert:' . $entry->code);
        $this->insertedCodes[] = $entry->code;
        $this->existingCodes[] = $entry->code;
        return count($this->insertedCodes);
    }

    public function removeOutbox(array $encounterRefs): int
    {
        $this->log->add('module.removeOutbox');
        $this->outboxRefs[] = $encounterRefs;
        return $this->outboxRemoved;
    }

    public function removePatientSync(array $pids): int
    {
        $this->log->add('module.removeSync');
        $this->syncPids[] = $pids;
        return $this->syncRemoved;
    }

    /**
     * @param list<int> $pids
     */
    public function removeEncounterPanels(array $pids): int
    {
        // Logged under its own prefix: the module. prefix is pinned to the outbox and sync calls by DemoResetServiceTest.
        $this->log->add('panels.remove');
        $this->panelPids[] = $pids;
        return $this->panelsRemoved;
    }
}
