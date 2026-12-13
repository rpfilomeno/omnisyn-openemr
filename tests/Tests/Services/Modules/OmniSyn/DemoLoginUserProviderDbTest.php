<?php

/**
 * Plan omnisyn-demo-login-picker, criterion 5: the real provider against the real users table. Every users row the
 * test touches (the catalogue names and the extra names it invents) is backed up first and restored afterwards.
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
use OpenEMR\Modules\OmniSyn\Login\DemoLoginEntry;
use OpenEMR\Modules\OmniSyn\Login\QueryUtilsDemoLoginUserProvider;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\SpyLogger;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('omnisyn')]
#[Group('omnisyn-db')]
#[Group('omnisyn-acceptance')]
final class DemoLoginUserProviderDbTest extends TestCase
{
    private const MARKER = 'OmniSyn demo user';
    private const CATALOGUE = ['demo_clerk', 'demo_doctor', 'demo_billing'];
    private const EXTRA = ['alice_pickertest', 'demo_doctor_x'];
    private const BACKUP_TABLE = 'users_omnisyn_picker_bak';

    /** @var list<array<mixed>> */
    private array $backup = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->healRenamedUsersTable();
        $this->backup = QueryUtils::fetchRecords(
            'SELECT * FROM users WHERE username IN (?, ?, ?, ?, ?)',
            [...self::CATALOGUE, ...self::EXTRA]
        );
        $this->deleteTestRows();
    }

    protected function tearDown(): void
    {
        $this->healRenamedUsersTable();
        $this->deleteTestRows();
        foreach ($this->backup as $row) {
            $columns = array_keys($row);
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO users (`' . implode('`, `', $columns) . '`) VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')',
                array_values($row)
            );
        }
        $this->backup = [];
        parent::tearDown();
    }

    private function deleteTestRows(): void
    {
        foreach ([...self::CATALOGUE, ...self::EXTRA] as $name) {
            QueryUtils::sqlStatementThrowException('DELETE FROM users WHERE username = ?', [$name]);
        }
    }

    private function healRenamedUsersTable(): void
    {
        if (!QueryUtils::existsTable('users') && QueryUtils::existsTable(self::BACKUP_TABLE)) {
            QueryUtils::sqlStatementThrowException('RENAME TABLE `' . self::BACKUP_TABLE . '` TO `users`');
        }
    }

    private function insert(string $username, string $first, string $last, int $active, ?string $info): void
    {
        QueryUtils::sqlInsert(
            'INSERT INTO `users` (`username`, `password`, `fname`, `lname`, `active`, `authorized`, `info`) VALUES (?, ?, ?, ?, ?, 0, ?)',
            [$username, 'NoLogin', $first, $last, $active, $info]
        );
    }

    /**
     * @param list<DemoLoginEntry> $entries
     * @return list<string>
     */
    private static function names(array $entries): array
    {
        return array_map(static fn (DemoLoginEntry $e): string => $e->username, $entries);
    }

    #[Test]
    public function theThreeMarkedActiveDemoUsersAreReturnedInCatalogueOrderWithCatalogueLabels(): void
    {
        // inserted out of catalogue order, with database names that differ from the catalogue labels
        $this->insert('demo_billing', 'DbFirst3', 'DbLast3', 1, self::MARKER);
        $this->insert('demo_clerk', 'DbFirst1', 'DbLast1', 1, self::MARKER);
        $this->insert('demo_doctor', 'DbFirst2', 'DbLast2', 1, self::MARKER);

        $logger = new SpyLogger();
        $entries = (new QueryUtilsDemoLoginUserProvider($logger))->available();

        $this->assertSame(self::CATALOGUE, self::names($entries));
        $this->assertSame(['Demo Clerk', 'Demo Doctor', 'Demo Billing'], array_map(static fn (DemoLoginEntry $e): string => $e->label, $entries));
        $this->assertSame([], $logger->records);
    }

    #[Test]
    public function aRealUserIsNeverReturnedNoMatterHowItIsMarkedOrNamed(): void
    {
        $this->insert('demo_clerk', 'Demo', 'Clerk', 1, self::MARKER);
        $this->insert('alice_pickertest', 'Alice', 'Real', 1, null);
        // marked like a demo user but not in the catalogue
        $this->insert('demo_doctor_x', 'Evil', 'Twin', 1, self::MARKER);

        $names = self::names((new QueryUtilsDemoLoginUserProvider(new SpyLogger()))->available());

        $this->assertSame(['demo_clerk'], $names);
    }

    #[Test]
    public function anInactiveDemoUserIsOmittedAndTheOthersRemain(): void
    {
        $this->insert('demo_clerk', 'Demo', 'Clerk', 1, self::MARKER);
        $this->insert('demo_doctor', 'Demo', 'Doctor', 0, self::MARKER);
        $this->insert('demo_billing', 'Demo', 'Billing', 1, self::MARKER);

        $this->assertSame(['demo_clerk', 'demo_billing'], self::names((new QueryUtilsDemoLoginUserProvider(new SpyLogger()))->available()));
    }

    #[Test]
    public function aCatalogueNamedUserWithoutTheMarkerIsOmitted(): void
    {
        $this->insert('demo_clerk', 'Demo', 'Clerk', 1, self::MARKER);
        $this->insert('demo_doctor', 'Hand', 'Made', 1, null);
        $this->insert('demo_billing', 'Hand', 'Made', 1, 'something else');

        $this->assertSame(['demo_clerk'], self::names((new QueryUtilsDemoLoginUserProvider(new SpyLogger()))->available()));
    }

    #[Test]
    public function noDemoUsersGivesAnEmptyList(): void
    {
        $this->insert('alice_pickertest', 'Alice', 'Real', 1, null);

        $this->assertSame([], (new QueryUtilsDemoLoginUserProvider(new SpyLogger()))->available());
    }

    #[Test]
    public function aFailingQueryGivesAnEmptyListAndOneLogRecordWithTheExceptionAsContext(): void
    {
        $this->insert('demo_clerk', 'Demo', 'Clerk', 1, self::MARKER);
        QueryUtils::sqlStatementThrowException('RENAME TABLE `users` TO `' . self::BACKUP_TABLE . '`');
        try {
            $logger = new SpyLogger();
            $entries = (new QueryUtilsDemoLoginUserProvider($logger))->available();
        } finally {
            QueryUtils::sqlStatementThrowException('RENAME TABLE `' . self::BACKUP_TABLE . '` TO `users`');
        }

        $this->assertSame([], $entries);
        $this->assertCount(1, $logger->records);
        $this->assertSame('error', $logger->records[0]['level']);
        $this->assertArrayHasKey('exception', $logger->records[0]['context']);
        $this->assertInstanceOf(\Throwable::class, $logger->records[0]['context']['exception']);
        $this->assertStringNotContainsString($logger->records[0]['context']['exception']->getMessage(), $logger->records[0]['message'], 'the exception text is not interpolated into the message');
        // the table is back and the provider works again
        $this->assertSame(['demo_clerk'], self::names((new QueryUtilsDemoLoginUserProvider(new SpyLogger()))->available()));
    }
}
