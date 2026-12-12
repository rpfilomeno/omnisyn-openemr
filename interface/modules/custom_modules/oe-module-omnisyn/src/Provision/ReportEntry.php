<?php

/**
 * One provisioning item and its outcome. Carries names only, never a value.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

final readonly class ReportEntry
{
    /**
     * @param class-string<\Throwable>|null $cause class name of the exception behind a failure, never the exception
     */
    public function __construct(
        public Step $step,
        public string $name,
        public Outcome $outcome,
        public ?string $cause = null,
    ) {
    }

    public function label(): string
    {
        return $this->step->value . '.' . $this->name;
    }
}
