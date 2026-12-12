<?php

/**
 * table.sql is safe to run twice and cleanup.sql removes what the module created.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\OmniSyn;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Filesystem\SafeIncludeResolver;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

#[Group('omnisyn')]
#[Group('omnisyn-db')]
final class TableSqlTest extends OmniSynDbTestCase
{
    /** @var array<string, list<array<string, mixed>>> */
    private array $backup = [];

    /** @var list<array<string, mixed>> */
    private array $serviceBackup = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::TABLES as $table) {
            $this->backup[$table] = self::backupTable($table);
        }
        $this->serviceBackup = self::fetchRows(
            'SELECT * FROM background_services WHERE name = ?',
            [self::SERVICE_NAME]
        );
    }

    protected function tearDown(): void
    {
        // Whatever the test did, the module is installed again and the original rows are back.
        self::runCleanupSql();
        self::installTableSql();
        foreach (self::TABLES as $table) {
            self::restoreTable($table, $this->backup[$table]);
        }
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM background_services WHERE name = ?',
            [self::SERVICE_NAME]
        );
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
     * @return array<string, array<string, array<string, mixed>>> table => column name => full column description
     */
    private function schema(): array
    {
        $out = [];
        foreach (self::TABLES as $table) {
            $columns = [];
            foreach (self::fetchRows(
                <<<'SQL'
                SELECT
                    COLUMN_NAME,
                    COLUMN_TYPE,
                    IS_NULLABLE,
                    COLUMN_DEFAULT,
                    COLUMN_KEY,
                    EXTRA
                FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
                ORDER BY ORDINAL_POSITION
                SQL,
                [$table]
            ) as $row) {
                $name = $row['COLUMN_NAME'];
                $this->assertIsString($name);
                $columns[$name] = $row;
            }
            $out[$table] = $columns;
        }
        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function serviceRow(): array
    {
        $rows = self::fetchRows(
            'SELECT * FROM background_services WHERE name = ?',
            [self::SERVICE_NAME]
        );
        $this->assertCount(1, $rows, 'exactly one OmniSynOutbox background service row');
        return $rows[0];
    }

    #[Test]
    public function runningTableSqlTwiceIsHarmlessAndLeavesTheSameSchema(): void
    {
        self::runCleanupSql();
        foreach (self::TABLES as $table) {
            $this->assertFalse(QueryUtils::existsTable($table), $table . ' is gone after cleanup');
        }

        self::installTableSql();
        $first = $this->schema();
        foreach (self::TABLES as $table) {
            $this->assertTrue(QueryUtils::existsTable($table), $table . ' exists after the first run');
            $this->assertNotSame([], $first[$table], $table . ' has columns');
        }
        $firstService = $this->serviceRow();

        // Data written between the two runs must survive the second one.
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO omnisyn_settings (setting_key, setting_value, is_encrypted) VALUES (?, ?, 0)',
            ['omnisyn-test-rerun', 'kept']
        );
        QueryUtils::sqlStatementThrowException(
            'UPDATE background_services SET active = 1 WHERE name = ?',
            [self::SERVICE_NAME]
        );

        self::installTableSql();

        $this->assertSame($first, $this->schema(), 'a second run changes no table or column');
        $this->assertSame('kept', QueryUtils::fetchSingleValue(
            'SELECT setting_value FROM omnisyn_settings WHERE setting_key = ?',
            'setting_value',
            ['omnisyn-test-rerun']
        ));
        $secondService = $this->serviceRow();
        $this->assertEquals(1, $secondService['active'], 'a second run does not reset the service to inactive');
        unset($firstService['active'], $secondService['active'], $firstService['next_run'], $secondService['next_run']);
        $this->assertSame($firstService, $secondService, 'the service row is not rewritten');
    }

    #[Test]
    public function theProbeTokenColumnExistsOnTheCircuitTable(): void
    {
        $schema = $this->schema();
        $this->assertArrayHasKey('probe_token', $schema['omnisyn_circuit']);
        $this->assertSame('varchar(64)', $schema['omnisyn_circuit']['probe_token']['COLUMN_TYPE']);
        $this->assertSame('YES', $schema['omnisyn_circuit']['probe_token']['IS_NULLABLE']);
    }

    #[Test]
    public function theOutboxIdempotencyKeyIsUnique(): void
    {
        $rows = QueryUtils::fetchRecords(
            <<<'SQL'
            SELECT NON_UNIQUE FROM information_schema.STATISTICS
            WHERE
                TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME = 'omnisyn_outbox'
                AND COLUMN_NAME = 'idempotency_key'
            SQL
        );
        $this->assertNotSame([], $rows);
        foreach ($rows as $row) {
            $this->assertEquals(0, $row['NON_UNIQUE']);
        }
    }

    #[Test]
    public function theBackgroundServiceRowHasTheStoredValuesTheRunnerCanResolve(): void
    {
        $row = $this->serviceRow();

        $this->assertSame('OmniSynOutbox', $row['name']);
        $this->assertSame('OpenEMR\Modules\OmniSyn\OutboxTask::run', $row['function']);
        $this->assertSame(
            '/interface/modules/custom_modules/oe-module-omnisyn/scripts/outbox_task.php',
            $row['require_once']
        );
        $this->assertEquals(5, $row['execute_interval']);
        $this->assertEquals(100, $row['sort_order']);

        // The runner's own resolution: base dir + require_once without the leading slash.
        $requireOnce = $this->serviceRow()['require_once'];
        $this->assertIsString($requireOnce);
        $this->assertSame(
            realpath(self::moduleDir() . '/scripts/outbox_task.php'),
            realpath(OEGlobalsBag::getInstance()->getProjectDir() . $requireOnce),
            'the stored path points at the module script'
        );
        $resolved = SafeIncludeResolver::resolve(OEGlobalsBag::getInstance()->getProjectDir(), ltrim($requireOnce, '/'));
        $this->assertIsString($resolved, 'require_once resolves inside the project');
        $this->assertSame(realpath(self::moduleDir() . '/scripts/outbox_task.php'), $resolved);
        require_once $resolved;

        $this->assertTrue(
            is_callable($this->serviceRow()['function']),
            'the stored function is callable after the require_once'
        );
    }

    #[Test]
    public function aNewServiceRowIsInactiveUntilTheModuleIsEnabled(): void
    {
        self::runCleanupSql();
        self::installTableSql();

        $this->assertEquals(0, $this->serviceRow()['active']);
    }

    #[Test]
    public function cleanupRemovesEveryTableAndTheServiceRowAndIsRepeatable(): void
    {
        $this->assertTrue(QueryUtils::existsTable('omnisyn_settings'));
        $this->assertSame(1, self::serviceCount());

        self::runCleanupSql();

        foreach (self::TABLES as $table) {
            $this->assertFalse(QueryUtils::existsTable($table), $table . ' is dropped');
        }
        $this->assertSame(0, self::serviceCount());

        // Nothing left to remove: running it again raises no error.
        self::runCleanupSql();
        $this->assertSame(0, self::serviceCount());
    }

    #[Test]
    public function cleanupLeavesOtherBackgroundServicesAlone(): void
    {
        $others = self::asInt(QueryUtils::fetchSingleValue(
            'SELECT COUNT(*) AS n FROM background_services WHERE name <> ?',
            'n',
            [self::SERVICE_NAME]
        ));
        $this->assertGreaterThan(0, $others, 'the stock services exist');

        self::runCleanupSql();

        $this->assertSame($others, self::asInt(QueryUtils::fetchSingleValue(
            'SELECT COUNT(*) AS n FROM background_services WHERE name <> ?',
            'n',
            [self::SERVICE_NAME]
        )));
    }
}
