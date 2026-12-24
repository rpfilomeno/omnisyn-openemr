<?php

/**
 * Builds the real CheckController with the saved-sheet collaborators of plan omnisyn-saved-sheet-toolbar on fakes.
 *
 * Assumed names (the plan leaves them open): namespace OpenEMR\Modules\OmniSyn\Panel for SavedSheetPanel (constructed
 * with the BillingLineReader, the repository and the logger, in that order), EncounterPanelRepositoryInterface and StoredPanel;
 * CheckController gets them as the optional named constructor parameters $panels, $savedSheet and $logger. Every
 * assumption lives in this file, so a different name is a one-place change.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use OpenEMR\Modules\OmniSyn\Demo\DemoScenarioSelector;
use OpenEMR\Modules\OmniSyn\Mapping\BodyAllowList;
use OpenEMR\Modules\OmniSyn\Mapping\ClerkFieldParser;
use OpenEMR\Modules\OmniSyn\Mapping\FacilityTokenFactory;
use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetMapper;
use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetPostParser;
use OpenEMR\Modules\OmniSyn\Mapping\PatientAttributeMapper;
use OpenEMR\Modules\OmniSyn\Mapping\SnapshotFactory;
use OpenEMR\Modules\OmniSyn\Panel\SavedSheetPanel;
use OpenEMR\Modules\OmniSyn\Patient\AgeCalculator;
use OpenEMR\Modules\OmniSyn\Patient\PatientSyncService;
use OpenEMR\Modules\OmniSyn\Print\BillItem;
use OpenEMR\Modules\OmniSyn\Web\CheckController;
use OpenEMR\Modules\OmniSyn\Web\ResultPresenter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final readonly class PanelRig
{
    public ControllerRig $rig;
    public FakeBillingLineReader $lines;
    public InMemoryEncounterPanelRepository $panels;
    public SpyLogger $logger;

    public function __construct(TestCase $case, bool $enabled = true, bool $configured = true)
    {
        $this->rig = new ControllerRig($case, $enabled, $configured);
        $this->lines = new FakeBillingLineReader();
        $this->panels = new InMemoryEncounterPanelRepository();
        $this->logger = new SpyLogger();
    }

    public function controller(?DemoScenarioSelector $demoScenarios = null): CheckController
    {
        $rig = $this->rig;
        $snapshots = new SnapshotFactory($rig->encounters, new FeeSheetPostParser());
        $mapper = new FeeSheetMapper(
            $rig->tokens,
            $rig->refs,
            new FacilityTokenFactory(Wire::FAKE_SALT, 'default'),
            new BodyAllowList(),
            ['TOSP'],
        );
        $patients = new PatientSyncService(
            $rig->facts,
            new PatientAttributeMapper(new AgeCalculator($rig->h->clock), new BodyAllowList(), 'residency', ['Singaporean' => 'SC']),
            $rig->tokens,
            new InMemoryPatientSyncRepository(),
            $rig->client,
            $rig->keys,
            'residency',
        );
        return new CheckController(
            $rig->guard,
            $rig->gate,
            $rig->actingUsers,
            $rig->encounters,
            $rig->refs,
            $snapshots,
            $mapper,
            $patients,
            $rig->client,
            $rig->outbox,
            $rig->budget,
            $rig->presenter,
            new ClerkFieldParser(),
            demoScenarios: $demoScenarios,
            tokens: $rig->tokens,
            clock: $rig->h->clock,
            panels: $this->panels,
            savedSheet: new SavedSheetPanel($this->lines, $this->panels, $this->logger),
            logger: $this->logger,
        );
    }

    /**
     * Saves a fee line on the session's encounter, as the core fee sheet would.
     */
    public function saveLine(?string $fee, string $code = '1B', bool $diagnosis = false): self
    {
        $this->lines->add(ControllerRig::PID, ControllerRig::ENCOUNTER, new BillItem('TOSP', $code, '', 'Line ' . $code, $fee), 1, $diagnosis);
        return $this;
    }

    /**
     * @return array<string, mixed> the decoded JSON of the init answer
     */
    public function init(?DemoScenarioSelector $demoScenarios = null): array
    {
        return ControllerRig::decode($this->controller($demoScenarios)->handle($this->rig->post(['action' => 'init'])));
    }

    /**
     * @param array<string, mixed> $fields
     */
    public function check(array $fields = []): Request
    {
        return $this->rig->checkPost($fields + ['source' => 'saved']);
    }

    public function presenter(): ResultPresenter
    {
        return $this->rig->presenter;
    }
}
