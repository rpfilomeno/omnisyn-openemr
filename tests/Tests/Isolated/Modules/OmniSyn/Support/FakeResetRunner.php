<?php

/**
 * Test double: the reset service seen from the controller. Records the actor of every call.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use OpenEMR\Modules\OmniSyn\Provision\DemoResetOutcome;
use OpenEMR\Modules\OmniSyn\Provision\DemoResetResult;
use OpenEMR\Modules\OmniSyn\Provision\DemoResetRunner;

final class FakeResetRunner implements DemoResetRunner
{
    /** @var list<string> actor usernames, one per call */
    public array $calls = [];

    public ?\Throwable $failure = null;

    public ?DemoResetOutcome $outcome = null;

    public function reset(string $actorUsername): DemoResetOutcome
    {
        $this->calls[] = $actorUsername;
        if ($this->failure !== null) {
            throw $this->failure;
        }
        return $this->outcome ?? DemoResetOutcome::done(new DemoResetResult(7, ['patient_data' => 7, 'forms' => 3], 7, 9, 2, 1, 7, 1, 2, 0, 3, 0));
    }
}
