<?php

/**
 * Whole years of age at the clock's date.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Patient;

use Psr\Clock\ClockInterface;

final readonly class AgeCalculator
{
    public function __construct(private ClockInterface $clock)
    {
    }

    public function years(string $dateOfBirth): ?int
    {
        $dob = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($dateOfBirth, 0, 10));
        if ($dob === false || $dob->format('Y-m-d') !== substr($dateOfBirth, 0, 10)) {
            return null;
        }
        $today = $this->clock->now();
        if ($dob > $today) {
            return null;
        }
        return $dob->diff($today)->y;
    }
}
