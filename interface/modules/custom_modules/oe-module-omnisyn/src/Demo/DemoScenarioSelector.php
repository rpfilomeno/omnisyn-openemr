<?php

/**
 * Decides which demo scenarios the fee sheet of one patient offers.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Demo;

use OpenEMR\Modules\OmniSyn\Provision\CodeStore;
use OpenEMR\Modules\OmniSyn\Provision\DemoPatients;
use OpenEMR\Modules\OmniSyn\Provision\DemoResetMode;

final readonly class DemoScenarioSelector
{
    public function __construct(
        private DemoResetMode $mode,
        private DemoScenarios $scenarios,
        private PubpidReader $pubpids,
        private CodeStore $codes,
        private ?DiagnosisDescriptions $descriptions = null,
    ) {
    }

    /**
     * Empty unless this stack is a demo stack and the patient is one of the synthetic demo patients.
     *
     * @return list<DemoScenario>
     */
    public function forPatient(int $pid): array
    {
        if ($this->mode === DemoResetMode::Off || $pid <= 0) {
            return [];
        }
        $pubpid = $this->pubpids->pubpid($pid);
        if ($pubpid === null || !in_array($pubpid, DemoPatients::pubpids(), true)) {
            return [];
        }
        return array_values(array_map(
            $this->described(...),
            array_filter($this->scenarios->forPatient($pubpid), $this->usable(...)),
        ));
    }

    /**
     * Adds the stored description to each diagnosis code, so the fee sheet can show it on the line the core
     * form adds without one.
     */
    private function described(DemoScenario $scenario): DemoScenario
    {
        if ($this->descriptions === null) {
            return $scenario;
        }
        $descriptions = $this->descriptions;
        return $scenario->withCodes(array_map(
            static fn(DemoScenarioCode $code): DemoScenarioCode => $code->withDescription(
                $descriptions->describe($code->type, $code->code),
            ),
            $scenario->codes,
        ));
    }

    /**
     * A site-local code is made by an admin and is not in the seed: the scenario is offered only when it exists.
     */
    private function usable(DemoScenario $scenario): bool
    {
        foreach ($scenario->codes as $code) {
            if (!$code->siteLocal) {
                continue;
            }
            $typeId = $this->codes->typeId($code->type);
            if ($typeId === null || !$this->codes->exists($code->code, $typeId)) {
                return false;
            }
        }
        return true;
    }
}
