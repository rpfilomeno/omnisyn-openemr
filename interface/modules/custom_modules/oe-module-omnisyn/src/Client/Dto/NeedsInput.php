<?php

/**
 * OmniSyn refused the request because the clerk left a required field out. Not an outage: nothing is queued.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Client\Dto;

final readonly class NeedsInput implements CheckOutcome
{
    public function __construct(public string $field)
    {
    }
}
