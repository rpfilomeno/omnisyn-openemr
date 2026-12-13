<?php

/**
 * Writes the one audit event of a demo reset.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

interface ResetAuditor
{
    /**
     * Called once, after the reset's transaction committed. The comment carries the actor and counts only.
     */
    public function record(string $actorUsername, DemoResetResult $result): void;
}
