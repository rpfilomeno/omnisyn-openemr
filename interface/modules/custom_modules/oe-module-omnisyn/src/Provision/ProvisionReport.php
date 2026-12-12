<?php

/**
 * Result of a provisioning run: which items were applied, present, skipped or failed.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

final readonly class ProvisionReport
{
    /**
     * @param list<ReportEntry> $entries
     */
    public function __construct(private array $entries = [])
    {
    }

    public function with(Step $step, string $name, Outcome $outcome): self
    {
        return new self([...$this->entries, new ReportEntry($step, $name, $outcome)]);
    }

    /**
     * @param class-string<\Throwable> $cause
     */
    public function withFailure(Step $step, string $name, string $cause): self
    {
        return new self([...$this->entries, new ReportEntry($step, $name, Outcome::Failed, $cause)]);
    }

    public function merge(self $other): self
    {
        return new self([...$this->entries, ...$other->entries]);
    }

    /**
     * @return list<ReportEntry>
     */
    public function entries(): array
    {
        return $this->entries;
    }

    public function outcome(Step $step, string $name): ?Outcome
    {
        foreach ($this->entries as $entry) {
            if ($entry->step === $step && $entry->name === $name) {
                return $entry->outcome;
            }
        }
        return null;
    }

    /**
     * @return list<string> "step.name" labels with the given outcome
     */
    public function labels(Outcome $outcome): array
    {
        $labels = [];
        foreach ($this->entries as $entry) {
            if ($entry->outcome === $outcome) {
                $labels[] = $entry->label();
            }
        }
        return $labels;
    }

    public function hasFailed(): bool
    {
        return $this->labels(Outcome::Failed) !== [];
    }
}
