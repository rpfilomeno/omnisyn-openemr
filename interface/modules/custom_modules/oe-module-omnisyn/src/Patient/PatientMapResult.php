<?php

/**
 * A patient body or the reason none can be built.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Patient;

final readonly class PatientMapResult
{
    /**
     * @param array<string, mixed>|null $body
     */
    public function __construct(public ?array $body, public ?SetupIssue $issue)
    {
    }
}
