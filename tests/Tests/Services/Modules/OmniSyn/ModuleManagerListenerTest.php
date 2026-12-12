<?php

/**
 * ModuleManagerListener switches the OmniSynOutbox background service with the Module Manager actions.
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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

#[Group('omnisyn')]
#[Group('omnisyn-db')]
final class ModuleManagerListenerTest extends OmniSynDbTestCase
{
    private mixed $originalActive = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalActive = QueryUtils::fetchSingleValue(
            'SELECT active FROM background_services WHERE name = ?',
            'active',
            [self::SERVICE_NAME]
        );
    }

    protected function tearDown(): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE background_services SET active = ? WHERE name = ?',
            [self::asInt($this->originalActive), self::SERVICE_NAME]
        );
        parent::tearDown();
    }

    private function setActive(int $active): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE background_services SET active = ? WHERE name = ?',
            [$active, self::SERVICE_NAME]
        );
    }

    private function active(): int
    {
        return self::asInt(QueryUtils::fetchSingleValue(
            'SELECT active FROM background_services WHERE name = ?',
            'active',
            [self::SERVICE_NAME]
        ));
    }

    /**
     * @return array<string, int> every other background service's active flag, by name
     */
    private function otherServices(): array
    {
        $out = [];
        foreach (QueryUtils::fetchRecords('SELECT name, active FROM background_services WHERE name <> ? ORDER BY name', [self::SERVICE_NAME]) as $row) {
            $name = $row['name'];
            $this->assertIsString($name);
            $out[$name] = self::asInt($row['active']);
        }
        return $out;
    }

    #[Test]
    public function enableTurnsTheServiceOnAndKeepsTheStatus(): void
    {
        $this->setActive(0);

        $status = (new ModuleManagerListener())->moduleManagerAction('enable', '1');

        $this->assertSame('Success', $status);
        $this->assertSame(1, $this->active());
    }

    #[Test]
    public function disableTurnsTheServiceOff(): void
    {
        $this->setActive(1);

        $status = (new ModuleManagerListener())->moduleManagerAction('disable', '5');

        $this->assertSame('Success', $status);
        $this->assertSame(0, $this->active());
    }

    #[Test]
    public function unregisterTurnsTheServiceOff(): void
    {
        $this->setActive(1);

        $status = (new ModuleManagerListener())->moduleManagerAction('unregister', '1');

        $this->assertSame('Success', $status);
        $this->assertSame(0, $this->active());
    }

    #[Test]
    public function enableThenDisableThenEnableFollowsTheLastAction(): void
    {
        $listener = new ModuleManagerListener();
        $this->setActive(0);

        $listener->moduleManagerAction('enable', '1');
        $this->assertSame(1, $this->active());
        $listener->moduleManagerAction('disable', '1');
        $this->assertSame(0, $this->active());
        $listener->moduleManagerAction('enable', '1');
        $this->assertSame(1, $this->active());
        $listener->moduleManagerAction('enable', '1');
        $this->assertSame(1, $this->active(), 'enabling twice is harmless');
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function otherActionsProvider(): iterable
    {
        yield 'install' => ['install'];
        yield 'install_sql' => ['install_sql'];
        yield 'upgrade_sql' => ['upgrade_sql'];
        yield 'uninstall' => ['uninstall'];
        yield 'empty' => [''];
        yield 'case differs' => ['ENABLE'];
    }

    #[Test]
    #[DataProvider('otherActionsProvider')]
    public function anyOtherActionLeavesTheServiceAndTheStatusAlone(string $action): void
    {
        foreach ([0, 1] as $active) {
            $this->setActive($active);

            $status = (new ModuleManagerListener())->moduleManagerAction($action, '1', 'Previous result');

            $this->assertSame('Previous result', $status);
            $this->assertSame($active, $this->active());
        }
    }

    #[Test]
    public function theStatusFromEarlierInTheChainIsReturnedUnchanged(): void
    {
        $this->setActive(0);

        $status = (new ModuleManagerListener())->moduleManagerAction('enable', '1', 'Some earlier note');

        $this->assertSame('Some earlier note', $status);
        $this->assertSame(1, $this->active());
    }

    #[Test]
    public function noOtherBackgroundServiceIsTouched(): void
    {
        $before = $this->otherServices();
        $this->assertNotSame([], $before, 'the stock services exist');
        $listener = new ModuleManagerListener();

        $listener->moduleManagerAction('enable', '1');
        $listener->moduleManagerAction('disable', '1');
        $listener->moduleManagerAction('unregister', '1');

        $this->assertSame($before, $this->otherServices());
    }

    #[Test]
    public function theListenerNamesTheModuleNamespaceAndBuildsItself(): void
    {
        $this->assertSame('OpenEMR\\Modules\\OmniSyn\\', ModuleManagerListener::getModuleNamespace());
        $this->assertNotSame(
            ModuleManagerListener::initListenerSelf(),
            ModuleManagerListener::initListenerSelf(),
            'each call builds a fresh listener'
        );
    }
}
