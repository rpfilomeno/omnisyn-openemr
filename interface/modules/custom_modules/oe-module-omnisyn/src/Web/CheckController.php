<?php

/**
 * Fee sheet check endpoint: parses input, calls OmniSyn, returns a rendered fragment.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Web;

use Doctrine\DBAL\Exception as DbalException;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Modules\OmniSyn\Auth\ActingUser;
use OpenEMR\Modules\OmniSyn\Auth\ActingUserResolver;
use OpenEMR\Modules\OmniSyn\Client\Dto\Checked;
use OpenEMR\Modules\OmniSyn\Client\Dto\Skipped;
use OpenEMR\Modules\OmniSyn\Client\OmniSynClientInterface;
use OpenEMR\Modules\OmniSyn\Client\SkipReason;
use OpenEMR\Modules\OmniSyn\Demo\DemoScenarioSelector;
use OpenEMR\Modules\OmniSyn\Mapping\ClerkFieldParser;
use OpenEMR\Modules\OmniSyn\Mapping\EncounterGatewayInterface;
use OpenEMR\Modules\OmniSyn\Mapping\EncounterRefFactory;
use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetMapper;
use OpenEMR\Modules\OmniSyn\Mapping\GrossRequirement;
use OpenEMR\Modules\OmniSyn\Mapping\PatientTokenFactory;
use OpenEMR\Modules\OmniSyn\Mapping\SnapshotFactory;
use OpenEMR\Modules\OmniSyn\Outbox\SkippedEventOutbox;
use OpenEMR\Modules\OmniSyn\Panel\EncounterPanelRepositoryInterface;
use OpenEMR\Modules\OmniSyn\Panel\SavedSheet;
use OpenEMR\Modules\OmniSyn\Panel\SavedSheetPanel;
use OpenEMR\Modules\OmniSyn\Panel\StoredPanel;
use OpenEMR\Modules\OmniSyn\Patient\PatientSyncOutcome;
use OpenEMR\Modules\OmniSyn\Patient\PatientSyncService;
use OpenEMR\Modules\OmniSyn\Patient\SetupIssue;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

final readonly class CheckController
{
    public function __construct(
        private RequestGuard $guard,
        private AccessGateInterface $gate,
        private ActingUserResolver $actingUsers,
        private EncounterGatewayInterface $encounters,
        private EncounterRefFactory $encounterRefs,
        private SnapshotFactory $snapshots,
        private FeeSheetMapper $mapper,
        private PatientSyncService $patients,
        private OmniSynClientInterface $client,
        private SkippedEventOutbox $outbox,
        private CheckBudget $budget,
        private ResultPresenter $presenter,
        private ClerkFieldParser $clerkParser,
        private ?DemoScenarioSelector $demoScenarios = null,
        private ?PatientTokenFactory $tokens = null,
        private ?ClockInterface $clock = null,
        private ?EncounterPanelRepositoryInterface $panels = null,
        private ?SavedSheetPanel $savedSheet = null,
        private ?LoggerInterface $logger = null,
        private GrossRequirement $grossRequirement = new GrossRequirement(),
    ) {
    }

    public function handle(Request $request): JsonResponse
    {
        $denied = $this->guard->denyCheck($request);
        if ($denied !== null) {
            return $denied;
        }
        if (!$this->guard->isConfigured()) {
            return $this->json($this->presenter->local(ResultPresenter::STATE_SETUP));
        }
        if ($request->request->getString('action', 'check') === 'init') {
            return new JsonResponse($this->initPayload());
        }

        $user = $this->gate->currentUser();
        $pid = $this->gate->activePid();
        $encounter = $this->gate->activeEncounter();
        $header = $pid > 0 && $encounter > 0 ? $this->encounters->header($pid, $encounter) : null;
        if ($user === null || $header === null) {
            return $this->json($this->presenter->local(ResultPresenter::STATE_SETUP));
        }
        $acting = $this->actingUsers->resolve($user, $header->facilityId);
        if ($acting === null) {
            // No role: no HTTP request and no CHECK_SKIPPED event, because no check was attempted.
            return $this->json($this->presenter->local(ResultPresenter::STATE_UNAVAILABLE));
        }

        $notes = [];
        $gross = $this->grossInput($request, $notes);
        $claimType = $this->optionalString($request, 'omnisyn_claim_type');
        $careSetting = $this->optionalString($request, 'omnisyn_care_setting');
        $clerk = $this->clerkParser->parse(
            $this->postedArray($request, 'omnisyn_extra', $notes),
            $this->postedArray($request, 'omnisyn_lines', $notes),
        );
        $notes = array_merge($notes, $clerk->notes);
        $bill = $request->request->all('bill');
        // Every check, Save or the toolbar button, reads the lines posted from the open form.
        $snapshot = $this->snapshots->fromPost($pid, $encounter, $bill, $claimType, $careSetting, $gross, $clerk->fields);
        if ($snapshot === null) {
            return $this->json($this->presenter->local(ResultPresenter::STATE_SETUP));
        }
        $encounterRef = $this->encounterRefs->forEncounter($pid, $encounter);

        // Mapping is pure. A blank gross where one is needed is the clerk's to fix: no OmniSyn call, no queued event.
        $mapped = $this->mapper->map($snapshot);
        if ($this->grossRequirement->isMissing($mapped->body)) {
            return $this->json($this->presenter->local(ResultPresenter::STATE_NEEDS_GROSS, array_merge($notes, $mapped->notes)));
        }

        $deadline = $this->budget->start();
        $sync = $this->patients->ensure($acting, $pid);
        if (!$sync->isReady()) {
            return $this->json($this->notReady($sync, $acting, $encounterRef, $notes, $deadline));
        }
        if (!$deadline->allowsCall()) {
            return $this->json($this->outOfTime($acting, $encounterRef, $notes, $deadline));
        }

        $notes = array_merge($notes, $mapped->notes);
        $startedAt = $this->clock?->now();
        $outcome = $this->client->validate($acting, $mapped->body);
        if ($outcome instanceof Skipped && $outcome->unknownPatient) {
            // One re-sync and one retry, as the contract allows, while the time budget lasts.
            if (!$deadline->allowsCall()) {
                return $this->json($this->outOfTime($acting, $encounterRef, $notes, $deadline));
            }
            $resync = $this->patients->ensure($acting, $pid, true);
            if (!$resync->isReady()) {
                return $this->json($this->notReady($resync, $acting, $encounterRef, $notes, $deadline));
            }
            if (!$deadline->allowsCall()) {
                return $this->json($this->outOfTime($acting, $encounterRef, $notes, $deadline));
            }
            // Same body, so the client derives the same Idempotency-Key for the retry.
            $outcome = $this->client->validate($acting, $mapped->body);
            if ($outcome instanceof Skipped && $outcome->unknownPatient) {
                // Still unknown after a fresh PUT: OmniSyn and this module disagree on the contract.
                $outcome = new Skipped(SkipReason::SchemaMismatch, $outcome->httpStatus, true);
            }
        }
        if ($outcome instanceof Skipped) {
            $this->outbox->record($acting, $encounterRef, $outcome, $deadline->allowsCall());
        }
        $context = new PanelContext(
            $snapshot->serviceDate,
            $this->tokens?->forPid($pid),
            $snapshot->claimType,
            $startedAt === null ? null : $this->elapsedMs($startedAt),
        );
        if ($outcome instanceof Checked) {
            $this->remember($pid, $encounter, $claimType, $careSetting, $acting);
        }
        return $this->json($this->presenter->present($outcome, $notes, $context));
    }

    /**
     * Remembers the values of a completed check for the encounter. A failed write is logged and changes nothing
     * else: the check result must not be lost because the memory could not be written.
     */
    private function remember(int $pid, int $encounter, ?string $claimType, ?string $careSetting, ActingUser $acting): void
    {
        if ($this->panels === null) {
            return;
        }
        $at = $this->clock?->now();
        if ($at === null) {
            $this->logger?->warning('OmniSyn: a completed check was not remembered because no clock is configured', [
                'pid' => $pid,
                'encounter' => $encounter,
            ]);
            return;
        }
        $panel = StoredPanel::parse($claimType, $careSetting);
        try {
            $this->panels->remember(
                $pid,
                $encounter,
                $panel->claimType,
                $panel->careSetting,
                $acting->userId,
                $at,
            );
        } catch (SqlQueryException | DbalException $e) {
            $this->logger?->warning('OmniSyn: could not remember the claim type and care setting', [
                'pid' => $pid,
                'encounter' => $encounter,
                'exception' => $e,
            ]);
        }
    }

    /**
     * The locked values of a saved sheet; a failed read is logged by SavedSheetPanel and behaves as if nothing was saved.
     */
    private function savedSheetFor(int $pid, int $encounter): ?SavedSheet
    {
        if ($this->savedSheet === null || $pid <= 0 || $encounter <= 0) {
            return null;
        }
        return $this->savedSheet->forEncounter($pid, $encounter);
    }

    /**
     * Milliseconds from the given instant to now, read from the injected clock.
     */
    private function elapsedMs(\DateTimeImmutable $startedAt): ?int
    {
        $now = $this->clock?->now();
        if ($now === null) {
            return null;
        }
        $micros = (int) $now->format('Uu') - (int) $startedAt->format('Uu');
        return $micros < 0 ? null : intdiv($micros, 1000);
    }

    /**
     * @return array{state: string, html: string, check_timeout_ms: int, encounter_key: string}
     */
    private function initPayload(): array
    {
        $pid = $this->gate->activePid();
        $encounter = $this->gate->activeEncounter();
        return [
            'state' => 'init',
            'html' => $this->presenter->toolbar($this->demoScenarios?->forPatient($pid) ?? [], $this->savedSheetFor($pid, $encounter)),
            'check_timeout_ms' => $this->budget->abortMs(),
            'encounter_key' => $pid > 0 && $encounter > 0 ? $this->encounterRefs->forEncounter($pid, $encounter) : '',
        ];
    }

    /**
     * The time budget is spent: no further call is started. The check is reported as not done,
     * and the event is queued for the background retry instead of being sent now.
     *
     * @param list<string> $notes
     */
    private function outOfTime(ActingUser $acting, string $encounterRef, array $notes, CheckDeadline $deadline): PresentedResult
    {
        $skipped = new Skipped(SkipReason::Timeout);
        $this->outbox->record($acting, $encounterRef, $skipped, $deadline->allowsCall());
        return $this->presenter->present($skipped, $notes);
    }

    /**
     * @param list<string> $notes
     */
    private function notReady(PatientSyncOutcome $sync, ActingUser $acting, string $encounterRef, array $notes, CheckDeadline $deadline): PresentedResult
    {
        if ($sync->skipped !== null) {
            $this->outbox->record($acting, $encounterRef, $sync->skipped, $deadline->allowsCall());
            return $this->presenter->present($sync->skipped, $notes);
        }
        $state = match ($sync->issue) {
            SetupIssue::ResidencyNotRecorded, SetupIssue::ResidencyUnmapped => ResultPresenter::STATE_RESIDENCY,
            SetupIssue::ResidencyFieldUnset, SetupIssue::PatientNotFound, SetupIssue::AgeUnavailable, null => ResultPresenter::STATE_SETUP,
        };
        return $this->presenter->local($state, $notes);
    }

    private function json(PresentedResult $result): JsonResponse
    {
        return new JsonResponse($result->toArray());
    }

    /**
     * A posted scalar where an array belongs is treated as not given, with one dropped note.
     *
     * @param list<string> $notes
     * @return array<array-key, mixed>
     */
    private function postedArray(Request $request, string $key, array &$notes): array
    {
        try {
            return $request->request->all($key);
        } catch (BadRequestException) {
            $notes[] = FeeSheetMapper::NOTE_PASSTHROUGH_DROPPED;
            return [];
        }
    }

    private function optionalString(Request $request, string $key): ?string
    {
        $value = trim($request->request->getString($key));
        return $value === '' ? null : $value;
    }

    /**
     * The clerk's gross amount is sent exactly as entered or not at all.
     *
     * @param list<string> $notes
     */
    private function grossInput(Request $request, array &$notes): int|float|null
    {
        $text = trim($request->request->getString('omnisyn_gross_sgd'));
        if ($text === '') {
            return null;
        }
        if (preg_match('/^\d+$/D', $text) === 1) {
            return (int) $text;
        }
        if (preg_match('/^\d+\.\d+$/D', $text) === 1) {
            return (float) $text;
        }
        $notes[] = FeeSheetMapper::NOTE_PASSTHROUGH_DROPPED;
        return null;
    }
}
