<?php

/**
 * Test double: the demo patient purger over an in-memory set of pids.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use OpenEMR\Modules\OmniSyn\Provision\DemoPatientPurger;

final class FakePatientPurger implements DemoPatientPurger
{
    /** @var list<array{string, mixed}> every call, in order */
    public array $calls = [];

    /**
     * @param list<int> $demoPids pids of the demo patients
     * @param list<int> $presentPids pids that have a patient_data row (demo or not)
     * @param list<array{pid: int, encounter: int}> $encounters
     * @param array<string, int> $purgeCounts
     */
    public function __construct(
        public array $demoPids = [],
        public array $presentPids = [],
        public array $encounters = [],
        public bool $conflict = false,
        public bool $unsupported = false,
        public array $purgeCounts = ['patient_data' => 0],
        public ?\Throwable $purgeFailure = null,
        public ?ResetEventLog $log = null,
        /** @var list<bool> answers of the next hasUnsupportedForms calls, consumed first; the flag answers after that */
        public array $unsupportedSequence = [],
    ) {
    }

    public function demoPatientPids(): array
    {
        $this->calls[] = ['demoPatientPids', null];
        return $this->demoPids;
    }

    public function hasPubpidConflict(): bool
    {
        $this->calls[] = ['hasPubpidConflict', null];
        return $this->conflict;
    }

    public function hasUnsupportedForms(array $pids): bool
    {
        $this->calls[] = ['hasUnsupportedForms', $pids];
        if ($this->unsupportedSequence !== []) {
            return array_shift($this->unsupportedSequence);
        }
        return $this->unsupported;
    }

    public function encounters(array $pids): array
    {
        $this->calls[] = ['encounters', $pids];
        return $this->encounters;
    }

    public function pidsPresent(array $pids): array
    {
        $this->calls[] = ['pidsPresent', $pids];
        return array_values(array_intersect($pids, $this->presentPids));
    }

    public function purge(array $pids): array
    {
        $this->calls[] = ['purge', $pids];
        $this->log?->add('purger.purge');
        if ($this->purgeFailure !== null) {
            throw $this->purgeFailure;
        }
        $this->presentPids = array_values(array_diff($this->presentPids, $pids));
        return $this->purgeCounts;
    }

    /**
     * @return list<string> names of the methods that write
     */
    public function writes(): array
    {
        return array_values(array_filter(array_map(static fn (array $c): string => $c[0], $this->calls), static fn (string $n): bool => $n === 'purge'));
    }
}
