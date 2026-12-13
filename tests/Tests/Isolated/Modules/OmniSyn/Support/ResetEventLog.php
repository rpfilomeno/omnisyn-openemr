<?php

/**
 * Ordered record of every collaborator call in a reset test.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

final class ResetEventLog
{
    /** @var list<string> */
    public array $events = [];

    public function add(string $event): void
    {
        $this->events[] = $event;
    }

    public function indexOf(string $event): ?int
    {
        $found = array_search($event, $this->events, true);
        return $found === false ? null : $found;
    }

    public function count(string $event): int
    {
        return count(array_keys($this->events, $event, true));
    }

    /**
     * @return list<string> the events that start with a prefix
     */
    public function withPrefix(string $prefix): array
    {
        return array_values(array_filter($this->events, static fn (string $e): bool => str_starts_with($e, $prefix)));
    }
}
