<?php

/**
 * Deterministic PSR-20 clock with millisecond resolution, for time budget boundaries.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;

final class MillisecondClock implements ClockInterface
{
    public function __construct(private int $unixMs = 1_800_000_000_000)
    {
    }

    public function now(): DateTimeImmutable
    {
        $moment = DateTimeImmutable::createFromFormat('U.u', sprintf('%d.%03d000', intdiv($this->unixMs, 1000), $this->unixMs % 1000));
        if ($moment === false) {
            throw new \LogicException('Cannot build a moment from ' . $this->unixMs);
        }
        return $moment;
    }

    public function unixMs(): int
    {
        return $this->unixMs;
    }

    public function advanceMs(int $milliseconds): void
    {
        $this->unixMs += $milliseconds;
    }
}
