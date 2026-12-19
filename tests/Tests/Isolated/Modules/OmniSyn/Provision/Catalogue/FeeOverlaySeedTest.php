<?php

/**
 * Plan scenario-fill-still-empty, criterion A4: DemoSeeder applies the fee overlay once, repairs a row whose fee is
 * missing, never changes a value that is already there, and a second run writes nothing. In-memory stores.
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
require_once __DIR__ . '/MemoryFeeOverlayStore.php';

use OpenEMR\Modules\OmniSyn\Provision\Catalogue\CatalogueDataset;
use OpenEMR\Modules\OmniSyn\Provision\Catalogue\CodeEntry;
use OpenEMR\Modules\OmniSyn\Provision\Catalogue\CodeLists;
use OpenEMR\Modules\OmniSyn\Provision\Catalogue\FeeOverlay;
use OpenEMR\Modules\OmniSyn\Provision\DemoPatientStore;
use OpenEMR\Modules\OmniSyn\Provision\DemoSeeder;
use OpenEMR\Modules\OmniSyn\Provision\Outcome;
use OpenEMR\Modules\OmniSyn\Provision\ProvisionReport;
use OpenEMR\Modules\OmniSyn\Provision\Step;
use OpenEMR\Modules\OmniSyn\Settings\SettingsRules;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeClock;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\InMemorySettingsRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class FeeOverlaySeedTest extends TestCase
{
    private const CPT4 = 1;
    private const TYPES = ['CPT4' => 1, 'HCPCS' => 2, 'ICD10' => 3];

    /** @var list<string> */
    private array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            @unlink($dir . '/fee_overlay.json');
            @rmdir($dir);
        }
        $this->tempDirs = [];
    }

    private function catalogueDir(): string
    {
        return dirname(__DIR__, 7) . '/interface/modules/custom_modules/oe-module-omnisyn/data/catalogue';
    }

    /**
     * @param list<array<string, string>> $rows
     */
    private function overlayDir(array $rows): string
    {
        $dir = sys_get_temp_dir() . '/omnisyn-overlay-' . bin2hex(random_bytes(6));
        mkdir($dir);
        file_put_contents($dir . '/fee_overlay.json', json_encode($rows, JSON_THROW_ON_ERROR));
        $this->tempDirs[] = $dir;
        return $dir;
    }

    private function seeder(MemoryCodeStore $codes, MemoryFeeOverlayStore $fees, ?string $overlayDir = null): DemoSeeder
    {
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
            new CodeLists(new CatalogueDataset($this->catalogueDir()), new MemoryCatalogueExtras()),
            null,
            $fees,
            new FeeOverlay($overlayDir ?? $this->catalogueDir()),
        );
    }

    /**
     * @return array<string, string> upper case code => fee, read from the real overlay file
     */
    private function realOverlay(): array
    {
        $fees = [];
        foreach ((new FeeOverlay($this->catalogueDir()))->entries() as $entry) {
            $fees[strtoupper($entry->code)] = $entry->fee;
        }
        return $fees;
    }

    private function fees(ProvisionReport $report): ?Outcome
    {
        return $report->outcome(Step::Demo, 'codes.fees');
    }

    #[Test]
    public function aFreshSeedWritesTheFeeAndAStandardPriceOfEveryOverlayCodeOnce(): void
    {
        $overlay = $this->realOverlay();
        $this->assertCount(9, $overlay);
        $codes = new MemoryCodeStore(self::TYPES);
        $store = new MemoryFeeOverlayStore($codes);

        $report = $this->seeder($codes, $store)->seed(null);

        $this->assertSame(Outcome::Applied, $this->fees($report));
        foreach ($overlay as $code => $fee) {
            $state = $store->stateOf($code, self::CPT4);
            $this->assertSame($fee, $state['fee'], $code);
            $this->assertTrue($state['price'], $code . ' has a standard price');
        }
        $feeWrites = array_values(array_filter($store->writes, static fn(array $w): bool => $w[0] === 'fee'));
        $this->assertCount(9, $feeWrites);
        $this->assertCount(9, array_unique(array_column($feeWrites, 1)), 'one write per code');
    }

    #[Test]
    public function aCodeThatAlreadyHasADumpFeeIsNeverWritten(): void
    {
        $codes = new MemoryCodeStore(self::TYPES);
        $store = new MemoryFeeOverlayStore($codes);
        $this->seeder($codes, $store)->seed(null);

        $this->assertSame(['fee' => '2200.00', 'price' => true, 'superbill' => 'omn_tosp'], $store->stateOf('SF701I', self::CPT4));
        $written = array_column($store->writes, 1);
        foreach (['SF701I', 'SF703C', 'SF702C', 'SF715C', 'SL808L'] as $code) {
            $this->assertNotContains($store->find($code, self::CPT4)?->codeId, $written, $code);
        }
        $this->assertSame(['fee' => null, 'price' => false, 'superbill' => ''], $store->stateOf('1B', self::CPT4), 'band codes stay unpriced');
    }

    #[Test]
    public function aSecondRunWritesNothingAndReportsAlreadyPresent(): void
    {
        $codes = new MemoryCodeStore(self::TYPES);
        $store = new MemoryFeeOverlayStore($codes);
        $seeder = $this->seeder($codes, $store);
        $seeder->seed(null);
        $before = $store->writes;
        $rows = $store->rows;

        $second = $seeder->seed(null);

        $this->assertSame(Outcome::AlreadyPresent, $this->fees($second));
        $this->assertSame($before, $store->writes);
        $this->assertSame($rows, $store->rows);
    }

    #[Test]
    public function aRowWithNoFeeIsRepairedOnTheNextRun(): void
    {
        $codes = new MemoryCodeStore(self::TYPES);
        $codes->codes[self::CPT4] = ['sa701b' => new CodeEntry('CPT4', 'SA701B', 'Admin text', '', null, '')];
        $store = new MemoryFeeOverlayStore($codes);

        $report = $this->seeder($codes, $store)->seed(null);

        $this->assertSame(Outcome::Applied, $this->fees($report));
        $this->assertSame('3600.00', $store->stateOf('SA701B', self::CPT4)['fee']);
        $this->assertTrue($store->stateOf('SA701B', self::CPT4)['price']);
        $this->assertSame('Admin text', $codes->codes[self::CPT4]['sa701b']->text, 'the row itself is not replaced');
    }

    #[Test]
    public function aFeeAnAdminSetIsKept(): void
    {
        $codes = new MemoryCodeStore(self::TYPES);
        $codes->codes[self::CPT4] = [
            'sa701b' => new CodeEntry('CPT4', 'SA701B', 'A', '', '99.00', ''),
            'sa702b' => new CodeEntry('CPT4', 'SA702B', 'B', '', null, ''),
            'sa706b' => new CodeEntry('CPT4', 'SA706B', 'C', '', '0.00', ''),
        ];
        $store = new MemoryFeeOverlayStore($codes);
        // SA702B: no fee on the code row but the admin gave it a standard price.
        $store->preset('SA702B', self::CPT4, null, true, '');

        $this->seeder($codes, $store)->seed(null);

        $this->assertSame('99.00', $store->stateOf('SA701B', self::CPT4)['fee']);
        $this->assertNull($store->stateOf('SA702B', self::CPT4)['fee']);
        $this->assertSame('0.00', $store->stateOf('SA706B', self::CPT4)['fee']);
        $feeWrites = array_column(array_filter($store->writes, static fn(array $w): bool => $w[0] === 'fee'), 1);
        foreach (['SA701B', 'SA702B', 'SA706B'] as $code) {
            $this->assertNotContains($store->find($code, self::CPT4)?->codeId, $feeWrites, $code);
        }
        $this->assertSame('1600.00', $this->realOverlay()['SA702B'], 'the overlay would have written another value');
    }

    #[Test]
    public function aMissingCodeTypeIsSkippedWithoutAWrite(): void
    {
        $codes = new MemoryCodeStore(['HCPCS' => 2]);
        $store = new MemoryFeeOverlayStore($codes);

        $report = $this->seeder($codes, $store)->seed(null);

        $this->assertSame(Outcome::Skipped, $this->fees($report));
        $this->assertSame([], $store->writes);
    }

    #[Test]
    public function aCodeThatDoesNotExistIsNotWritten(): void
    {
        $codes = new MemoryCodeStore(self::TYPES);
        $store = new MemoryFeeOverlayStore($codes);
        $dir = $this->overlayDir([['type' => 'CPT4', 'code' => 'NOPE-1', 'fee' => '12.50', 'source' => 'test']]);

        $report = $this->seeder($codes, $store, $dir)->seed(null);

        $this->assertSame(Outcome::AlreadyPresent, $this->fees($report));
        $this->assertSame([], $store->writes);
    }

    #[Test]
    public function theCategoryIsSetOnlyWhenTheRowHasNone(): void
    {
        $codes = new MemoryCodeStore(self::TYPES);
        $codes->codes[self::CPT4] = [
            'x-empty' => new CodeEntry('CPT4', 'X-EMPTY', 'T', '', null, ''),
            'x-mine' => new CodeEntry('CPT4', 'X-MINE', 'T', '', null, 'admin_cat'),
        ];
        $store = new MemoryFeeOverlayStore($codes);
        $dir = $this->overlayDir([
            ['type' => 'CPT4', 'code' => 'X-EMPTY', 'fee' => '10.00', 'superbill' => 'omn_tosp', 'source' => 'test'],
            ['type' => 'CPT4', 'code' => 'X-MINE', 'fee' => '20.00', 'superbill' => 'omn_tosp', 'source' => 'test'],
        ]);

        $this->seeder($codes, $store, $dir)->seed(null);

        $this->assertSame(['fee' => '10.00', 'price' => true, 'superbill' => 'omn_tosp'], $store->stateOf('X-EMPTY', self::CPT4));
        $this->assertSame(['fee' => '20.00', 'price' => true, 'superbill' => 'admin_cat'], $store->stateOf('X-MINE', self::CPT4));
    }

    #[Test]
    public function anAdminCategoryIsKeptEvenWhenThePriceIsAlreadyThere(): void
    {
        $codes = new MemoryCodeStore(self::TYPES);
        $codes->codes[self::CPT4] = ['x-mine' => new CodeEntry('CPT4', 'X-MINE', 'T', '', '5.00', 'admin_cat')];
        $store = new MemoryFeeOverlayStore($codes);
        $dir = $this->overlayDir([['type' => 'CPT4', 'code' => 'X-MINE', 'fee' => '20.00', 'superbill' => 'omn_tosp', 'source' => 'test']]);

        $report = $this->seeder($codes, $store, $dir)->seed(null);

        $this->assertSame(Outcome::AlreadyPresent, $this->fees($report));
        $this->assertSame([], $store->writes);
        $this->assertSame(['fee' => '5.00', 'price' => true, 'superbill' => 'admin_cat'], $store->stateOf('X-MINE', self::CPT4));
    }
}
