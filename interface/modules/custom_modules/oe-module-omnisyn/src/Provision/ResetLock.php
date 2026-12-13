<?php

/**
 * Serializes demo resets across requests and admins.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

interface ResetLock
{
    /**
     * Takes the lock without waiting; false when another reset holds it.
     */
    public function tryAcquire(): bool;

    public function release(): void;
}
