<?php

/**
 * Reads CheckOutcome values (Checked or Skipped) without depending on exact property names.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use OutOfBoundsException;

final class OutcomeReader
{
    public static function isChecked(object $outcome): bool
    {
        return Probe::kind($outcome) === 'Checked';
    }

    public static function isSkipped(object $outcome): bool
    {
        return Probe::kind($outcome) === 'Skipped';
    }

    public static function reason(object $outcome): string
    {
        $reason = Probe::get($outcome, 'reason');
        return is_string($reason) ? $reason : get_debug_type($reason);
    }

    public static function httpStatus(object $outcome): ?int
    {
        foreach (['httpStatus', 'http_status', 'status'] as $name) {
            if (Probe::has($outcome, $name)) {
                $v = Probe::get($outcome, $name);
                return is_int($v) ? $v : null;
            }
        }
        return null;
    }

    public static function claim(object $outcome): mixed
    {
        foreach (['result', 'claim', 'claimResult', 'claim_result'] as $name) {
            if (Probe::has($outcome, $name)) {
                return Probe::get($outcome, $name);
            }
        }
        throw new OutOfBoundsException('Checked outcome exposes no claim result');
    }

    /**
     * The claim status string of a Checked outcome.
     */
    public static function status(object $outcome): string
    {
        $status = Probe::get(self::claim($outcome), 'status');
        return is_string($status) ? $status : get_debug_type($status);
    }
}
