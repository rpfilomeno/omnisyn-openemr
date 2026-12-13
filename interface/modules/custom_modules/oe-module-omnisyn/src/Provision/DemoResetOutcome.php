<?php

/**
 * The outcome of one demo reset call.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

final readonly class DemoResetOutcome
{
    private function __construct(
        public DemoResetStatus $status,
        public ?DemoResetRefusal $refusal,
        public ?DemoResetResult $result,
    ) {
    }

    public static function done(DemoResetResult $result): self
    {
        return new self(DemoResetStatus::Done, null, $result);
    }

    public static function alreadyRunning(): self
    {
        return new self(DemoResetStatus::AlreadyRunning, null, null);
    }

    public static function refused(DemoResetRefusal $reason): self
    {
        return new self(DemoResetStatus::Refused, $reason, null);
    }

    public static function failed(): self
    {
        return new self(DemoResetStatus::Failed, null, null);
    }
}
