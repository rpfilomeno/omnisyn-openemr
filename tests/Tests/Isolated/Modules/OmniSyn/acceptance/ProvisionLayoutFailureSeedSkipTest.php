<?php

/**
 * A layout store that throws a database exception carrying a secret-looking message: the layout step is reported
 * Failed by exception class only, nothing leaks into the report or the log, and the demo seed (with no residency
 * column to fill) skips its patients without creating any.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance;

require_once dirname(__DIR__) . '/Support/autoload.php';

use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Modules\OmniSyn\Provision\DemoPatientStore;
use OpenEMR\Modules\OmniSyn\Provision\LayoutStore;
use OpenEMR\Modules\OmniSyn\Provision\Outcome;
use OpenEMR\Modules\OmniSyn\Provision\Step;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\DemoRig;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class ProvisionLayoutFailureSeedSkipTest extends TestCase
{
    private const SECRET = 'SQL secret-token-xyz';

    #[Test]
    public function aFailingLayoutStoreIsReportedByClassOnlyAndTheDemoSeedCreatesNoPatient(): void
    {
        $rig = new DemoRig($this, ['RESIDENCY_FIELD' => 'citizenship', 'SEED_DEMO' => '1']);
        $layout = new class implements LayoutStore {
            public function columnExists(string $field): bool
            {
                return false;
            }

            public function addColumn(string $field): void
            {
                throw new SqlQueryException('ALTER TABLE patient_data', 'SQL secret-token-xyz', 1118);
            }

            public function layoutRowExists(string $field): bool
            {
                return false;
            }

            public function demographicsGroup(): ?string
            {
                return null;
            }

            public function addTextField(string $field, string $title, string $group): void
            {
            }
        };
        $patients = new class implements DemoPatientStore {
            /** @var list<string> */
            public array $columnsAsked = [];
            public int $creates = 0;

            public function hasColumn(string $column): bool
            {
                $this->columnsAsked[] = $column;
                return false;
            }

            public function findPid(string $pubpid): ?int
            {
                return null;
            }

            public function create(string $pubpid, string $firstName, string $lastName, string $dateOfBirth, string $sex, string $residencyColumn, string $residencyValue): int
            {
                $this->creates++;
                return 1;
            }
        };
        $rig->rig->wire->with($layout)->with($patients);

        $report = $rig->rig->provisioner()->run();

        $this->assertSame(Outcome::Failed, $report->outcome(Step::Layout, 'layout'));
        $causes = [];
        foreach ($report->entries() as $entry) {
            $causes[$entry->label()] = $entry->cause;
        }
        $this->assertSame(SqlQueryException::class, $causes['layout.layout'] ?? null, 'the exception class is the cause');
        $this->assertTrue($report->hasFailed());

        $this->assertStringNotContainsString(self::SECRET, print_r($report, true));
        $this->assertStringNotContainsString('secret-token-xyz', print_r($report, true));
        $dump = $rig->rig->logger->dump();
        $this->assertStringNotContainsString('secret-token-xyz', $dump);
        $this->assertCount(1, $rig->rig->logger->records, 'exactly one summary record');
        $this->assertSame(
            ['layout.layout' => SqlQueryException::class],
            $rig->rig->logger->records[0]['context']['failure_classes'] ?? null,
            'the class name is what gets logged'
        );
        foreach ($rig->rig->logger->records as $record) {
            $this->assertStringNotContainsString('secret-token-xyz', print_r($record['context'], true));
        }

        $this->assertSame(['citizenship'], $patients->columnsAsked, 'the seed asked for the residency column');
        $this->assertSame(Outcome::Skipped, $report->outcome(Step::Demo, 'patients'));
        $this->assertSame(0, $patients->creates, 'no patient is created');
        $this->assertNull($report->outcome(Step::Demo, 'patient.SYN-P01'));
    }
}
