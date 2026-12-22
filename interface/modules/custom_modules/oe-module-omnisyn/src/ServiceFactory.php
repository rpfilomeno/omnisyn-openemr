<?php

/**
 * Composition root for the entry scripts: the only place services are constructed.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn;

use GuzzleHttp\Psr7\HttpFactory;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AclExtended;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Core\TemplatePageEvent;
use OpenEMR\Events\Core\TwigEnvironmentEvent;
use OpenEMR\Modules\OmniSyn\Assets\AssetVersioner;
use OpenEMR\Modules\OmniSyn\Auth\AclGroupTitleProvider;
use OpenEMR\Modules\OmniSyn\Auth\ActingUserResolver;
use OpenEMR\Modules\OmniSyn\Auth\ActorRoleLookup;
use OpenEMR\Modules\OmniSyn\Auth\RandomJtiGenerator;
use OpenEMR\Modules\OmniSyn\Auth\RoleResolver;
use OpenEMR\Modules\OmniSyn\Auth\TokenMinter;
use OpenEMR\Modules\OmniSyn\Client\CircuitBreaker;
use OpenEMR\Modules\OmniSyn\Client\DbCircuitStateStore;
use OpenEMR\Modules\OmniSyn\Client\HttpClientFactory;
use OpenEMR\Modules\OmniSyn\Client\IdempotencyKeyFactory;
use OpenEMR\Modules\OmniSyn\Client\OmniSynClient;
use OpenEMR\Modules\OmniSyn\Client\OmniSynClientInterface;
use OpenEMR\Modules\OmniSyn\Client\RequestLogger;
use OpenEMR\Modules\OmniSyn\Client\ResponseDecoder;
use OpenEMR\Modules\OmniSyn\Demo\DemoScenarios;
use OpenEMR\Modules\OmniSyn\Demo\DemoScenarioSelector;
use OpenEMR\Modules\OmniSyn\Demo\QueryUtilsDiagnosisDescriptions;
use OpenEMR\Modules\OmniSyn\Demo\QueryUtilsPubpidReader;
use OpenEMR\Modules\OmniSyn\Login\DemoLoginMode;
use OpenEMR\Modules\OmniSyn\Login\DemoLoginPickerListener;
use OpenEMR\Modules\OmniSyn\Login\DemoLoginTwigPath;
use OpenEMR\Modules\OmniSyn\Login\QueryUtilsDemoLoginUserProvider;
use OpenEMR\Modules\OmniSyn\Mapping\BodyAllowList;
use OpenEMR\Modules\OmniSyn\Mapping\ClerkFieldParser;
use OpenEMR\Modules\OmniSyn\Mapping\EncounterGateway;
use OpenEMR\Modules\OmniSyn\Mapping\EncounterRefFactory;
use OpenEMR\Modules\OmniSyn\Mapping\FacilityTokenFactory;
use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetMapper;
use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetPostParser;
use OpenEMR\Modules\OmniSyn\Mapping\PatientAttributeMapper;
use OpenEMR\Modules\OmniSyn\Mapping\PatientTokenFactory;
use OpenEMR\Modules\OmniSyn\Mapping\QueryUtilsTospBandResolver;
use OpenEMR\Modules\OmniSyn\Mapping\SnapshotFactory;
use OpenEMR\Modules\OmniSyn\Outbox\OutboxRepository;
use OpenEMR\Modules\OmniSyn\Outbox\OutboxRunner;
use OpenEMR\Modules\OmniSyn\Outbox\SkippedEventOutbox;
use OpenEMR\Modules\OmniSyn\Panel\QueryUtilsEncounterPanelRepository;
use OpenEMR\Modules\OmniSyn\Panel\SavedSheetPanel;
use OpenEMR\Modules\OmniSyn\Patient\AgeCalculator;
use OpenEMR\Modules\OmniSyn\Patient\PatientFactsReader;
use OpenEMR\Modules\OmniSyn\Patient\PatientSyncRepository;
use OpenEMR\Modules\OmniSyn\Patient\PatientSyncService;
use OpenEMR\Modules\OmniSyn\Patient\QueryUtilsPatientNameReader;
use OpenEMR\Modules\OmniSyn\Print\EventAuditPrintAuditor;
use OpenEMR\Modules\OmniSyn\Print\QueryUtilsBillingLineReader;
use OpenEMR\Modules\OmniSyn\Print\QueryUtilsFacilityReader;
use OpenEMR\Modules\OmniSyn\Provision\AccessGrantingGroupStore;
use OpenEMR\Modules\OmniSyn\Provision\AclDemoAccessGroupStore;
use OpenEMR\Modules\OmniSyn\Provision\AuthHashPasswordHasher;
use OpenEMR\Modules\OmniSyn\Provision\Catalogue\CatalogueDataset;
use OpenEMR\Modules\OmniSyn\Provision\Catalogue\CodeLists;
use OpenEMR\Modules\OmniSyn\Provision\Catalogue\FeeOverlay;
use OpenEMR\Modules\OmniSyn\Provision\Catalogue\QueryUtilsCatalogueExtras;
use OpenEMR\Modules\OmniSyn\Provision\DemoAccessGrant;
use OpenEMR\Modules\OmniSyn\Provision\DemoOverrideCleaner;
use OpenEMR\Modules\OmniSyn\Provision\DemoResetMode;
use OpenEMR\Modules\OmniSyn\Provision\DemoResetService;
use OpenEMR\Modules\OmniSyn\Provision\DemoRoleMapMerger;
use OpenEMR\Modules\OmniSyn\Provision\DemoSeeder;
use OpenEMR\Modules\OmniSyn\Provision\DemoUserResetter;
use OpenEMR\Modules\OmniSyn\Provision\DemoUserSeeder;
use OpenEMR\Modules\OmniSyn\Provision\EnvReader;
use OpenEMR\Modules\OmniSyn\Provision\EventAuditResetAuditor;
use OpenEMR\Modules\OmniSyn\Provision\ImmediateTransaction;
use OpenEMR\Modules\OmniSyn\Provision\PatientServiceDemoStore;
use OpenEMR\Modules\OmniSyn\Provision\ProcessEnvReader;
use OpenEMR\Modules\OmniSyn\Provision\Provisioner;
use OpenEMR\Modules\OmniSyn\Provision\QueryUtilsCodeStore;
use OpenEMR\Modules\OmniSyn\Provision\QueryUtilsDemoModuleRowStore;
use OpenEMR\Modules\OmniSyn\Provision\QueryUtilsDemoPatientPurger;
use OpenEMR\Modules\OmniSyn\Provision\QueryUtilsDemoUserStore;
use OpenEMR\Modules\OmniSyn\Provision\QueryUtilsFeeOverlayStore;
use OpenEMR\Modules\OmniSyn\Provision\QueryUtilsLayoutStore;
use OpenEMR\Modules\OmniSyn\Provision\QueryUtilsModuleRegistry;
use OpenEMR\Modules\OmniSyn\Provision\QueryUtilsResetLock;
use OpenEMR\Modules\OmniSyn\Provision\QueryUtilsResetTransaction;
use OpenEMR\Modules\OmniSyn\Provision\ResidencyLayoutProvisioner;
use OpenEMR\Modules\OmniSyn\Provision\SettingsApplier;
use OpenEMR\Modules\OmniSyn\Settings\Defaults;
use OpenEMR\Modules\OmniSyn\Settings\OmniSynSettings;
use OpenEMR\Modules\OmniSyn\Settings\QueryUtilsSettingsStore;
use OpenEMR\Modules\OmniSyn\Settings\SettingsRepository;
use OpenEMR\Modules\OmniSyn\Settings\SettingsRules;
use OpenEMR\Modules\OmniSyn\Web\AccessGateInterface;
use OpenEMR\Modules\OmniSyn\Web\CheckBudget;
use OpenEMR\Modules\OmniSyn\Web\CheckController;
use OpenEMR\Modules\OmniSyn\Web\DemoResetController;
use OpenEMR\Modules\OmniSyn\Web\OpenEmrAccessGate;
use OpenEMR\Modules\OmniSyn\Web\OpenEmrAclBackend;
use OpenEMR\Modules\OmniSyn\Web\OpenEmrPatientNameAccess;
use OpenEMR\Modules\OmniSyn\Web\PrintController;
use OpenEMR\Modules\OmniSyn\Web\RequestGuard;
use OpenEMR\Modules\OmniSyn\Web\ResultPresenter;
use OpenEMR\Modules\OmniSyn\Web\SettingsController;
use OpenEMR\Modules\OmniSyn\Web\TasksController;
use OpenEMR\Modules\OmniSyn\Web\TestConnectionController;
use OpenEMR\Services\PatientService;
use Psr\Clock\ClockInterface;
use Psr\Http\Client\ClientInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class ServiceFactory
{
    private ?OmniSynSettings $settings = null;
    private ?SettingsRepository $settingsRepository = null;
    private ?AccessGateInterface $gate = null;
    private ?OmniSynClientInterface $client = null;
    private ?Environment $twig = null;
    private ?CircuitBreaker $breaker = null;

    /**
     * @param ClientInterface|null $httpClient replaced in tests; the default is built from settings
     * @param EnvReader|null $env replaced in tests; the default reads the process environment
     * @param AssetVersioner|null $assets shared with Bootstrap so a request hashes each file once; the default
     *     is built over the module's public directory
     */
    public function __construct(
        private readonly ?ClientInterface $httpClient = null,
        private readonly ClockInterface $clock = new SystemClock(),
        private readonly ?EnvReader $env = null,
        private ?AssetVersioner $assets = null,
    ) {
    }

    private function assetVersioner(): AssetVersioner
    {
        return $this->assets ??= new AssetVersioner(dirname(__DIR__) . '/public', ServiceContainer::getLogger());
    }

    public function settings(): OmniSynSettings
    {
        return $this->settings ??= $this->settingsRepository()->load();
    }

    public function accessGate(): AccessGateInterface
    {
        return $this->gate ??= new OpenEmrAccessGate(SessionWrapperFactory::getInstance()->getActiveSession(), new OpenEmrAclBackend());
    }

    public function checkController(): CheckController
    {
        $settings = $this->settings();
        $gateway = new EncounterGateway();
        $panels = new QueryUtilsEncounterPanelRepository();
        return new CheckController(
            $this->guard(),
            $this->accessGate(),
            $this->actingUsers(),
            $gateway,
            new EncounterRefFactory($settings->salt, $settings->siteId),
            new SnapshotFactory($gateway, new FeeSheetPostParser()),
            $this->mapper(),
            $this->patientSync(),
            $this->client(),
            $this->skippedOutbox(),
            new CheckBudget($this->clock, $settings->timeoutMs),
            $this->presenter(),
            new ClerkFieldParser(),
            $this->demoScenarioSelector(),
            new PatientTokenFactory($settings->salt, $settings->siteId, $settings->patientTokenOverrides),
            $this->clock,
            $panels,
            new SavedSheetPanel(new QueryUtilsBillingLineReader(), $panels, ServiceContainer::getLogger()),
            ServiceContainer::getLogger(),
        );
    }

    /**
     * The patient estimate printout. The facility, patient name and saved fee-sheet lines are read from OpenEMR
     * for the response only; none of them is passed to the OmniSyn client.
     */
    public function printController(): PrintController
    {
        $settings = $this->settings();
        $globals = OEGlobalsBag::getInstance();
        $auditor = new EventAuditPrintAuditor();
        return new PrintController(
            $this->guard(),
            $this->accessGate(),
            $this->actingUsers(),
            new EncounterGateway(),
            new EncounterRefFactory($settings->salt, $settings->siteId),
            $this->client(),
            new PatientTokenFactory($settings->salt, $settings->siteId, $settings->patientTokenOverrides),
            new QueryUtilsPatientNameReader(),
            new QueryUtilsFacilityReader(),
            new QueryUtilsBillingLineReader(),
            $auditor,
            $this->twig(),
            $this->clock,
            $this->assetVersioner()->versionedUrl(
                $globals->getWebRoot() . '/interface/modules/custom_modules/' . Bootstrap::MODULE_DIRECTORY
                    . '/public/css/omnisyn-print.css',
                'css/omnisyn-print.css',
                $globals->getString('v_js_includes'),
            ),
            new OpenEmrPatientNameAccess(),
            $auditor,
        );
    }

    /**
     * Offers the fee sheet demo scenarios on a demo stack only (the seed flag), for the synthetic patients only.
     */
    public function demoScenarioSelector(): DemoScenarioSelector
    {
        return new DemoScenarioSelector(
            DemoResetMode::fromEnv($this->envReader()),
            DemoScenarios::fromFile(dirname(__DIR__) . '/data/demo_scenarios.json', ServiceContainer::getLogger()),
            new QueryUtilsPubpidReader(),
            new QueryUtilsCodeStore(),
            new QueryUtilsDiagnosisDescriptions(ServiceContainer::getLogger()),
        );
    }

    public function tasksController(): TasksController
    {
        $settings = $this->settings();
        return new TasksController(
            $this->guard(),
            $this->accessGate(),
            $this->actingUsers(),
            new EncounterGateway(),
            new EncounterRefFactory($settings->salt, $settings->siteId),
            $this->client(),
            $this->presenter(),
        );
    }

    public function settingsController(): SettingsController
    {
        return new SettingsController(
            $this->accessGate(),
            $this->settingsRepository(),
            new OutboxRepository($this->clock),
            $this->twig(),
            static fn(): array => array_values(array_filter(AclExtended::aclGetGroupTitleList(), is_string(...))),
            // The page script URL has a single v slot: the content hash fills it, the build counter is the fallback.
            $this->assetVersioner()->hashFor('js/omnisyn-settings.js')
                ?? OEGlobalsBag::getInstance()->getString('v_js_includes'),
            StartupStatus::failed(),
            DemoResetMode::fromEnv($this->envReader()),
        );
    }

    /**
     * The "Reset demo" endpoint. The demo flag is read from the environment here and passed in as a typed value.
     */
    public function demoResetController(): DemoResetController
    {
        return new DemoResetController(
            $this->accessGate(),
            $this->demoResetService(),
            DemoResetMode::fromEnv($this->envReader()),
            $this->twig(),
            ServiceContainer::getLogger(),
            StartupStatus::failed(),
        );
    }

    public function demoResetService(): DemoResetService
    {
        $env = $this->envReader();
        $settings = $this->settings();
        $repository = $this->settingsRepository();
        $rules = new SettingsRules();
        $knownGroups = static fn(): array => array_values(array_filter(AclExtended::aclGetGroupTitleList(), is_string(...)));
        $patients = new PatientServiceDemoStore(static fn(): PatientService => new PatientService());
        $codes = new QueryUtilsCodeStore();
        $purger = new QueryUtilsDemoPatientPurger();
        $userStore = new QueryUtilsDemoUserStore();
        $logger = ServiceContainer::getLogger();
        return new DemoResetService(
            new QueryUtilsResetLock(),
            new QueryUtilsResetTransaction(),
            $purger,
            new QueryUtilsDemoModuleRowStore(),
            new DemoOverrideCleaner($repository, $purger),
            // The reset already holds its one transaction, so the code lists run inside it.
            new DemoSeeder($codes, $patients, $repository, $rules, $this->clock, $this->codeLists(), new ImmediateTransaction(), new QueryUtilsFeeOverlayStore(), $this->feeOverlay()),
            $patients,
            $codes,
            new EncounterRefFactory($settings->salt, $settings->siteId),
            new DemoUserResetter($userStore, new AccessGrantingGroupStore($userStore, new AclDemoAccessGroupStore()), new AuthHashPasswordHasher(), $env, $knownGroups),
            new DemoRoleMapMerger($env, new QueryUtilsSettingsStore(), $repository, $knownGroups),
            new EventAuditResetAuditor(),
            $logger,
            $settings->residencyFieldId,
        );
    }

    /**
     * One-time setup from the environment, for the provisioning script and the Module Manager enable action.
     * The only place the environment reader is wired in; nothing that serves a request uses it.
     */
    public function provisioner(): Provisioner
    {
        $env = $this->envReader();
        $store = new QueryUtilsSettingsStore();
        $repository = $this->settingsRepository();
        $rules = new SettingsRules();
        $knownGroups = static fn(): array => array_values(array_filter(AclExtended::aclGetGroupTitleList(), is_string(...)));
        $userStore = new QueryUtilsDemoUserStore();
        $accessGroup = new AclDemoAccessGroupStore();
        $codes = new QueryUtilsCodeStore();
        return new Provisioner(
            $env,
            new QueryUtilsModuleRegistry(Bootstrap::MODULE_DIRECTORY, dirname(__DIR__), new BackgroundServiceSwitch()),
            $store,
            $repository,
            new SettingsApplier(
                $env,
                $store,
                $repository,
                $rules,
                $knownGroups,
            ),
            new ResidencyLayoutProvisioner(new QueryUtilsLayoutStore(), $rules),
            new DemoSeeder(
                $codes,
                new PatientServiceDemoStore(static fn(): PatientService => new PatientService()),
                $repository,
                $rules,
                $this->clock,
                $this->codeLists(),
                new QueryUtilsResetTransaction(),
                new QueryUtilsFeeOverlayStore(),
                $this->feeOverlay(),
            ),
            new DemoRoleMapMerger($env, $store, $repository, $knownGroups),
            new DemoUserSeeder(
                $env,
                new AccessGrantingGroupStore($userStore, $accessGroup),
                new AuthHashPasswordHasher(),
                $knownGroups,
            ),
            ServiceContainer::getLogger(),
            new DemoAccessGrant($env, $accessGroup, $userStore, $userStore),
        );
    }

    /**
     * Registers the login page demo picker, only when the environment asks for it. With the picker off nothing is
     * registered, so the login page is untouched. The environment is read here and nowhere on the settings path.
     */
    public function demoLoginPicker(EventDispatcherInterface $dispatcher): DemoLoginMode
    {
        $env = $this->envReader();
        $mode = DemoLoginMode::fromEnv($env);
        if ($mode === DemoLoginMode::Off) {
            return $mode;
        }
        $listener = new DemoLoginPickerListener(
            $mode,
            new QueryUtilsDemoLoginUserProvider(ServiceContainer::getLogger()),
            $env,
            fn(): string => $this->assetVersioner()->versionedUrl(
                OEGlobalsBag::getInstance()->getWebRoot()
                    . '/interface/modules/custom_modules/' . Bootstrap::MODULE_DIRECTORY . '/public/js/omnisyn-demo-login.js',
                'js/omnisyn-demo-login.js',
                OEGlobalsBag::getInstance()->getString('v_js_includes'),
            ),
        );
        $dispatcher->addListener(TemplatePageEvent::RENDER_EVENT, $listener->onTemplatePage(...));
        $dispatcher->addListener(
            TwigEnvironmentEvent::EVENT_CREATED,
            (new DemoLoginTwigPath(dirname(__DIR__) . '/templates'))->onTwigEnvironment(...),
        );
        return $mode;
    }

    public function testConnectionController(): TestConnectionController
    {
        return new TestConnectionController(
            $this->guard(),
            $this->accessGate(),
            $this->actingUsers(),
            $this->client(),
            $this->twig(),
        );
    }

    public function outboxRunner(): OutboxRunner
    {
        return new OutboxRunner(
            $this->settings()->enabled,
            new OutboxRepository($this->clock),
            $this->skippedOutbox(),
            $this->clock,
            Defaults::OUTBOX_BATCH,
        );
    }

    public function presenter(): ResultPresenter
    {
        return new ResultPresenter($this->twig());
    }

    private function envReader(): EnvReader
    {
        return $this->env ?? new ProcessEnvReader();
    }

    private function guard(): RequestGuard
    {
        return new RequestGuard($this->settings()->enabled, $this->settings()->hasCredentials(), $this->accessGate());
    }

    private function actingUsers(): ActingUserResolver
    {
        $settings = $this->settings();
        return new ActingUserResolver(
            new RoleResolver(new AclGroupTitleProvider()),
            new FacilityTokenFactory($settings->salt, $settings->siteId),
            $settings->roleMap,
        );
    }

    private function mapper(): FeeSheetMapper
    {
        $settings = $this->settings();
        return new FeeSheetMapper(
            new PatientTokenFactory($settings->salt, $settings->siteId, $settings->patientTokenOverrides),
            new EncounterRefFactory($settings->salt, $settings->siteId),
            new FacilityTokenFactory($settings->salt, $settings->siteId),
            new BodyAllowList(),
            $settings->tospCodeTypes,
            new QueryUtilsTospBandResolver(ServiceContainer::getLogger(), dirname(__DIR__) . '/data/catalogue/manifest.json'),
        );
    }

    /**
     * The fees the demo seed fills for the seeded TOSP codes.
     */
    private function feeOverlay(): FeeOverlay
    {
        return new FeeOverlay(dirname(__DIR__) . '/data/catalogue');
    }

    /**
     * The code lists the demo seed adds, read from the data files shipped with the module.
     */
    private function codeLists(): CodeLists
    {
        return new CodeLists(new CatalogueDataset(dirname(__DIR__) . '/data/catalogue'), new QueryUtilsCatalogueExtras());
    }

    private function patientSync(): PatientSyncService
    {
        $settings = $this->settings();
        return new PatientSyncService(
            new PatientFactsReader(),
            new PatientAttributeMapper(new AgeCalculator($this->clock), new BodyAllowList(), $settings->residencyFieldId, $settings->residencyMap),
            new PatientTokenFactory($settings->salt, $settings->siteId, $settings->patientTokenOverrides),
            new PatientSyncRepository(),
            $this->client(),
            new IdempotencyKeyFactory(),
            $settings->residencyFieldId,
        );
    }

    private function skippedOutbox(): SkippedEventOutbox
    {
        return new SkippedEventOutbox(
            new OutboxRepository($this->clock),
            $this->client(),
            new IdempotencyKeyFactory(),
            $this->clock,
            $this->settings()->backoffCapSeconds,
            new ActorRoleLookup(new RoleResolver(new AclGroupTitleProvider()), $this->settings()->roleMap),
        );
    }

    private function client(): OmniSynClientInterface
    {
        if ($this->client !== null) {
            return $this->client;
        }
        $settings = $this->settings();
        $factory = new HttpFactory();
        $this->client = new OmniSynClient(
            $this->httpClient ?? (new HttpClientFactory())->create($settings),
            $factory,
            $factory,
            new TokenMinter($this->clock, new RandomJtiGenerator()),
            $this->breaker(),
            new IdempotencyKeyFactory(),
            new RequestLogger(ServiceContainer::getLogger()),
            new ResponseDecoder(),
            new BodyAllowList(),
            $this->clock,
            $settings,
        );
        return $this->client;
    }

    private function breaker(): CircuitBreaker
    {
        $settings = $this->settings();
        return $this->breaker ??= new CircuitBreaker(
            new DbCircuitStateStore(),
            $this->clock,
            $settings->circuitFailureThreshold,
            $settings->circuitCooldownSeconds,
        );
    }

    private function settingsRepository(): SettingsRepository
    {
        return $this->settingsRepository ??= new SettingsRepository(
            ServiceContainer::getCrypto(),
            $this->siteId(),
            new QueryUtilsSettingsStore(),
            ServiceContainer::getLogger(),
        );
    }

    private function siteId(): string
    {
        // The site directory name is the site id, in web requests and in background runs alike.
        $dir = OEGlobalsBag::getInstance()->get('OE_SITE_DIR');
        $site = is_string($dir) ? basename($dir) : '';
        return $site !== '' ? $site : Defaults::SITE_ID;
    }

    private function twig(): Environment
    {
        if ($this->twig !== null) {
            return $this->twig;
        }
        $twig = ServiceContainer::getTwig();
        $loader = $twig->getLoader();
        if ($loader instanceof FilesystemLoader) {
            $loader->addPath(dirname(__DIR__) . '/templates');
        }
        return $this->twig = $twig;
    }
}
