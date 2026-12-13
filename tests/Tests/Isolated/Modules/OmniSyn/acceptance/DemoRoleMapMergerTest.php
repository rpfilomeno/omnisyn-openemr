<?php

/**
 * Plan omnisyn-demo-users, criteria 9, 11 and 12 on fakes: the demo role-map entries are added only where the
 * group title has no entry and the group exists; an admin's entry is never overwritten; nothing is written when
 * nothing is added.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance;

require_once dirname(__DIR__) . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Provision\Outcome;
use OpenEMR\Modules\OmniSyn\Provision\Step;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\DemoRig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class DemoRoleMapMergerTest extends TestCase
{
    #[Test]
    public function onAStoreWithNoRoleMapTheFourDemoMappingsAreStoredAndCliniciansIsNot(): void
    {
        $demo = new DemoRig($this, ['SEED_DEMO' => '1']);

        $report = $demo->rig->provisioner()->run();

        $stored = $demo->storedRoleMap();
        ksort($stored);
        $expected = DemoRig::EXPECTED_ROLE_MAP;
        ksort($expected);
        $this->assertSame($expected, $stored);
        $this->assertArrayNotHasKey('Clinicians', $stored);
        $this->assertSame(Outcome::Applied, $report->outcome(Step::DemoUsers, 'role_map'));
    }

    #[Test]
    public function aStoredMapIsMergedAddMissingOnlyAndNeverOverwritten(): void
    {
        $demo = new DemoRig($this, ['SEED_DEMO' => '1']);
        $demo->rig->seed('role_map', '{"Physicians":"CLINIC_CLERK","Custom":"CLINIC_DOCTOR"}');

        $demo->rig->provisioner()->run();

        $this->assertSame([
            'Physicians' => 'CLINIC_CLERK',
            'Custom' => 'CLINIC_DOCTOR',
            'Front Office' => 'CLINIC_CLERK',
            'Accounting' => 'CLINIC_CLERK',
        ], $this->sorted($demo->storedRoleMap(), ['Physicians', 'Custom', 'Front Office', 'Accounting']));
    }

    #[Test]
    public function aConflictingAdminEntryForADemoTitleIsKept(): void
    {
        $demo = new DemoRig($this, ['SEED_DEMO' => '1']);
        $demo->rig->seed('role_map', '{"Front Office":"CLINIC_DOCTOR","Administrators":"CLINIC_CLERK"}');

        $demo->rig->provisioner()->run();

        $stored = $demo->storedRoleMap();
        $this->assertSame('CLINIC_DOCTOR', $stored['Front Office'] ?? null);
        $this->assertSame('CLINIC_CLERK', $stored['Administrators'] ?? null);
        $this->assertSame('CLINIC_DOCTOR', $stored['Physicians'] ?? null);
        $this->assertSame('CLINIC_CLERK', $stored['Accounting'] ?? null);
    }

    #[Test]
    public function aStoredNonEmptyMapWithoutAdministratorsStaysWithoutIt(): void
    {
        $demo = new DemoRig($this, ['SEED_DEMO' => '1']);
        $demo->rig->seed('role_map', '{"Custom":"CLINIC_DOCTOR"}');

        $report = $demo->rig->provisioner()->run();

        $stored = $demo->storedRoleMap();
        $this->assertArrayNotHasKey('Administrators', $stored);
        $this->assertSame('CLINIC_DOCTOR', $stored['Custom'] ?? null);
        $this->assertSame('CLINIC_CLERK', $stored['Front Office'] ?? null, 'other demo entries are still added');
        $this->assertSame('CLINIC_DOCTOR', $stored['Physicians'] ?? null);
        $this->assertSame('CLINIC_CLERK', $stored['Accounting'] ?? null);
        $this->assertCount(4, $stored);
        $this->assertSame(Outcome::Applied, $report->outcome(Step::DemoUsers, 'role_map'));
    }

    #[Test]
    public function aStoredMapHoldingEveryDemoTitleButAdministratorsIsNotWrittenAgain(): void
    {
        $demo = new DemoRig($this, ['SEED_DEMO' => '1']);
        $json = '{"Front Office":"CLINIC_CLERK","Physicians":"CLINIC_DOCTOR","Accounting":"CLINIC_CLERK"}';
        $demo->rig->seed('role_map', $json);

        $demo->rig->provisioner()->run();

        $this->assertSame(0, $demo->writesOf('role_map'));
        $this->assertSame($json, $demo->rig->value('role_map'), 'byte for byte, Administrators not added');
    }

    #[Test]
    public function theEnvironmentRoleMapIsStoredFirstAndDemoTitlesAreOnlyAddedWhereMissing(): void
    {
        $demo = new DemoRig($this, ['SEED_DEMO' => '1', 'ROLE_MAP' => 'Physicians=CLINIC_CLERK']);

        $demo->rig->provisioner()->run();

        $stored = $demo->storedRoleMap();
        $this->assertSame('CLINIC_CLERK', $stored['Physicians'] ?? null, 'the env map wins over the demo mapping');
        $this->assertSame('CLINIC_CLERK', $stored['Front Office'] ?? null);
        $this->assertSame('CLINIC_CLERK', $stored['Accounting'] ?? null);
        $this->assertArrayNotHasKey('Administrators', $stored, 'a non-empty stored map never gains Administrators');
        $this->assertArrayNotHasKey('Clinicians', $stored);
    }

    #[Test]
    public function aMapThatAlreadyHoldsAllFourDemoTitlesIsNotWrittenAgain(): void
    {
        $demo = new DemoRig($this, ['SEED_DEMO' => '1']);
        $json = '{"Front Office":"CLINIC_CLERK","Physicians":"CLINIC_DOCTOR","Accounting":"CLINIC_CLERK","Administrators":"CLINIC_DOCTOR","Extra":"CLINIC_CLERK"}';
        $demo->rig->seed('role_map', $json);

        $report = $demo->rig->provisioner()->run();

        $this->assertSame(0, $demo->writesOf('role_map'), 'no settings row write at all');
        $this->assertSame($json, $demo->rig->value('role_map'), 'byte for byte');
        foreach (array_keys(DemoRig::EXPECTED_ROLE_MAP) as $title) {
            if ($title === 'Administrators') {
                $this->assertNotSame(Outcome::Applied, $report->outcome(Step::DemoUsers, 'role_map.' . $title), $title);
                continue;
            }
            $this->assertSame(Outcome::AlreadyPresent, $report->outcome(Step::DemoUsers, 'role_map.' . $title), $title);
        }
        $this->assertNotSame(Outcome::Applied, $report->outcome(Step::DemoUsers, 'role_map'));
    }

    #[Test]
    public function aSecondRunDoesNotWriteTheRoleMapAgain(): void
    {
        $demo = new DemoRig($this, ['SEED_DEMO' => '1']);
        $provisioner = $demo->rig->provisioner();
        $provisioner->run();
        $writes = $demo->writesOf('role_map');
        $stored = $demo->rig->value('role_map');

        $provisioner->run();

        $this->assertSame($writes, $demo->writesOf('role_map'));
        $this->assertSame($stored, $demo->rig->value('role_map'));
    }

    #[Test]
    public function aStoredMappingForAGroupThatDoesNotExistIsLeftUntouchedAndAMissingDemoGroupIsNotMapped(): void
    {
        $demo = new DemoRig($this, ['SEED_DEMO' => '1'], ['Administrators', 'Clinicians', 'Physicians', 'Front Office']);
        $demo->rig->seed('role_map', '{"Ghost Group":"CLINIC_CLERK"}');

        $demo->rig->provisioner()->run();

        $stored = $demo->storedRoleMap();
        $this->assertSame('CLINIC_CLERK', $stored['Ghost Group'] ?? null);
        $this->assertArrayNotHasKey('Accounting', $stored, 'the Accounting group does not exist in this ACL');
        $this->assertSame('CLINIC_CLERK', $stored['Front Office'] ?? null);
        $this->assertSame('CLINIC_DOCTOR', $stored['Physicians'] ?? null);
        $this->assertArrayNotHasKey('Administrators', $stored, 'a non-empty stored map never gains Administrators');
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function unreadableMapProvider(): array
    {
        return [
            'garbage string' => ['not json {'],
            'json list' => ['["CLINIC_CLERK"]'],
            'json scalar string' => ['"CLINIC_CLERK"'],
            'json number' => ['42'],
            'non-string entry' => ['{"Custom":["x"]}'],
            'valid and non-string entries' => ['{"Custom":"CLINIC_DOCTOR","Bad":["x"],"Num":5}'],
            'null entry' => ['{"Custom":null}'],
        ];
    }

    #[Test]
    #[DataProvider('unreadableMapProvider')]
    public function aStoredValueThatIsNotAnObjectOfStringsIsSkippedAndLeftByteIdentical(string $stored): void
    {
        $demo = new DemoRig($this, ['SEED_DEMO' => '1']);
        $demo->rig->seed('role_map', $stored);

        $report = $demo->rig->provisioner()->run();

        $this->assertSame(Outcome::Skipped, $report->outcome(Step::DemoUsers, 'role_map'));
        $this->assertSame($stored, $demo->rig->value('role_map'), 'byte identical');
        $this->assertSame(0, $demo->writesOf('role_map'), 'nothing written');
    }

    /**
     * @return array<string, array{?string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function emptyMapProvider(): array
    {
        return [
            'missing row' => [null],
            'empty string' => [''],
            'empty object' => ['{}'],
        ];
    }

    #[Test]
    #[DataProvider('emptyMapProvider')]
    public function aMissingEmptyOrEmptyObjectMapIsTreatedAsEmpty(?string $stored): void
    {
        $demo = new DemoRig($this, ['SEED_DEMO' => '1']);
        if ($stored !== null) {
            $demo->rig->seed('role_map', $stored);
        }

        $report = $demo->rig->provisioner()->run();

        $this->assertSame(Outcome::Applied, $report->outcome(Step::DemoUsers, 'role_map'));
        $actual = $demo->storedRoleMap();
        ksort($actual);
        $expected = DemoRig::EXPECTED_ROLE_MAP;
        ksort($expected);
        $this->assertSame($expected, $actual);
    }

    #[Test]
    public function validEntriesAreKeptAsStoredWhenDemoTitlesAreAdded(): void
    {
        $demo = new DemoRig($this, ['SEED_DEMO' => '1']);
        $demo->rig->seed('role_map', '{"Custom":"CLINIC_DOCTOR","Accounting":"CLINIC_DOCTOR"}');

        $demo->rig->provisioner()->run();

        $stored = $demo->storedRoleMap();
        $this->assertSame('CLINIC_DOCTOR', $stored['Custom'] ?? null);
        $this->assertSame('CLINIC_DOCTOR', $stored['Accounting'] ?? null, 'an admin-set entry for a demo title is not overwritten');
        $this->assertSame('CLINIC_CLERK', $stored['Front Office'] ?? null);
        $this->assertSame('CLINIC_DOCTOR', $stored['Physicians'] ?? null);
        $this->assertArrayNotHasKey('Administrators', $stored);
        $this->assertCount(4, $stored);
    }

    /**
     * @param array<string, string> $map
     * @param list<string> $order
     * @return array<string, string>
     */
    private function sorted(array $map, array $order): array
    {
        $out = [];
        foreach ($order as $key) {
            if (isset($map[$key])) {
                $out[$key] = $map[$key];
            }
        }
        $this->assertCount(count($map), $out, 'no unexpected key: ' . implode(',', array_keys($map)));
        return $out;
    }
}
