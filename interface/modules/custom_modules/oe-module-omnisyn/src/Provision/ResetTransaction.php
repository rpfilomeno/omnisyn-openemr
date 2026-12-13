<?php

/**
 * Runs work in one database transaction: commit on success, roll back on any throw.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

interface ResetTransaction
{
    /**
     * The work must not open a transaction of its own: the application connection does not nest them, and a nested
     * begin commits what the outer one did so far.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    public function run(\Closure $work): mixed;
}
