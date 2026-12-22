<?php

/**
 * Base for the OmniSyn DB-backed tests: installs the module tables the way the Module Manager does.
 *
 * Tables and the background service row that did not exist before the test class are removed
 * again at its end; anything that existed is left in place.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\OmniSyn;

require_once dirname(__DIR__, 3) . '/Isolated/Modules/OmniSyn/Support/autoload.php';

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\OmniSyn\Provision\AclDemoAccessGroupStore;
use OpenEMR\Modules\OmniSyn\Provision\DemoUsers;
use OpenEMR\Services\Utils\SQLUpgradeService;
use PHPUnit\Framework\TestCase;

abstract class OmniSynDbTestCase extends TestCase
{
    protected const SERVICE_NAME = 'OmniSynOutbox';

    /** @var list<string> */
    protected const TABLES = ['omnisyn_settings', 'omnisyn_outbox', 'omnisyn_circuit', 'omnisyn_patient_sync', 'omnisyn_encounter_panel'];

    /** @var list<string> */
    private static array $createdTables = [];

    private static bool $createdService = false;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$createdTables = [];
        foreach (self::TABLES as $table) {
            if (!QueryUtils::existsTable($table)) {
                self::$createdTables[] = $table;
            }
        }
        self::$createdService = self::serviceCount() === 0;
        self::installTableSql();
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::$createdTables as $table) {
            QueryUtils::sqlStatementThrowException('DROP TABLE IF EXISTS `' . $table . '`');
        }
        if (self::$createdService) {
            QueryUtils::sqlStatementThrowException(
                'DELETE FROM `background_services` WHERE `name` = ?',
                [self::SERVICE_NAME]
            );
        }
        self::$createdTables = [];
        self::$createdService = false;
        parent::tearDownAfterClass();
    }

    protected static function moduleDir(): string
    {
        return dirname(__DIR__, 5) . '/interface/modules/custom_modules/oe-module-omnisyn';
    }

    /**
     * The module installer's path: SQLUpgradeService over the module's table.sql.
     */
    protected static function installTableSql(): void
    {
        $service = new SQLUpgradeService();
        $service->setThrowExceptionOnError(true);
        $service->setRenderOutputToScreen(false);
        $service->upgradeFromSqlFile('table.sql', self::moduleDir());
    }

    /**
     * Runs cleanup.sql statement by statement (comment lines dropped, split on the semicolons).
     */
    protected static function runCleanupSql(): void
    {
        $text = file_get_contents(self::moduleDir() . '/cleanup.sql');
        self::assertIsString($text);
        $lines = [];
        foreach (explode("\n", $text) as $line) {
            if (!str_starts_with(ltrim($line), '--')) {
                $lines[] = $line;
            }
        }
        foreach (explode(';', implode("\n", $lines)) as $statement) {
            if (trim($statement) !== '') {
                QueryUtils::sqlStatementThrowException($statement);
            }
        }
    }

    protected static function asInt(mixed $value): int
    {
        self::assertIsNumeric($value);
        return (int) $value;
    }

    protected static function serviceCount(): int
    {
        return self::asInt(QueryUtils::fetchSingleValue(
            'SELECT COUNT(*) AS n FROM background_services WHERE name = ?',
            'n',
            [self::SERVICE_NAME]
        ));
    }

    protected static function countRows(string $table): int
    {
        return self::asInt(QueryUtils::fetchSingleValue('SELECT COUNT(*) AS n FROM `' . $table . '`', 'n'));
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected static function backupTable(string $table): array
    {
        return self::fetchRows('SELECT * FROM `' . $table . '`');
    }

    /**
     * Rows narrowed to string-keyed arrays.
     *
     * @param list<scalar|null> $params
     * @return list<array<string, mixed>>
     */
    protected static function fetchRows(string $sql, array $params = []): array
    {
        $out = [];
        foreach (QueryUtils::fetchRecords($sql, $params) as $row) {
            $typed = [];
            foreach ($row as $column => $value) {
                $typed[(string) $column] = $value;
            }
            $out[] = $typed;
        }
        return $out;
    }

    /**
     * Replaces the table's rows with the backed-up ones.
     *
     * @param list<array<string, mixed>> $rows
     */
    protected static function restoreTable(string $table, array $rows): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM `' . $table . '`');
        foreach ($rows as $row) {
            $columns = array_map(static fn (int|string $name): string => '`' . $name . '`', array_keys($row));
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO `' . $table . '` (' . implode(', ', $columns) . ') VALUES ('
                . implode(', ', array_fill(0, count($row), '?')) . ')',
                array_values($row)
            );
        }
    }

    /**
     * Whether two row lists hold the same rows, in any order and counting duplicates.
     *
     * @param list<array<string, mixed>> $a
     * @param list<array<string, mixed>> $b
     */
    protected static function sameRows(array $a, array $b): bool
    {
        $encode = static function (array $rows): array {
            $encoded = [];
            foreach ($rows as $row) {
                $encoded[] = json_encode($row, JSON_THROW_ON_ERROR);
            }
            sort($encoded);
            return $encoded;
        };
        return $encode($a) === $encode($b);
    }

    /**
     * The group titles a demo user is expected to hold: the given (catalogue) titles plus the access groups
     * DemoUsers::ACCESS_GRANTS gives that username. The access group must exist: a missing group fails here instead of
     * silently dropping the grant from the expectation. Sorted.
     *
     * @param list<string> $titles
     * @return list<string>
     */
    protected static function withAccessGrants(string $username, array $titles): array
    {
        self::assertTrue((new AclDemoAccessGroupStore())->groupExists(), 'provisioning created the OmniSyn Fee Sheet group');
        $grants = DemoUsers::ACCESS_GRANTS[$username] ?? [];
        $expected = array_values(array_unique([...$titles, ...$grants]));
        sort($expected);
        return $expected;
    }
}
