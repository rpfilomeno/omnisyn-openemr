<?php

/**
 * The code lists inside DemoSeeder (one insert-if-missing path for band codes and code lists) and the mapper's band
 * translation, with in-memory stores.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Provision\Catalogue;

require_once dirname(__DIR__, 2) . '/Support/autoload.php';
require_once __DIR__ . '/MemoryCodeStore.php';
require_once __DIR__ . '/MemoryCatalogueExtras.php';

use OpenEMR\Modules\OmniSyn\Mapping\BodyAllowList;
use OpenEMR\Modules\OmniSyn\Mapping\EncounterRefFactory;
use OpenEMR\Modules\OmniSyn\Mapping\FacilityTokenFactory;
use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetLine;
use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetMapper;
use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetSnapshot;
use OpenEMR\Modules\OmniSyn\Mapping\PatientTokenFactory;
use OpenEMR\Modules\OmniSyn\Mapping\TospBandResolver;
use OpenEMR\Modules\OmniSyn\Provision\Catalogue\CatalogueDataset;
use OpenEMR\Modules\OmniSyn\Provision\Catalogue\CatalogueSuperbill;
use OpenEMR\Modules\OmniSyn\Provision\Catalogue\CodeEntry;
use OpenEMR\Modules\OmniSyn\Provision\Catalogue\CodeLists;
use OpenEMR\Modules\OmniSyn\Provision\Catalogue\DiagnosisEntry;
use OpenEMR\Modules\OmniSyn\Provision\DemoPatients;
use OpenEMR\Modules\OmniSyn\Provision\DemoPatientStore;
use OpenEMR\Modules\OmniSyn\Provision\DemoSeeder;
use OpenEMR\Modules\OmniSyn\Provision\Outcome;
use OpenEMR\Modules\OmniSyn\Provision\ProvisionReport;
use OpenEMR\Modules\OmniSyn\Provision\Step;
use OpenEMR\Modules\OmniSyn\Settings\SettingsRules;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeClock;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\InMemorySettingsRepository;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Wire;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class CatalogueSeedTest extends TestCase
{
    private const ALL_TYPES = ['CPT4' => 1, 'HCPCS' => 2, 'ICD10' => 3];

    private function dataset(): CatalogueDataset
    {
        return new CatalogueDataset(dirname(__DIR__, 7) . '/interface/modules/custom_modules/oe-module-omnisyn/data/catalogue');
    }

    private function pricedCodes(): int
    {
        $dataset = $this->dataset();
        return count(array_filter([...$dataset->tosp(), ...$dataset->services()], static fn(CodeEntry $code): bool => $code->fee !== null));
    }

    private function seeder(MemoryCodeStore $codes, ?MemoryCatalogueExtras $extras): DemoSeeder
    {
        // No residency field: the patients part is skipped, only the codes are in play.
        $patients = new class implements DemoPatientStore {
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
        return new DemoSeeder(
            $codes,
            $patients,
            new InMemorySettingsRepository(),
            new SettingsRules(),
            new FakeClock(),
            $extras === null ? null : new CodeLists($this->dataset(), $extras),
        );
    }

    private function outcome(ProvisionReport $report, string $name): ?Outcome
    {
        return $report->outcome(Step::Demo, $name);
    }

    #[Test]
    public function aFirstRunAddsEverythingAndASecondRunAddsNothing(): void
    {
        $dataset = $this->dataset();
        $codes = new MemoryCodeStore(self::ALL_TYPES);
        $extras = new MemoryCatalogueExtras();
        $extras->activeTypes['CPT4'] = false;
        $seeder = $this->seeder($codes, $extras);

        $first = $seeder->seed(null);

        $this->assertCount(count(DemoPatients::CODES) + count($dataset->tosp()), $codes->codes[1]);
        $this->assertCount(count($dataset->services()), $codes->codes[2]);
        $this->assertCount(count($dataset->diagnoses()), $extras->diagnoses);
        $this->assertCount(count($dataset->superbill()), $extras->superbill);
        $this->assertCount($this->pricedCodes(), $extras->prices);
        foreach (['codes', 'codes.hcpcs', 'codes.prices', 'codes.icd10', 'codes.superbill', 'codes.activate.CPT4'] as $name) {
            $this->assertSame(Outcome::Applied, $this->outcome($first, $name), $name);
        }
        $this->assertSame(Outcome::AlreadyPresent, $this->outcome($first, 'codes.activate.HCPCS'));

        $second = $seeder->seed(null);

        $this->assertCount($this->pricedCodes(), $extras->prices);
        $this->assertCount(count(DemoPatients::CODES) + count($dataset->tosp()), $codes->codes[1]);
        foreach (['codes', 'codes.hcpcs', 'codes.prices', 'codes.icd10', 'codes.superbill', 'codes.activate.CPT4'] as $name) {
            $this->assertSame(Outcome::AlreadyPresent, $this->outcome($second, $name), $name);
        }
    }

    #[Test]
    public function theBandCodesKeepTheirTextAndAreSeededWithoutTheCodeLists(): void
    {
        $codes = new MemoryCodeStore(self::ALL_TYPES);
        $seeder = $this->seeder($codes, null);

        $this->assertSame(count(DemoPatients::CODES), $seeder->missingCodeCount());
        $report = $seeder->seed(null);

        $this->assertCount(count(DemoPatients::CODES), $codes->codes[1]);
        $this->assertSame('OmniSyn demo code 1B', $codes->codes[1]['1b']->text);
        $this->assertSame(Outcome::Applied, $this->outcome($report, 'codes'));
        $this->assertNull($this->outcome($report, 'codes.hcpcs'));
        $this->assertNull($this->outcome($report, 'codes.prices'));
        $this->assertSame(0, $seeder->missingCodeCount());
    }

    #[Test]
    public function theMissingCountCoversBandAndCatalogueCodesUnderTheTypesTheSiteHas(): void
    {
        $dataset = $this->dataset();
        $all = $this->seeder(new MemoryCodeStore(self::ALL_TYPES), new MemoryCatalogueExtras());
        $this->assertSame(count(DemoPatients::CODES) + count($dataset->tosp()) + count($dataset->services()), $all->missingCodeCount());

        $cpt4Only = $this->seeder(new MemoryCodeStore(['CPT4' => 1]), new MemoryCatalogueExtras());
        $this->assertSame(count(DemoPatients::CODES) + count($dataset->tosp()), $cpt4Only->missingCodeCount());
    }

    #[Test]
    public function anExistingRowIsNeverReplacedAndGetsNoSecondPrice(): void
    {
        $codes = new MemoryCodeStore(self::ALL_TYPES);
        $codes->codes[1] = ['sa701b' => new CodeEntry('CPT4', 'SA701B', 'Admin text', '', '1.23', '')];
        $extras = new MemoryCatalogueExtras();
        $extras->diagnoses['K80.20'] = new DiagnosisEntry('K8020', 'K80.20', 'Mine', 'Mine long');
        $extras->superbill['omn_tosp'] = new CatalogueSuperbill('omn_tosp', 'Mine', 5);

        $this->seeder($codes, $extras)->seed(null);

        $this->assertSame('Admin text', $codes->codes[1]['sa701b']->text);
        $this->assertSame('Mine', $extras->diagnoses['K80.20']->shortText);
        $this->assertSame('Mine', $extras->superbill['omn_tosp']->title);
        $this->assertCount(count(DemoPatients::CODES) + count($this->dataset()->tosp()), $codes->existingCodes(1));
        $this->assertCount($this->pricedCodes(), $extras->prices);
    }

    #[Test]
    public function aMissingCodeTypeOrDiagnosisTableIsSkippedAndTheRestIsStillSeeded(): void
    {
        $codes = new MemoryCodeStore(['HCPCS' => 2]);
        $extras = new MemoryCatalogueExtras(false);

        $report = $this->seeder($codes, $extras)->seed(null);

        $this->assertSame(Outcome::Skipped, $this->outcome($report, 'codes'));
        $this->assertSame(Outcome::Skipped, $this->outcome($report, 'codes.icd10'));
        $this->assertSame(Outcome::Skipped, $this->outcome($report, 'codes.activate.CPT4'));
        $this->assertSame(Outcome::Applied, $this->outcome($report, 'codes.hcpcs'));
        $this->assertArrayNotHasKey(1, $codes->codes);
        $this->assertSame([], $extras->diagnoses);
        $this->assertCount(count($this->dataset()->services()), $codes->codes[2]);
    }

    #[Test]
    public function aFailureWhileWritingPropagates(): void
    {
        $extras = new MemoryCatalogueExtras();
        $extras->failOnDiagnosis = true;
        $seeder = $this->seeder(new MemoryCodeStore(self::ALL_TYPES), $extras);

        $this->expectException(\RuntimeException::class);
        $seeder->seed(null);
    }

    /**
     * @param list<array{0: string, 1: string}> $lines
     * @return list<string>
     */
    private function tospCodes(array $lines, ?TospBandResolver $resolver): array
    {
        $built = [];
        foreach ($lines as [$type, $code]) {
            $built[] = new FeeSheetLine($type, $code, '', 1, '');
        }
        $mapper = new FeeSheetMapper(
            new PatientTokenFactory(Wire::FAKE_SALT, 'default', [7 => 'OEMR-0123456789abcdef01234567']),
            new EncounterRefFactory(Wire::FAKE_SALT, 'default'),
            new FacilityTokenFactory(Wire::FAKE_SALT, 'default'),
            new BodyAllowList(),
            ['CPT4'],
            $resolver,
        );
        $sent = $mapper->map(new FeeSheetSnapshot(7, 100, '2026-11-27', 5, $built))->body['tosp_codes'] ?? [];
        $this->assertIsArray($sent);
        $codes = [];
        foreach ($sent as $code) {
            $this->assertIsString($code);
            $codes[] = $code;
        }
        return $codes;
    }

    #[Test]
    public function aCatalogueProcedureLineIsSentAsItsBandAndEverythingElseIsSentUnchanged(): void
    {
        $resolver = new class implements TospBandResolver {
            public function bands(array $codes, array $codeTypes): array
            {
                return ['SA701B' => '3A', 'OSD-2B-POLYP' => '2B'];
            }
        };
        $lines = [['CPT4', 'SA701B'], ['CPT4', 'OSD-2B-POLYP'], ['CPT4', '1B'], ['CPT4', '99213'], ['HCPCS', 'OS-WI-CONS']];

        $this->assertSame(['3A', '2B', '1B', '99213'], $this->tospCodes($lines, $resolver));
        $this->assertSame(['SA701B', 'OSD-2B-POLYP', '1B', '99213'], $this->tospCodes($lines, null));
    }
}
