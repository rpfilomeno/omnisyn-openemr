<?php

/**
 * One-time setup from the environment: register and enable the module, store settings, add the residency field,
 * and optionally seed demo data. Every step is safe to repeat and never overwrites a value an admin set.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

use Doctrine\DBAL\Exception as DbalException;
use OpenEMR\Common\Crypto\CryptoGenException;
use OpenEMR\Modules\OmniSyn\Settings\SettingsRepositoryInterface;
use OpenEMR\Modules\OmniSyn\Settings\SettingsStore;
use Psr\Log\LoggerInterface;

final readonly class Provisioner
{
    /** Settings row written once the module was enabled by provisioning; its presence means an admin owns the flag. */
    public const MARKER_KEY = 'provisioned';

    public function __construct(
        private EnvReader $env,
        private ModuleRegistry $registry,
        private SettingsStore $store,
        private SettingsRepositoryInterface $repository,
        private SettingsApplier $settings,
        private ResidencyLayoutProvisioner $layout,
        private DemoSeeder $demo,
        private DemoRoleMapMerger $demoRoleMap,
        private DemoUserSeeder $demoUsers,
        private LoggerInterface $logger,
        private ?DemoAccessGrant $access = null,
    ) {
    }

    /**
     * Steps 1, 2, 3, 5 and 6. With no provisioning variable set nothing is touched.
     */
    public function run(): ProvisionReport
    {
        if (!$this->env->anySet()) {
            return $this->finish($this->noEnvironment());
        }
        $report = $this->attempt(new ProvisionReport(), Step::Module, 'module', $this->module(...));
        $report = $this->settingsAndLayout($report);
        $seed = $this->env->get(EnvVar::SEED_DEMO);
        if ($seed !== null && trim($seed) === '1') {
            $report = $this->attempt($report, Step::Demo, 'demo', fn(): ProvisionReport => $this->demo->seed($this->repository->load()->residencyFieldId));
            // The role map first, so the environment's own map (step 2) has already won; then the users.
            $report = $this->attempt($report, Step::DemoUsers, 'role_map', $this->demoRoleMap->merge(...));
            if ($this->access !== null) {
                $report = $this->attempt($report, Step::DemoUsers, 'access_group', $this->access->ensureGroup(...));
            }
            $report = $this->attempt($report, Step::DemoUsers, 'users', $this->demoUsers->seed(...));
            if ($this->access !== null) {
                $report = $this->attempt($report, Step::DemoUsers, 'access_members', $this->access->repairMembers(...));
            }
        }
        return $this->finish($report);
    }

    /**
     * Steps 2 and 3 only, for the Module Manager enable action. It never touches the module's own registration.
     */
    public function runSettings(): ProvisionReport
    {
        if (!$this->env->anySet()) {
            return $this->finish($this->noEnvironment());
        }
        return $this->finish($this->settingsAndLayout(new ProvisionReport()));
    }

    private function noEnvironment(): ProvisionReport
    {
        return (new ProvisionReport())->with(Step::Module, 'environment', Outcome::Skipped);
    }

    /**
     * Registers, installs the tables, and enables only on the first run. After that an admin may have disabled the
     * module on purpose, so it is never enabled again.
     */
    private function module(): ProvisionReport
    {
        $report = new ProvisionReport();
        if ($this->registry->isRegistered()) {
            $report = $report->with(Step::Module, 'registration', Outcome::AlreadyPresent);
        } else {
            $this->registry->register();
            $report = $report->with(Step::Module, 'registration', Outcome::Applied);
        }

        $tablesWereInstalled = $this->registry->tablesInstalled();
        $this->registry->runTableSql();
        $report = $report->with(Step::Module, 'tables', $tablesWereInstalled ? Outcome::AlreadyPresent : Outcome::Applied);

        if ($this->store->exists(self::MARKER_KEY)) {
            return $report->with(Step::Module, 'enable', Outcome::AlreadyPresent);
        }
        $this->registry->activate();
        $this->registry->switchOutboxService(true);
        $this->store->insertIfAbsent(self::MARKER_KEY, '1', false);
        return $report->with(Step::Module, 'enable', Outcome::Applied);
    }

    private function settingsAndLayout(ProvisionReport $report): ProvisionReport
    {
        $report = $this->attempt($report, Step::Settings, 'settings', function (): ProvisionReport {
            // Loading first creates the salt row exactly as a normal start does.
            $this->repository->load();
            return $this->settings->apply();
        });
        return $this->attempt($report, Step::Layout, 'layout', fn(): ProvisionReport => $this->layout->apply(
            $this->settings->effectiveResidencyField(),
            $this->repository->load()->residencyFieldId,
        ));
    }

    /**
     * Runs one step. A database (ADODB layer: SqlQueryException; DBAL), crypto (CryptoGenException), randomness or
     * runtime (for example UuidRegistry) failure is recorded against the step by exception class name
     * only (an exception can carry the key in its trace), and the next step still runs. An \Error propagates.
     *
     * @param \Closure(): ProvisionReport $work
     */
    private function attempt(ProvisionReport $report, Step $step, string $name, \Closure $work): ProvisionReport
    {
        try {
            return $report->merge($work());
        } catch (CryptoGenException | DbalException | \RuntimeException | \Random\RandomException $e) {
            return $report->withFailure($step, $name, $e::class);
        }
    }

    /**
     * Exactly one log record per run, with item names only: never a value, never an exception object.
     */
    private function finish(ProvisionReport $report): ProvisionReport
    {
        $causes = [];
        foreach ($report->entries() as $entry) {
            if ($entry->cause !== null) {
                $causes[$entry->label()] = $entry->cause;
            }
        }
        $context = [
            'applied' => $report->labels(Outcome::Applied),
            'present' => $report->labels(Outcome::AlreadyPresent),
            'skipped' => $report->labels(Outcome::Skipped),
            'failed' => $report->labels(Outcome::Failed),
            'failure_classes' => $causes,
        ];
        if ($report->hasFailed()) {
            $this->logger->warning('OmniSyn provisioning finished', $context);
        } else {
            $this->logger->info('OmniSyn provisioning finished', $context);
        }
        return $report;
    }
}
