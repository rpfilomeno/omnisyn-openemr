<?php

/**
 * A DBAL exception from one provisioning step is reported Failed, the later steps still run, and exactly one
 * summary record is logged with no Throwable and no secret in its context.
 *
 * Covers plan section 2.5 (catch rules, one record, failed step does not stop the next).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance;

require_once dirname(__DIR__) . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Provision\LayoutStore;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeDbalException;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\InMemorySettingsStore;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ProvisionRig;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ThrowingDbalSettingsStore;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class ProvisionStepFailureTest extends TestCase
{
    private const SECRET_MESSAGE = 'dbal-secret-message-0001';

    /**
     * @return array<string, string>
     */
    private static function env(): array
    {
        return [
            'BASE_URL' => ProvisionRig::URL,
            'INTEGRATION_ID' => ProvisionRig::INTEGRATION_ID,
            'INTEGRATION_KEY' => ProvisionRig::KEY,
            'RESIDENCY_FIELD' => 'citizenship',
        ];
    }

    /**
     * @return list<string> public method names of the layout store
     */
    private static function layoutMethods(): array
    {
        return array_map(
            static fn(\ReflectionMethod $method): string => $method->getName(),
            (new \ReflectionClass(LayoutStore::class))->getMethods(\ReflectionMethod::IS_PUBLIC)
        );
    }

    /**
     * @param array<mixed> $context
     */
    private function assertNoThrowable(array $context): void
    {
        foreach ($context as $value) {
            $this->assertNotInstanceOf(\Throwable::class, $value);
            if (is_array($value)) {
                $this->assertNoThrowable($value);
            }
        }
    }

    private function assertOneCleanWarning(ProvisionRig $rig): void
    {
        $records = $rig->logger->records;
        $this->assertCount(1, $records, 'exactly one summary record');
        $this->assertSame('warning', $records[0]['level'], 'a failed step makes it a warning');
        $this->assertNoThrowable($records[0]['context']);
        $dump = $rig->logger->dump();
        $this->assertStringNotContainsString(ProvisionRig::KEY, $dump);
        $this->assertStringNotContainsString(self::SECRET_MESSAGE, $dump);
        $this->assertStringContainsString('FakeDbalException', $dump, 'the exception class name is logged');
    }

    #[Test]
    public function aDbalExceptionFromTheLayoutStepIsReportedFailedAndTheSettingsStillApply(): void
    {
        $rig = new ProvisionRig($this, self::env());
        $stub = $this->createStub(LayoutStore::class);
        foreach (self::layoutMethods() as $method) {
            $stub->method($method)->willThrowException(new FakeDbalException(self::SECRET_MESSAGE . ' ' . ProvisionRig::KEY));
        }
        $rig->wire->with($stub);

        $report = $rig->runSettings();

        $this->assertSame(ProvisionRig::URL, $rig->value('base_url'), 'step 2 completed before step 3 failed');
        $this->assertSame(ProvisionRig::KEY, $rig->repository->load()->integrationKey);
        $this->assertStringContainsString('Failed', print_r($report, true));
        $this->assertOneCleanWarning($rig);
    }

    #[Test]
    public function aDbalExceptionFromTheSettingsStepIsReportedFailedAndTheLayoutStepStillRuns(): void
    {
        $rig = new ProvisionRig(
            $this,
            self::env(),
            static fn(InMemorySettingsStore $inner): ThrowingDbalSettingsStore => new ThrowingDbalSettingsStore($inner)
        );
        // The site already holds the field id, so step 3 has work whatever happened to the settings writes.
        $rig->preloadSalt();
        $rig->seed('residency_field_id', 'citizenship');
        $spy = $this->any();
        $mock = $this->createMock(LayoutStore::class);
        foreach (self::layoutMethods() as $method) {
            $mock->expects($spy)->method($method);
        }
        $rig->wire->with($mock);

        $report = $rig->runSettings();

        $this->assertStringContainsString('Failed', print_r($report, true));
        $this->assertGreaterThan(0, $spy->numberOfInvocations(), 'the layout step ran after the settings step failed');
        $this->assertOneCleanWarning($rig);
    }

    #[Test]
    public function controlTheLayoutStepCallsItsStoreWhenNothingFails(): void
    {
        $rig = new ProvisionRig($this, self::env());
        $spy = $this->any();
        $mock = $this->createMock(LayoutStore::class);
        foreach (self::layoutMethods() as $method) {
            $mock->expects($spy)->method($method);
        }
        $rig->wire->with($mock);

        $rig->runSettings();

        $this->assertGreaterThan(0, $spy->numberOfInvocations(), 'the layout step reaches its store');
    }
}
