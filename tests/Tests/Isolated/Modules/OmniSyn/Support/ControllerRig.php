<?php

/**
 * Wires the real OmniSyn web controllers on fakes: scripted HTTP, fake ACL gate, in-memory outbox and sync state.
 * Nothing here touches a database or a session.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use GuzzleHttp\Psr7\Response as PsrResponse;
use OpenEMR\Modules\OmniSyn\Auth\ActingUserResolver;
use OpenEMR\Modules\OmniSyn\Auth\ActorRoleLookupInterface;
use OpenEMR\Modules\OmniSyn\Auth\RoleResolver;
use OpenEMR\Modules\OmniSyn\Client\IdempotencyKeyFactory;
use OpenEMR\Modules\OmniSyn\Client\OmniSynClientInterface;
use OpenEMR\Modules\OmniSyn\Demo\DemoScenarioSelector;
use OpenEMR\Modules\OmniSyn\Mapping\BodyAllowList;
use OpenEMR\Modules\OmniSyn\Mapping\ClerkFieldParser;
use OpenEMR\Modules\OmniSyn\Mapping\EncounterHeader;
use OpenEMR\Modules\OmniSyn\Mapping\EncounterRefFactory;
use OpenEMR\Modules\OmniSyn\Mapping\FacilityTokenFactory;
use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetMapper;
use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetPostParser;
use OpenEMR\Modules\OmniSyn\Mapping\PatientAttributeMapper;
use OpenEMR\Modules\OmniSyn\Mapping\PatientTokenFactory;
use OpenEMR\Modules\OmniSyn\Mapping\SnapshotFactory;
use OpenEMR\Modules\OmniSyn\Outbox\OutboxRunner;
use OpenEMR\Modules\OmniSyn\Outbox\SkippedEventOutbox;
use OpenEMR\Modules\OmniSyn\Patient\AgeCalculator;
use OpenEMR\Modules\OmniSyn\Patient\PatientFacts;
use OpenEMR\Modules\OmniSyn\Patient\PatientSyncService;
use OpenEMR\Modules\OmniSyn\Web\CheckBudget;
use OpenEMR\Modules\OmniSyn\Web\CheckController;
use OpenEMR\Modules\OmniSyn\Web\RequestGuard;
use OpenEMR\Modules\OmniSyn\Web\ResultPresenter;
use OpenEMR\Modules\OmniSyn\Web\TasksController;
use OpenEMR\Modules\OmniSyn\Web\TestConnectionController;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

final readonly class ControllerRig
{
    public const PID = 5;
    public const ENCOUNTER = 7;
    public const FACILITY = 3;
    public const CSRF = 'csrf-ok';
    public const CLAIM_REF = 'CLM-DEMO-0001';
    public const GROSS = '100';

    public Harness $h;
    public FakeAccessGate $gate;
    public FakeGroupTitles $groups;
    public FakeEncounterGateway $encounters;
    public FakePatientFactsReader $facts;
    public InMemoryOutboxRepository $outboxRepo;
    public EncounterRefFactory $refs;
    public PatientTokenFactory $tokens;
    public IdempotencyKeyFactory $keys;
    public Environment $twig;
    public OmniSynClientInterface $client;
    public ResultPresenter $presenter;
    public ActingUserResolver $actingUsers;
    public RequestGuard $guard;
    public SkippedEventOutbox $outbox;
    public CheckBudget $budget;
    public OutboxRunner $runner;
    private SnapshotFactory $snapshots;
    private FeeSheetMapper $mapper;
    private PatientSyncService $patients;

    public function __construct(TestCase $case, bool $enabled = true, bool $configured = true, ?ActorRoleLookupInterface $actors = null, int $callTimeoutMs = 3000)
    {
        $this->h = new Harness($case);
        $this->gate = new FakeAccessGate();
        $this->groups = new FakeGroupTitles([
            'clinic_user' => ['Clerks'],
            'admin' => ['Administrators'],
            'mapped_admin' => ['Administrators', 'Clerks'],
            'doctor_user' => ['Physicians'],
            'nobody' => ['Receptionists'],
        ]);
        $this->encounters = (new FakeEncounterGateway())->add(self::PID, self::ENCOUNTER, new EncounterHeader('2026-11-27', self::FACILITY));
        $this->facts = new FakePatientFactsReader(new PatientFacts('1970-01-01', 'Singaporean'));
        $this->outboxRepo = new InMemoryOutboxRepository();
        $this->refs = new EncounterRefFactory(Wire::FAKE_SALT, 'default');
        $this->tokens = new PatientTokenFactory(Wire::FAKE_SALT, 'default');
        $this->keys = new IdempotencyKeyFactory();
        $this->twig = TwigFactory::create();
        $this->client = $this->h->clientInstance();
        $this->presenter = new ResultPresenter($this->twig);
        $this->actingUsers = new ActingUserResolver(
            new RoleResolver($this->groups),
            new FacilityTokenFactory(Wire::FAKE_SALT, 'default'),
            ['Clerks' => 'CLINIC_CLERK', 'Physicians' => 'CLINIC_DOCTOR'],
        );
        $this->guard = new RequestGuard($enabled, $configured, $this->gate);
        $this->outbox = new SkippedEventOutbox($this->outboxRepo, $this->client, $this->keys, $this->h->clock, 900, $actors);
        $this->budget = new CheckBudget($this->h->clock, $callTimeoutMs);
        $this->runner = new OutboxRunner(true, $this->outboxRepo, $this->outbox, $this->h->clock, 20);
        $this->snapshots = new SnapshotFactory($this->encounters, new FeeSheetPostParser());
        $this->mapper = new FeeSheetMapper(
            $this->tokens,
            $this->refs,
            new FacilityTokenFactory(Wire::FAKE_SALT, 'default'),
            new BodyAllowList(),
            ['TOSP'],
        );
        $this->patients = new PatientSyncService(
            $this->facts,
            new PatientAttributeMapper(new AgeCalculator($this->h->clock), new BodyAllowList(), 'residency', ['Singaporean' => 'SC']),
            $this->tokens,
            new InMemoryPatientSyncRepository(),
            $this->client,
            $this->keys,
            'residency',
        );
    }

    public function check(?DemoScenarioSelector $demoScenarios = null): CheckController
    {
        return new CheckController(
            $this->guard,
            $this->gate,
            $this->actingUsers,
            $this->encounters,
            $this->refs,
            $this->snapshots,
            $this->mapper,
            $this->patients,
            $this->client,
            $this->outbox,
            $this->budget,
            $this->presenter,
            new ClerkFieldParser(),
            $demoScenarios,
        );
    }

    public function tasks(): TasksController
    {
        return new TasksController($this->guard, $this->gate, $this->actingUsers, $this->encounters, $this->refs, $this->client, $this->presenter);
    }

    public function testConnection(): TestConnectionController
    {
        return new TestConnectionController($this->guard, $this->gate, $this->actingUsers, $this->client, $this->twig);
    }

    public function handle(string $endpoint, Request $request): Response
    {
        return match ($endpoint) {
            'check' => $this->check()->handle($request),
            'tasks' => $this->tasks()->handle($request),
            'test_connection' => $this->testConnection()->handle($request),
            default => throw new \InvalidArgumentException('Unknown endpoint ' . $endpoint),
        };
    }

    /**
     * Fields that make a request for the endpoint valid apart from the guard.
     *
     * @return array<string, string>
     */
    public static function validFields(string $endpoint): array
    {
        return match ($endpoint) {
            'check' => ['source' => 'saved'],
            'tasks' => ['claim_ref' => self::CLAIM_REF],
            default => [],
        };
    }

    /**
     * Takes away the permission the endpoint needs.
     */
    public function revokeAcl(string $endpoint): void
    {
        if ($endpoint === 'test_connection') {
            $this->gate->mayManage = false;
            return;
        }
        $this->gate->mayCheck = false;
    }

    /**
     * A check request as the toolbar posts it: with a gross amount, which every claim type except ONCOLOGY and scheme CDL
     * needs before the module calls OmniSyn. A gross in `$fields` wins.
     *
     * @param array<string, mixed> $fields
     */
    public function checkPost(array $fields = [], bool $csrf = true): Request
    {
        return $this->post($fields + ['omnisyn_gross_sgd' => self::GROSS], $csrf);
    }

    /**
     * @param array<string, mixed> $fields
     */
    public function post(array $fields = [], bool $csrf = true): Request
    {
        return Request::create('/module.php', 'POST', $fields + ($csrf ? ['csrf_token_form' => self::CSRF] : []));
    }

    /**
     * @param array<string, mixed> $query
     */
    public function get(array $query = []): Request
    {
        return Request::create('/module.php', 'GET', $query + ['csrf_token_form' => self::CSRF]);
    }

    public function encounterRef(): string
    {
        return $this->refs->forEncounter(self::PID, self::ENCOUNTER);
    }

    public function putOk(): PsrResponse
    {
        return FakeHttpClient::json(200, ['patient_token' => $this->tokens->forPid(self::PID), 'created' => true]);
    }

    public static function eventOk(): PsrResponse
    {
        return FakeHttpClient::json(201, ['recorded' => true, 'event_id' => 'evt-1']);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    public function claim(string $status, array $overrides = []): array
    {
        return Fixtures::claim($status, $overrides + ['encounter_ref' => $this->encounterRef()]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function decode(Response $response): array
    {
        $content = $response->getContent();
        if (!is_string($content)) {
            throw new \UnexpectedValueException('Response has no content');
        }
        $data = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new \UnexpectedValueException('Response is not a JSON object');
        }
        $typed = [];
        foreach ($data as $key => $value) {
            $typed[(string) $key] = $value;
        }
        return $typed;
    }

    /**
     * Every request recorded so far as "METHOD path".
     *
     * @return list<string>
     */
    public function sent(): array
    {
        return array_map(static fn (RecordedRequest $r): string => $r->method . ' ' . $r->path, $this->h->http->requests());
    }
}
