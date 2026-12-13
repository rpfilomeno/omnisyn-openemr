<?php

/**
 * Counts of what a demo reset did. Integers only: no names, ids, pubpids, usernames or secrets.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

final readonly class DemoResetResult
{
    /**
     * @param array<string, int> $deletedByTable table name => rows deleted (or, for documents, flagged deleted)
     */
    public function __construct(
        public int $patientsDeleted,
        public array $deletedByTable,
        public int $patientsCreated,
        public int $codesAdded,
        public int $outboxRemoved,
        public int $syncRemoved,
        public int $overridesRemoved,
        public int $usersCreated,
        public int $usersReset,
        public int $usersSkipped,
        public int $roleMapAdded,
        public int $groupsFailed,
    ) {
    }

    public function rowsDeleted(): int
    {
        return array_sum($this->deletedByTable);
    }

    public function withGroupsFailed(int $groupsFailed): self
    {
        return new self(
            $this->patientsDeleted,
            $this->deletedByTable,
            $this->patientsCreated,
            $this->codesAdded,
            $this->outboxRemoved,
            $this->syncRemoved,
            $this->overridesRemoved,
            $this->usersCreated,
            $this->usersReset,
            $this->usersSkipped,
            $this->roleMapAdded,
            $groupsFailed,
        );
    }

    /**
     * Counts as one line of text for the audit event; no row content.
     */
    public function summary(): string
    {
        return 'patients_deleted=' . $this->patientsDeleted
            . ' rows_deleted=' . $this->rowsDeleted()
            . ' patients_created=' . $this->patientsCreated
            . ' codes_added=' . $this->codesAdded
            . ' outbox_removed=' . $this->outboxRemoved
            . ' sync_removed=' . $this->syncRemoved
            . ' overrides_removed=' . $this->overridesRemoved
            . ' users_created=' . $this->usersCreated
            . ' users_reset=' . $this->usersReset
            . ' users_skipped=' . $this->usersSkipped
            . ' role_map_added=' . $this->roleMapAdded
            . ' groups_failed=' . $this->groupsFailed;
    }
}
