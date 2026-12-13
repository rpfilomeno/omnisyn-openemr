<?php

/**
 * Thrown inside the reset transaction when a precondition fails there, so the transaction rolls back.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

final class DemoResetRefused extends \RuntimeException
{
    public function __construct(public readonly DemoResetRefusal $refusal)
    {
        parent::__construct('The demo reset was refused.');
    }
}
