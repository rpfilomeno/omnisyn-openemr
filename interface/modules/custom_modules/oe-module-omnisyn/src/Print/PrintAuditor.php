<?php

/**
 * Records that an estimate was printed. The record never carries the patient name.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Print;

interface PrintAuditor
{
    public function recordPrint(string $actorUsername, int $pid, string $claimRef): void;
}
