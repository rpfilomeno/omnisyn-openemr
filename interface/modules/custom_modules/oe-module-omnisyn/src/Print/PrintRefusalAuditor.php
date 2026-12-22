<?php

/**
 * Records a refused or denied print attempt. The record carries a reason code only.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Print;

interface PrintRefusalAuditor
{
    /**
     * @param string $reason a short fixed code, never free text, a name, a fee or a claim reference
     */
    public function recordRefusal(string $actorUsername, int $pid, string $reason): void;
}
