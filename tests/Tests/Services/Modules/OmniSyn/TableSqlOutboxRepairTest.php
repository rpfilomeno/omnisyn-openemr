<?php

/**
 * Plan omnisyn-deploy-fixes, criterion 5: running table.sql through SQLUpgradeService repairs a background service
 * row that still holds the old handler, changes nothing else on it, and a second run changes nothing.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\OmniSyn;

use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

#[Group('omnisyn')]
#[Group('omnisyn-db')]
final class TableSqlOutboxRepairTest extends OmniSynDbTestCase
{
    private const OLD_FUNCTION = 'OpenEMR\Modules\OmniSyn\OutboxTask::run';
    private const NEW_FUNCTION = 'OpenEMR\Modules\OmniSyn\run_outbox_task';
    private const OLD_REQUIRE = '/old/path/outbox_task.php';
    private const NEXT_RUN = '2001-02-03 04:05:06';

    /** @var list<array<string, mixed>> */
    private array $serviceBackup = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->serviceBackup = self::fetchRows('SELECT * FROM background_services WHERE name = ?', [self::SERVICE_NAME]);
    }

    protected function tearDown(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM background_services WHERE name = ?', [self::SERVICE_NAME]);
        foreach ($this->serviceBackup as $row) {
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO background_services (`name`, `title`, `active`, `running`, `next_run`, '
                . '`execute_interval`, `function`, `require_once`, `sort_order`, `lock_expires_at`) '
                . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $row['name'], $row['title'], $row['active'], $row['running'], $row['next_run'],
                    $row['execute_interval'], $row['function'], $row['require_once'], $row['sort_order'],
                    $row['lock_expires_at'],
                ]
            );
        }
        parent::tearDown();
    }

    /**
     * @return array<string, mixed>
     */
    private function serviceRow(): array
    {
        $rows = self::fetchRows('SELECT * FROM background_services WHERE name = ?', [self::SERVICE_NAME]);
        $this->assertCount(1, $rows);
        return $rows[0];
    }

    private function installOldRow(): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE background_services SET `function` = ?, `require_once` = ?, `title` = ?, `active` = 1, `running` = 1, '
            . '`next_run` = ?, `execute_interval` = 17 WHERE name = ?',
            [self::OLD_FUNCTION, self::OLD_REQUIRE, 'Admin renamed title', self::NEXT_RUN, self::SERVICE_NAME]
        );
    }

    #[Test]
    public function aRowHoldingTheOldHandlerIsRepairedAndNothingElseOnItChanges(): void
    {
        $this->installOldRow();
        $before = $this->serviceRow();

        self::installTableSql();

        $after = $this->serviceRow();
        $this->assertSame(self::NEW_FUNCTION, $after['function']);
        $this->assertSame(
            '/interface/modules/custom_modules/oe-module-omnisyn/scripts/outbox_task.php',
            $after['require_once']
        );
        unset($before['function'], $before['require_once'], $after['function'], $after['require_once']);
        $this->assertSame($before, $after, 'active, running, next_run, execute_interval, title and the rest are as they were');
        $this->assertEquals(1, $after['active']);
        $this->assertEquals(1, $after['running']);
        $this->assertEquals(17, $after['execute_interval']);
        $this->assertSame('Admin renamed title', $after['title']);
        $this->assertSame(self::NEXT_RUN, $after['next_run']);
    }

    #[Test]
    public function aSecondRunLeavesTheRepairedRowIdentical(): void
    {
        $this->installOldRow();
        self::installTableSql();
        $first = $this->serviceRow();

        self::installTableSql();

        $this->assertSame($first, $this->serviceRow());
    }

    #[Test]
    public function theRepairTouchesNoOtherBackgroundService(): void
    {
        $this->installOldRow();
        $others = self::fetchRows('SELECT * FROM background_services WHERE name <> ? ORDER BY name', [self::SERVICE_NAME]);
        $this->assertNotSame([], $others);

        self::installTableSql();

        $this->assertSame($others, self::fetchRows('SELECT * FROM background_services WHERE name <> ? ORDER BY name', [self::SERVICE_NAME]));
    }

    #[Test]
    public function aFreshInstallInsertsTheRowWithTheGlobalFunctionAndStillInactive(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM background_services WHERE name = ?', [self::SERVICE_NAME]);

        self::installTableSql();

        $row = $this->serviceRow();
        $this->assertSame(self::NEW_FUNCTION, $row['function']);
        $this->assertEquals(0, $row['active']);
        $this->assertEquals(5, $row['execute_interval']);
        $this->assertEquals(100, $row['sort_order']);
    }
}
