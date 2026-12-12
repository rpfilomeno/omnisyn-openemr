<?php

/**
 * Provisioning step 1 against the real database: register, install the tables, enable once, never re-enable.
 *
 * Covers plan acceptance criteria 1 to 5.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\OmniSyn;

require_once dirname(__DIR__, 5) . '/interface/modules/custom_modules/oe-module-omnisyn/ModuleManagerListener.php';

use ModuleManagerListener;
use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

#[Group('omnisyn')]
#[Group('omnisyn-db')]
#[Group('omnisyn-acceptance')]
final class ProvisionRegistrationTest extends ProvisionDbTestCase
{
    private const TABLES_TOUCHED = ['modules', 'module_acl_sections', 'background_services', 'omnisyn_settings'];

    private function freshInstall(): void
    {
        $this->uninstallModule();
        $this->setEnv(self::trio());
    }

    #[Test]
    public function aFreshInstallIsRegisteredInstalledAndEnabled(): void
    {
        $this->freshInstall();
        $this->assertNull(self::moduleRow(), 'precondition: no modules row');

        self::provisioner()->run();

        $rows = self::fetchRows('SELECT * FROM modules WHERE mod_directory = ?', [self::MODULE]);
        $this->assertCount(1, $rows, 'exactly one modules row');
        $row = $rows[0];
        $this->assertSame(0, self::asInt($row['type']), 'custom module type');
        $this->assertSame(1, self::asInt($row['mod_active']));
        $this->assertSame(1, self::asInt($row['sql_run']));
        $this->assertSame(self::moduleDatabaseVersion(), self::asString($row['sql_version']));
        $this->assertSame('OmniSyn SG pre-treatment billing check', $row['mod_name'], 'name comes from info.txt');

        $sections = self::fetchRows('SELECT * FROM module_acl_sections WHERE module_id = ?', [self::asInt($row['mod_id'])]);
        $this->assertCount(1, $sections, 'one module_acl_sections row');

        foreach (self::TABLES as $table) {
            $this->assertTrue(QueryUtils::existsTable($table), $table . ' exists');
        }
        $this->assertSame(1, self::serviceCount(), 'the background service row exists once');
        $this->assertSame(1, self::backgroundActive(), 'the background service is active');
        $this->assertNotNull(self::setting('provisioned'), 'the provisioned marker is written');
    }

    #[Test]
    public function aSecondRunChangesNoRowInTheRegistrationTables(): void
    {
        $this->freshInstall();
        $provisioner = self::provisioner();
        $provisioner->run();
        $before = self::dump(self::TABLES_TOUCHED);

        self::provisioner()->run();

        $this->assertSame($before, self::dump(self::TABLES_TOUCHED));
    }

    #[Test]
    public function aModuleDisabledByAnAdminStaysDisabled(): void
    {
        $this->freshInstall();
        self::provisioner()->run();
        $row = self::moduleRow();
        $this->assertNotNull($row);
        QueryUtils::sqlStatementThrowException('UPDATE modules SET mod_active = 0 WHERE mod_directory = ?', [self::MODULE]);
        QueryUtils::sqlStatementThrowException('UPDATE background_services SET active = 0 WHERE name = ?', [self::SERVICE_NAME]);
        $this->assertNotNull(self::setting('provisioned'), 'precondition: marker present');

        self::provisioner()->run();

        $after = self::moduleRow();
        $this->assertNotNull($after);
        $this->assertSame(0, self::asInt($after['mod_active']), 'not re-enabled');
        $this->assertSame(0, self::backgroundActive(), 'background service left as it was');
    }

    #[Test]
    public function aBackgroundServiceTheAdminLeftOnIsLeftOn(): void
    {
        $this->freshInstall();
        self::provisioner()->run();
        QueryUtils::sqlStatementThrowException('UPDATE modules SET mod_active = 0 WHERE mod_directory = ?', [self::MODULE]);

        self::provisioner()->run();

        $this->assertSame(1, self::backgroundActive(), 'as it was');
        $module = self::moduleRow();
        $this->assertNotNull($module);
        $this->assertSame(0, self::asInt($module['mod_active']));
    }

    #[Test]
    public function anInterruptedFirstRunWithoutTheMarkerIsCompleted(): void
    {
        $this->freshInstall();
        self::provisioner()->run();
        QueryUtils::sqlStatementThrowException('UPDATE modules SET mod_active = 0 WHERE mod_directory = ?', [self::MODULE]);
        QueryUtils::sqlStatementThrowException('UPDATE background_services SET active = 0 WHERE name = ?', [self::SERVICE_NAME]);
        QueryUtils::sqlStatementThrowException("DELETE FROM omnisyn_settings WHERE setting_key = 'provisioned'");

        self::provisioner()->run();

        $module = self::moduleRow();
        $this->assertNotNull($module);
        $this->assertSame(1, self::asInt($module['mod_active']), 'enable completed');
        $this->assertSame(1, self::backgroundActive());
        $this->assertNotNull(self::setting('provisioned'), 'marker written last');
        $this->assertCount(1, self::fetchRows('SELECT mod_id FROM modules WHERE mod_directory = ?', [self::MODULE]), 'still one row');
    }

    #[Test]
    public function aRegisteredButDisabledModuleWithoutMarkerIsEnabledNotRegisteredTwice(): void
    {
        $this->freshInstall();
        self::provisioner()->run();
        $sectionsBefore = self::countRows('module_acl_sections');
        QueryUtils::sqlStatementThrowException('UPDATE modules SET mod_active = 0 WHERE mod_directory = ?', [self::MODULE]);
        QueryUtils::sqlStatementThrowException("DELETE FROM omnisyn_settings WHERE setting_key = 'provisioned'");

        self::provisioner()->run();

        $this->assertSame($sectionsBefore, self::countRows('module_acl_sections'), 'no second ACL section');
    }

    // ---- interrupted registration ---------------------------------------------------------------------------

    /**
     * The modules row exists and is disabled, but the registration stopped before the ACL section was written.
     */
    private function interruptedRegistration(): int
    {
        $this->freshInstall();
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO modules (mod_name, mod_directory, mod_active, mod_ui_name, mod_relative_link, directory, date, sql_run, type, sql_version, acl_version) '
            . "VALUES (?, ?, 0, ?, '', '', NOW(), 0, 0, '', '')",
            ['OmniSyn SG pre-treatment billing check', self::MODULE, 'Oe-module-omnisyn']
        );
        $row = self::moduleRow();
        $this->assertNotNull($row);
        $this->assertSame([], self::fetchRows('SELECT * FROM module_acl_sections WHERE module_id = ?', [self::asInt($row['mod_id'])]), 'precondition: no ACL section');
        return self::asInt($row['mod_id']);
    }

    #[Test]
    public function aModulesRowWithoutAnAclSectionGetsExactlyOneAndIsEnabled(): void
    {
        $modId = $this->interruptedRegistration();

        self::provisioner()->run();

        $sections = self::fetchRows('SELECT * FROM module_acl_sections WHERE module_id = ?', [$modId]);
        $this->assertCount(1, $sections, 'exactly one ACL section for the module');
        $this->assertCount(1, self::fetchRows('SELECT mod_id FROM modules WHERE mod_directory = ?', [self::MODULE]), 'no second modules row');
        $module = self::moduleRow();
        $this->assertNotNull($module);
        $this->assertSame($modId, self::asInt($module['mod_id']), 'the existing row is kept');
        $this->assertSame(1, self::asInt($module['mod_active']));
        $this->assertSame(1, self::backgroundActive());
        $this->assertNotNull(self::setting('provisioned'), 'marker written');
    }

    #[Test]
    public function aSecondRunAfterTheRepairChangesNothing(): void
    {
        $this->interruptedRegistration();
        self::provisioner()->run();
        $before = self::dump(self::TABLES_TOUCHED);

        self::provisioner()->run();

        $this->assertSame($before, self::dump(self::TABLES_TOUCHED));
    }

    #[Test]
    public function whenBothRowsExistNoNewAclSectionIsWritten(): void
    {
        $modId = $this->interruptedRegistration();
        self::provisioner()->run();
        $sectionsBefore = self::fetchRows('SELECT * FROM module_acl_sections WHERE module_id = ?', [$modId]);
        $this->assertCount(1, $sectionsBefore);
        $total = self::countRows('module_acl_sections');
        QueryUtils::sqlStatementThrowException('UPDATE modules SET mod_active = 0 WHERE mod_directory = ?', [self::MODULE]);
        QueryUtils::sqlStatementThrowException("DELETE FROM omnisyn_settings WHERE setting_key = 'provisioned'");

        self::provisioner()->run();

        $this->assertSame($total, self::countRows('module_acl_sections'), 'no new section row');
        $this->assertSame($sectionsBefore, self::fetchRows('SELECT * FROM module_acl_sections WHERE module_id = ?', [$modId]));
    }

    // ---- 5: the module manager listener ---------------------------------------------------------------------

    #[Test]
    public function enableKeepsTheStatusTurnsTheServiceOnAndWithNoEnvWritesNothingToSettings(): void
    {
        $this->clearEnv();
        QueryUtils::sqlStatementThrowException('DELETE FROM omnisyn_settings');
        QueryUtils::sqlStatementThrowException('UPDATE background_services SET active = 0 WHERE name = ?', [self::SERVICE_NAME]);
        (new \OpenEMR\Modules\OmniSyn\ServiceFactory())->settings();
        $modulesBefore = self::dump(['modules', 'module_acl_sections']);
        $settingsBefore = self::dump(['omnisyn_settings']);

        $status = (new ModuleManagerListener())->moduleManagerAction('enable', '1', 'Earlier status');

        $this->assertSame('Earlier status', $status);
        $this->assertSame(1, self::backgroundActive());
        $this->assertSame($settingsBefore, self::dump(['omnisyn_settings']), 'no env: nothing written to omnisyn_settings');
        $this->assertSame($modulesBefore, self::dump(['modules', 'module_acl_sections']));
    }

    #[Test]
    public function enableWithEnvAppliesSettingsAndTheLayoutFieldButNeverTouchesTheModulesTable(): void
    {
        $this->stockLayout();
        $this->setEnv(self::trio());
        QueryUtils::sqlStatementThrowException('DELETE FROM omnisyn_settings');
        QueryUtils::sqlStatementThrowException('UPDATE background_services SET active = 0 WHERE name = ?', [self::SERVICE_NAME]);
        $modulesBefore = self::dump(['modules', 'module_acl_sections']);

        $status = (new ModuleManagerListener())->moduleManagerAction('enable', '1');

        $this->assertSame('Success', $status);
        $this->assertSame(1, self::backgroundActive());
        $this->assertSame(self::URL, self::setting('base_url'));
        $this->assertSame(self::INTEGRATION_ID, self::setting('integration_id'));
        $this->assertTrue(QueryUtils::existsTable('omnisyn_settings'));
        $this->assertSame(1, self::asInt(QueryUtils::fetchSingleValue(
            "SELECT is_encrypted FROM omnisyn_settings WHERE setting_key = 'integration_key'",
            'is_encrypted'
        )));
        $this->assertTrue($this->columnExists(), 'step 3 ran');
        $this->assertCount(1, self::layoutRows());
        $this->assertSame($modulesBefore, self::dump(['modules', 'module_acl_sections']), 'the listener never touches modules');
        $this->assertNull(self::setting('provisioned'), 'the listener never runs step 1');
    }

    #[Test]
    public function otherActionsStillLeaveTheEnvironmentAlone(): void
    {
        $this->setEnv(self::trio());
        QueryUtils::sqlStatementThrowException('DELETE FROM omnisyn_settings');
        $before = self::dump(['omnisyn_settings']);

        $status = (new ModuleManagerListener())->moduleManagerAction('disable', '1', 'Kept');

        $this->assertSame('Kept', $status);
        $this->assertSame(0, self::backgroundActive());
        $this->assertSame($before, self::dump(['omnisyn_settings']), 'disable applies no settings');
    }
}
