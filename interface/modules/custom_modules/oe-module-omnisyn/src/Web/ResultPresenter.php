<?php

/**
 * Renders OmniSyn results with Twig. Decides blocking once, from status alone.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Web;

use OpenEMR\Modules\OmniSyn\Client\Dto\Checked;
use OpenEMR\Modules\OmniSyn\Client\Dto\CheckOutcome;
use OpenEMR\Modules\OmniSyn\Client\Dto\NeedsInput;
use OpenEMR\Modules\OmniSyn\Client\Dto\Skipped;
use OpenEMR\Modules\OmniSyn\Client\Dto\TasksResult;
use OpenEMR\Modules\OmniSyn\Client\OmniSynClient;
use OpenEMR\Modules\OmniSyn\Demo\DemoScenario;
use OpenEMR\Modules\OmniSyn\Mapping\ClerkFieldCatalog;
use OpenEMR\Modules\OmniSyn\Mapping\GrossRequirement;
use OpenEMR\Modules\OmniSyn\Panel\SavedSheet;
use Twig\Environment;

final readonly class ResultPresenter
{
    public const STATE_UNAVAILABLE = 'unavailable';
    public const STATE_RESIDENCY = 'residency';
    public const STATE_SETUP = 'setup';
    public const STATE_DISABLED = 'disabled';
    public const STATE_NEEDS_GROSS = 'needs_gross';

    public const CLAIM_TYPES = ['DAY_SURGERY', 'CDMP', 'ONCOLOGY', 'COB', 'PRE_POST', 'WORK_INJURY', 'SOC_OUTPATIENT', 'ACUTE_GP', 'PERSONAL_ACCIDENT', 'SOC'];
    public const CARE_SETTINGS = ['OUTPATIENT', 'DAY_SURGERY', 'INPATIENT'];

    public function __construct(private Environment $twig)
    {
    }

    /**
     * Only status BLOCKED blocks. REFERRED does not, even when it carries blocking items.
     *
     * @param list<string> $notes
     * @param ?PanelContext $context optional display facts for the panel header; never a patient name
     */
    public function present(CheckOutcome $outcome, array $notes = [], ?PanelContext $context = null): PresentedResult
    {
        if ($outcome instanceof Checked) {
            $result = $outcome->result;
            $blocks = $result->status === 'BLOCKED';
            $needsConfirm = $result->status === 'ADVISORY';
            return new PresentedResult(
                'checked',
                $blocks,
                $needsConfirm,
                $this->twig->render('omnisyn/result_panel.html.twig', [
                    'result' => $result,
                    'view' => PanelViewModel::from($result, $context ?? new PanelContext()),
                    'errCodes' => array_values(array_unique(array_filter(
                        $result->errCodes,
                        static fn (string $code): bool => $code !== '',
                    ))),
                    'needsConfirm' => $needsConfirm,
                    'notes' => $notes,
                ]),
            );
        }
        if ($outcome instanceof Skipped) {
            return new PresentedResult(
                'skipped',
                false,
                false,
                $this->twig->render('omnisyn/badge.html.twig', [
                    'state' => 'skipped',
                    'reason' => $outcome->reason->value,
                    'configurationFault' => $outcome->isConfigurationFault(),
                    'contractFault' => $outcome->contractFault,
                    'serverMessage' => $outcome->serverMessage,
                    'notes' => $notes,
                ]),
            );
        }
        if ($outcome instanceof NeedsInput && $outcome->field === OmniSynClient::GROSS_FIELD) {
            // Fixed localised text only: nothing the server said is echoed.
            return $this->local(self::STATE_NEEDS_GROSS, $notes);
        }
        return $this->local(self::STATE_SETUP, $notes);
    }

    /**
     * A local state: no check was attempted, so no event is queued.
     *
     * @param list<string> $notes
     */
    public function local(string $state, array $notes = []): PresentedResult
    {
        return new PresentedResult(
            $state,
            false,
            false,
            $this->twig->render('omnisyn/badge.html.twig', ['state' => $state, 'notes' => $notes]),
            $state === self::STATE_NEEDS_GROSS,
        );
    }

    public function tasks(TasksResult $result): string
    {
        return $this->twig->render('omnisyn/tasks.html.twig', ['tasks' => $result->tasks]);
    }

    /**
     * @param list<DemoScenario> $scenarios the demo scenarios to offer in the dropdown; none renders no dropdown
     * @param ?SavedSheet $saved set for a fee sheet with saved lines: the fields are locked and no dropdown is shown
     */
    public function toolbar(array $scenarios = [], ?SavedSheet $saved = null): string
    {
        return $this->twig->render('omnisyn/toolbar.html.twig', [
            'saved' => $saved,
            'scenarios' => $saved !== null ? [] : array_map(
                static fn(DemoScenario $scenario): array => [
                    'id' => $scenario->id,
                    'title' => $scenario->title,
                    'encounterDate' => $scenario->encounterDate,
                    'afterBackoffice' => $scenario->afterBackoffice,
                    'fill' => $scenario->fillData(),
                ],
                $scenarios,
            ),
            'grossExemptClaimType' => GrossRequirement::EXEMPT_CLAIM_TYPE,
            'grossExemptScheme' => GrossRequirement::EXEMPT_SCHEME,
            'claimTypes' => self::CLAIM_TYPES,
            'careSettings' => self::CARE_SETTINGS,
            'groups' => ClerkFieldCatalog::groups(),
            'lineClaimTypes' => ClerkFieldCatalog::lineItemClaimTypes(),
            'lineTypes' => ClerkFieldCatalog::LINE_ITEM_TYPES,
        ]);
    }
}
