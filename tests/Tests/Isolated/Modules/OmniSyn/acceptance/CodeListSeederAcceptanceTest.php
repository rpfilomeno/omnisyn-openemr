<?php

/**
 * The code list seeding path of DemoSeeder::seed, from the plan's acceptance criteria: one flag, insert-if-missing,
 * never overwrite, a refused run writes nothing, partial runs report by item.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance;

require_once dirname(__DIR__) . '/Support/autoload.php';
require_once dirname(__DIR__) . '/Provision/Catalogue/MemoryCodeStore.php';
require_once dirname(__DIR__) . '/Provision/Catalogue/MemoryCatalogueExtras.php';

use OpenEMR\Modules\OmniSyn\Provision\Catalogue\CatalogueDataset;
use OpenEMR\Modules\OmniSyn\Provision\Catalogue\CatalogueSuperbill;
use OpenEMR\Modules\OmniSyn\Provision\Catalogue\CodeEntry;
use OpenEMR\Modules\OmniSyn\Provision\Catalogue\CodeLists;
use OpenEMR\Modules\OmniSyn\Provision\Catalogue\DiagnosisEntry;
use OpenEMR\Modules\OmniSyn\Provision\CodeStore;
use OpenEMR\Modules\OmniSyn\Provision\DemoPatients;
use OpenEMR\Modules\OmniSyn\Provision\DemoPatientStore;
use OpenEMR\Modules\OmniSyn\Provision\DemoSeeder;
use OpenEMR\Modules\OmniSyn\Provision\Outcome;
use OpenEMR\Modules\OmniSyn\Provision\ProvisionReport;
use OpenEMR\Modules\OmniSyn\Provision\Step;
use OpenEMR\Modules\OmniSyn\Settings\SettingsRules;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Provision\Catalogue\MemoryCatalogueExtras;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Provision\Catalogue\MemoryCodeStore;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\CountingCodeStore;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\DemoRig;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeClock;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\InMemorySettingsRepository;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\RecordingDemoStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class CodeListSeederAcceptanceTest extends TestCase
{
    private const TYPES = ['CPT4' => 1, 'HCPCS' => 2, 'ICD10' => 3];
    private const ALL_CODE_ITEMS = ['codes', 'codes.hcpcs', 'codes.prices', 'codes.icd10', 'codes.superbill', 'codes.activate.CPT4', 'codes.activate.HCPCS', 'codes.activate.ICD10'];
    private const BANDS_PLUS_LISTS = 11 + 2120;

    private static function dataset(): CatalogueDataset
    {
        return new CatalogueDataset(dirname(__DIR__, 6) . '/interface/modules/custom_modules/oe-module-omnisyn/data/catalogue');
    }

    private static function patients(): DemoPatientStore
    {
        return new class implements DemoPatientStore {
            public function hasColumn(string $column): bool
            {
                return false;
            }

            public function findPid(string $pubpid): ?int
            {
                return null;
            }

            public function create(string $pubpid, string $firstName, string $lastName, string $dateOfBirth, string $sex, string $residencyColumn, string $residencyValue): int
            {
                throw new \LogicException('No patient is created in these tests');
            }
        };
    }

    private static function seeder(CodeStore $codes, ?MemoryCatalogueExtras $extras, bool $withDataset = true): DemoSeeder
    {
        return new DemoSeeder(
            $codes,
            self::patients(),
            new InMemorySettingsRepository(),
            new SettingsRules(),
            new FakeClock(),
            $withDataset && $extras !== null ? new CodeLists(self::dataset(), $extras) : null,
        );
    }

    /**
     * @return list<string> the names of every codes* item in the report
     */
    private static function codeItems(ProvisionReport $report): array
    {
        $names = [];
        foreach ($report->entries() as $entry) {
            if ($entry->name === 'codes' || str_starts_with($entry->name, 'codes.')) {
                $names[] = $entry->name;
            }
        }
        sort($names);
        return $names;
    }

    /**
     * @param list<string> $names
     * @return list<string>
     */
    private static function sorted(array $names): array
    {
        sort($names);
        return $names;
    }

    private static function outcome(ProvisionReport $report, string $name): ?Outcome
    {
        return $report->outcome(Step::Demo, $name);
    }

    // ---- 1: the flag --------------------------------------------------------------------------------------------

    /**
     * @return array<string, array{?string, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function flagProvider(): array
    {
        return [
            'unset' => [null, false],
            'zero' => ['0', false],
            'true' => ['true', false],
            'yes' => ['yes', false],
            'empty' => ['', false],
            'blank' => ['   ', false],
            'two' => ['2', false],
            'leading zero' => ['01', false],
            'one with suffix' => ['1a', false],
            'upper TRUE' => ['TRUE', false],
            'exactly one' => ['1', true],
            'one padded' => [' 1 ', true],
            'one with tab and newline' => ["\t1\n", true],
        ];
    }

    #[Test]
    #[DataProvider('flagProvider')]
    public function onlyAnExactOneAfterTrimmingSeedsTheCodeLists(?string $flag, bool $seeds): void
    {
        $env = $flag === null ? [] : ['SEED_DEMO' => $flag];
        $demo = new DemoRig($this, $env + ['RESIDENCY_FIELD' => 'citizenship']);
        $codes = new MemoryCodeStore(self::TYPES);
        $extras = new MemoryCatalogueExtras();
        $demo->rig->wire->with(new DemoSeeder(
            $codes,
            new RecordingDemoStore(),
            $demo->rig->repository,
            new SettingsRules(),
            new FakeClock(),
            new CodeLists(self::dataset(), $extras),
        ));

        $report = $demo->rig->provisioner()->run();

        if ($seeds) {
            $this->assertCount(self::BANDS_PLUS_LISTS, $codes->codes[1]);
            $this->assertCount(23, $codes->codes[2]);
            $this->assertCount(50, $extras->diagnoses);
            $this->assertCount(41, $extras->prices);
            $this->assertCount(2, $extras->superbill);
            $this->assertSame(self::sorted(self::ALL_CODE_ITEMS), self::codeItems($report));
            return;
        }
        $this->assertSame([], $codes->codes, 'no code row');
        $this->assertSame([], $extras->prices, 'no price row');
        $this->assertSame([], $extras->diagnoses, 'no diagnosis row');
        $this->assertSame([], $extras->superbill, 'no list option');
        $this->assertSame([], self::codeItems($report), 'the report has no codes entry');
    }

    // ---- 2 to 5: what a run writes -----------------------------------------------------------------------------

    #[Test]
    public function aRunWritesEveryRowOfTheListsWithTheirValues(): void
    {
        $codes = new MemoryCodeStore(self::TYPES);
        $extras = new MemoryCatalogueExtras();
        $extras->activeTypes = ['CPT4' => false, 'HCPCS' => false, 'ICD10' => false];

        $report = self::seeder($codes, $extras)->seed(null);

        $this->assertCount(self::BANDS_PLUS_LISTS, $codes->codes[1], 'CPT4: 11 band codes + 2,120');
        $this->assertCount(23, $codes->codes[2], 'HCPCS: 23');
        $this->assertCount(50, $extras->diagnoses);
        $this->assertCount(41, $extras->prices, 'one price per fee-bearing catalogue code');
        $this->assertSame(['omn_svc', 'omn_tosp'], self::sorted(array_keys($extras->superbill)));
        $this->assertSame('OmniSyn - surgical (TOSP) scenario codes', $extras->superbill['omn_tosp']->title);
        foreach (DemoPatients::CODES as $band) {
            $entry = $codes->codes[1][strtolower($band)];
            $this->assertSame('OmniSyn demo code ' . $band, $entry->text);
            $this->assertNull($entry->fee, $band . ' has no fee');
            $this->assertSame('CPT4', $entry->typeKey);
        }
        $sa = $codes->codes[1]['sa701b'];
        $this->assertSame('TOSP 3A', $sa->shortText);
        $this->assertNull($sa->fee);
        $this->assertSame('6200.00', $codes->codes[1]['osd-2b-polyp']->fee);
        $this->assertSame('K80.20', $extras->diagnoses['K80.20']->formattedCode);
        foreach (self::ALL_CODE_ITEMS as $item) {
            $this->assertSame(Outcome::Applied, self::outcome($report, $item), $item);
        }
    }

    #[Test]
    public function noPriceIsWrittenForABandCodeOrAFeelessCode(): void
    {
        $codes = new MemoryCodeStore(self::TYPES);
        $extras = new MemoryCatalogueExtras();
        self::seeder($codes, $extras)->seed(null);

        $priced = array_filter(
            [...self::dataset()->tosp(), ...self::dataset()->services()],
            static fn(CodeEntry $entry): bool => $entry->fee !== null,
        );
        $this->assertCount(count($priced), $extras->prices);
        $this->assertSame(
            self::sorted(array_map(static fn(CodeEntry $entry): string => $entry->fee ?? '', array_values($priced))),
            self::sorted(array_values($extras->prices)),
            'the price of each row is the fee of the code',
        );
    }

    // ---- 7: idempotency -----------------------------------------------------------------------------------------

    #[Test]
    public function aSecondRunInsertsNothingAndReportsEveryCodeItemAsPresent(): void
    {
        $codes = new CountingCodeStore(new MemoryCodeStore(self::TYPES));
        $extras = new MemoryCatalogueExtras();
        $seeder = self::seeder($codes, $extras);
        $seeder->seed(null);
        $this->assertSame(self::BANDS_PLUS_LISTS + 23, $codes->inserts);
        $diagnoses = $extras->diagnoses;
        $prices = $extras->prices;
        $superbill = $extras->superbill;

        $second = $seeder->seed(null);

        $this->assertSame(self::BANDS_PLUS_LISTS + 23, $codes->inserts, 'no insert in the second run');
        $this->assertSame($diagnoses, $extras->diagnoses);
        $this->assertSame($prices, $extras->prices);
        $this->assertSame($superbill, $extras->superbill);
        $this->assertSame(self::sorted(self::ALL_CODE_ITEMS), self::codeItems($second));
        foreach (self::ALL_CODE_ITEMS as $item) {
            $this->assertSame(Outcome::AlreadyPresent, self::outcome($second, $item), $item);
        }
    }

    #[Test]
    public function existenceIsReadOncePerCodeTypeAndNotOncePerCode(): void
    {
        $codes = new CountingCodeStore(new MemoryCodeStore(self::TYPES));

        self::seeder($codes, new MemoryCatalogueExtras())->seed(null);

        $this->assertGreaterThan(0, $codes->existenceReads);
        $this->assertLessThanOrEqual(3, $codes->existenceReads, 'one existence read per code type (CPT4, HCPCS), not one per code');
    }

    // ---- 8: never overwrite -------------------------------------------------------------------------------------

    #[Test]
    public function anExistingRowIsNeverChangedAndEveryOtherCatalogueRowIsAdded(): void
    {
        $inner = new MemoryCodeStore(self::TYPES);
        $inner->insertEntry(new CodeEntry('CPT4', 'SA701B', 'Admin text', 'mine', '1.23', 'x'), 1);
        $inner->insertEntry(new CodeEntry('CPT4', '1B', 'Mine', '', null, ''), 1);
        $inner->insertEntry(new CodeEntry('CPT4', '99213', 'Office visit', '', '80.00', ''), 1);
        $inner->insertEntry(new CodeEntry('HCPCS', 'OS-WI-CONS', 'Other text', '', '9.99', ''), 2);
        $codes = new CountingCodeStore($inner);
        $extras = new MemoryCatalogueExtras();
        $extras->diagnoses['K80.20'] = new DiagnosisEntry('K8020', 'K80.20', 'Other short', 'Other long');
        $extras->superbill['omn_tosp'] = new CatalogueSuperbill('omn_tosp', 'Mine', 5);

        self::seeder($codes, $extras)->seed(null);

        $this->assertSame('Admin text', $inner->codes[1]['sa701b']->text);
        $this->assertSame('1.23', $inner->codes[1]['sa701b']->fee);
        $this->assertSame('mine', $inner->codes[1]['sa701b']->shortText);
        $this->assertSame('Mine', $inner->codes[1]['1b']->text);
        $this->assertNull($inner->codes[1]['1b']->fee);
        $office = array_values(array_filter($inner->codes[1], static fn(CodeEntry $entry): bool => $entry->code === '99213'));
        $this->assertCount(1, $office);
        $this->assertSame('Office visit', $office[0]->text);
        $this->assertSame('Other text', $inner->codes[2]['os-wi-cons']->text);
        $this->assertSame('9.99', $inner->codes[2]['os-wi-cons']->fee);
        $this->assertSame('Other short', $extras->diagnoses['K80.20']->shortText);
        $this->assertSame('Mine', $extras->superbill['omn_tosp']->title);
        $this->assertSame(5, $extras->superbill['omn_tosp']->sequence);
        $this->assertSame('OmniSyn - outpatient service codes', $extras->superbill['omn_svc']->title, 'the missing category is added');
        $this->assertCount(11 + 2120 + 1, $inner->existingCodes(1), 'every band and catalogue code is present, plus the site code 99213');
        $this->assertCount(23, $inner->existingCodes(2));
        $this->assertCount(50, $extras->diagnoses);
        $this->assertSame(10 + 2119 + 22, $codes->inserts, 'only the missing ones were inserted');
        $this->assertCount(41 - 1, $extras->prices, 'no price for the existing OS-WI-CONS row, which has a fee in the list');
    }

    #[Test]
    public function aCodeThatDiffersOnlyInCaseCountsAsPresent(): void
    {
        $inner = new MemoryCodeStore(self::TYPES);
        $inner->codes[1] = ['sa701b' => new CodeEntry('CPT4', 'sa701b', 'lower case mine', '', null, '')];
        $codes = new CountingCodeStore($inner);

        self::seeder($codes, new MemoryCatalogueExtras())->seed(null);

        $this->assertSame('lower case mine', $inner->codes[1]['sa701b']->text);
        $this->assertSame(2120 + 11 - 1 + 23, $codes->inserts);
    }

    // ---- 9: partial and refused runs ---------------------------------------------------------------------------

    #[Test]
    public function aSiteWithoutACpt4TypeSkipsThatItemAndStillSeedsTheRest(): void
    {
        $codes = new MemoryCodeStore(['HCPCS' => 2, 'ICD10' => 3]);
        $extras = new MemoryCatalogueExtras();

        $report = self::seeder($codes, $extras)->seed(null);

        $this->assertSame(Outcome::Skipped, self::outcome($report, 'codes'));
        $this->assertSame(Outcome::Skipped, self::outcome($report, 'codes.activate.CPT4'));
        $this->assertSame(Outcome::Applied, self::outcome($report, 'codes.hcpcs'));
        $this->assertSame(Outcome::Applied, self::outcome($report, 'codes.icd10'));
        $this->assertSame(Outcome::Applied, self::outcome($report, 'codes.superbill'));
        $this->assertArrayNotHasKey(1, $codes->codes);
        $this->assertCount(23, $codes->codes[2]);
        $this->assertCount(50, $extras->diagnoses);
        $servicePrices = count(array_filter(self::dataset()->services(), static fn(CodeEntry $entry): bool => $entry->fee !== null));
        $this->assertCount($servicePrices, $extras->prices, 'only the HCPCS rows that carry a fee are priced');
    }

    #[Test]
    public function aSiteWithoutAnHcpcsTypeSkipsOnlyTheHcpcsItem(): void
    {
        $codes = new MemoryCodeStore(['CPT4' => 1, 'ICD10' => 3]);

        $report = self::seeder($codes, new MemoryCatalogueExtras())->seed(null);

        $this->assertSame(Outcome::Skipped, self::outcome($report, 'codes.hcpcs'));
        $this->assertSame(Outcome::Skipped, self::outcome($report, 'codes.activate.HCPCS'));
        $this->assertSame(Outcome::Applied, self::outcome($report, 'codes'));
        $this->assertArrayNotHasKey(2, $codes->codes);
        $this->assertCount(self::BANDS_PLUS_LISTS, $codes->codes[1]);
    }

    #[Test]
    public function aSiteWithoutAnyCodeTypeSkipsPricesToo(): void
    {
        $report = self::seeder(new MemoryCodeStore([]), new MemoryCatalogueExtras())->seed(null);

        $this->assertSame(Outcome::Skipped, self::outcome($report, 'codes'));
        $this->assertSame(Outcome::Skipped, self::outcome($report, 'codes.hcpcs'));
        $this->assertSame(Outcome::Skipped, self::outcome($report, 'codes.prices'));
    }

    #[Test]
    public function aMissingDiagnosisTableIsSkippedAndNothingIsWrittenToIt(): void
    {
        $extras = new MemoryCatalogueExtras(false);

        $report = self::seeder(new MemoryCodeStore(self::TYPES), $extras)->seed(null);

        $this->assertSame(Outcome::Skipped, self::outcome($report, 'codes.icd10'));
        $this->assertSame([], $extras->diagnoses);
        $this->assertSame(Outcome::Applied, self::outcome($report, 'codes'));
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function reservedProvider(): array
    {
        return ['pubpid' => ['pubpid'], 'fname' => ['fname'], 'DOB mixed case' => ['DOB'], 'Sex' => ['Sex'], 'regdate' => ['REGDATE']];
    }

    #[Test]
    #[DataProvider('reservedProvider')]
    public function aRefusedRunWritesNoCodePriceDiagnosisOrCategoryAndHasNoCodesItem(string $field): void
    {
        $codes = new CountingCodeStore(new MemoryCodeStore(self::TYPES));
        $extras = new MemoryCatalogueExtras();
        $extras->activeTypes['CPT4'] = false;

        $report = self::seeder($codes, $extras)->seed($field);

        $this->assertSame(0, $codes->inserts);
        $this->assertSame([], $extras->prices);
        $this->assertSame([], $extras->diagnoses);
        $this->assertSame([], $extras->superbill);
        $this->assertFalse($extras->activeTypes['CPT4'], 'no code type was switched on');
        $this->assertSame([], self::codeItems($report));
        $this->assertSame(Outcome::Skipped, self::outcome($report, 'patients_residency_field_is_reserved_column'));
    }

    #[Test]
    public function aFailureInTheCodesStepPropagatesAsTheStoreRaisedIt(): void
    {
        $codes = new CountingCodeStore(new MemoryCodeStore(self::TYPES));
        $codes->failAtInsert = 500;

        try {
            self::seeder($codes, new MemoryCatalogueExtras())->seed(null);
            $this->fail('the store failure must not be swallowed');
        } catch (\RuntimeException $e) {
            $this->assertSame('Injected insert failure', $e->getMessage());
        }
        $this->assertSame(499, $codes->inserts);
    }

    #[Test]
    public function aRunThroughTheProvisionerReportsAStoreFailureByClassNameAndTheLaterStepsStillRun(): void
    {
        $demo = new DemoRig($this, ['SEED_DEMO' => '1', 'RESIDENCY_FIELD' => 'citizenship']);
        $codes = new CountingCodeStore(new MemoryCodeStore(self::TYPES));
        $codes->failAtInsert = 3;
        $demo->rig->wire->with(new DemoSeeder(
            $codes,
            new RecordingDemoStore(),
            $demo->rig->repository,
            new SettingsRules(),
            new FakeClock(),
            new CodeLists(self::dataset(), new MemoryCatalogueExtras()),
        ));

        $report = $demo->rig->provisioner()->run();

        $this->assertTrue($report->hasFailed());
        $failures = array_values(array_filter($report->entries(), static fn($entry): bool => $entry->outcome === Outcome::Failed));
        $this->assertCount(1, $failures);
        $this->assertSame(\RuntimeException::class, $failures[0]->cause);
        $this->assertSame('demo.demo', $failures[0]->label());
        $usersEntries = array_filter($report->entries(), static fn($entry): bool => $entry->step === Step::DemoUsers);
        $this->assertNotSame([], $usersEntries, 'the demo users step still ran');
        $this->assertCount(1, $demo->rig->logger->records, 'one log record');
        $this->assertStringNotContainsString('Injected insert failure', print_r($demo->rig->logger->records, true));
    }

    // ---- without the lists --------------------------------------------------------------------------------------

    #[Test]
    public function withoutADatasetOnlyTheElevenBandCodesAreSeededUnderTheCodesItem(): void
    {
        $codes = new MemoryCodeStore(self::TYPES);
        $extras = new MemoryCatalogueExtras();

        $report = self::seeder($codes, $extras, false)->seed(null);

        $this->assertCount(11, $codes->codes[1]);
        $this->assertArrayNotHasKey(2, $codes->codes);
        $this->assertSame(['codes'], self::codeItems($report));
        $this->assertSame([], $extras->prices);
        $this->assertSame([], $extras->diagnoses);
        $this->assertSame([], $extras->superbill);
    }

    #[Test]
    public function withNoCodeListsOnlyTheBandCodesAreSeeded(): void
    {
        $codes = new MemoryCodeStore(self::TYPES);

        $report = self::seeder($codes, null)->seed(null);

        $this->assertCount(11, $codes->codes[1]);
        $this->assertArrayNotHasKey(2, $codes->codes);
        $this->assertSame(['codes'], self::codeItems($report));
    }

    #[Test]
    public function theFiveArgumentConstructionStillWorksAndSeedsTheBandCodesOnly(): void
    {
        $codes = new MemoryCodeStore(self::TYPES);
        $seeder = new DemoSeeder($codes, self::patients(), new InMemorySettingsRepository(), new SettingsRules(), new FakeClock());

        $report = $seeder->seed(null);

        $this->assertCount(11, $codes->existingCodes(1));
        $this->assertSame(['codes'], self::codeItems($report));
        $this->assertSame(11, (new DemoSeeder(new MemoryCodeStore(self::TYPES), self::patients(), new InMemorySettingsRepository(), new SettingsRules(), new FakeClock()))->missingCodeCount());
    }

    // ---- 6: code type activation ---------------------------------------------------------------------------------

    #[Test]
    public function onlyAnInactiveCodeTypeIsSwitchedOnAndReportedByKey(): void
    {
        $extras = new MemoryCatalogueExtras();
        $extras->activeTypes = ['CPT4' => false, 'HCPCS' => true, 'ICD10' => false];

        $report = self::seeder(new MemoryCodeStore(self::TYPES), $extras)->seed(null);

        $this->assertSame(['CPT4' => true, 'HCPCS' => true, 'ICD10' => true], $extras->activeTypes);
        $this->assertSame(Outcome::Applied, self::outcome($report, 'codes.activate.CPT4'));
        $this->assertSame(Outcome::AlreadyPresent, self::outcome($report, 'codes.activate.HCPCS'));
        $this->assertSame(Outcome::Applied, self::outcome($report, 'codes.activate.ICD10'));
        $this->assertArrayNotHasKey('VALUESET', $extras->activeTypes);
        $this->assertArrayNotHasKey('OID', $extras->activeTypes);
    }

    // ---- missingCodeCount ---------------------------------------------------------------------------------------

    #[Test]
    public function missingCodeCountIsReadOnlyAndCountsBandAndCatalogueCodes(): void
    {
        $inner = new MemoryCodeStore(self::TYPES);
        $inner->codes[1] = ['1b' => new CodeEntry('CPT4', '1B', 'x', '', null, ''), 'sa701b' => new CodeEntry('CPT4', 'SA701B', 'x', '', null, '')];
        $codes = new CountingCodeStore($inner);
        $seeder = self::seeder($codes, new MemoryCatalogueExtras());

        $this->assertSame(11 + 2120 + 23 - 2, $seeder->missingCodeCount());
        $this->assertSame(0, $codes->inserts, 'counting writes nothing');
        $this->assertSame(11 + 2120 + 23 - 2, $seeder->missingCodeCount(), 'and is repeatable');
        $seeder->seed(null);
        $this->assertSame(0, $seeder->missingCodeCount());
    }

    #[Test]
    public function missingCodeCountIgnoresACodeTypeTheSiteDoesNotHave(): void
    {
        $this->assertSame(11 + 2120, self::seeder(new MemoryCodeStore(['CPT4' => 1]), new MemoryCatalogueExtras())->missingCodeCount());
        $this->assertSame(23, self::seeder(new MemoryCodeStore(['HCPCS' => 2]), new MemoryCatalogueExtras())->missingCodeCount());
        $this->assertSame(0, self::seeder(new MemoryCodeStore([]), new MemoryCatalogueExtras())->missingCodeCount());
        $this->assertSame(11, self::seeder(new MemoryCodeStore(['CPT4' => 1]), null, false)->missingCodeCount());
    }
}
