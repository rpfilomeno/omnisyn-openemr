<?php

/**
 * Plan scenario-fill-still-empty, criteria A1 to A3 and A6: the fee overlay prices every code a demo scenario adds, never
 * touches a dump fee, leaves the dump-derived files and the scenario values as they were on master.
 *
 * The fee table below is the plan's contract (section 2); a failing row is a finding, never a reason to edit the row.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Provision\Catalogue;

require_once dirname(__DIR__, 2) . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Provision\Catalogue\CatalogueDataset;
use OpenEMR\Modules\OmniSyn\Provision\Catalogue\CodeEntry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class FeeOverlayDataTest extends TestCase
{
    private const MODULE = '/interface/modules/custom_modules/oe-module-omnisyn';

    /** The plan's proposed fees (section 2), code => fee. */
    private const CONTRACT = [
        'SA710B' => '2200.00',
        'SA702B' => '1600.00',
        'SA706B' => '1200.00',
        'SA701B' => '3600.00',
        'SA704B' => '210.00',
        'SA705B' => '5500.00',
        'SA711B' => '4000.00',
        'SA702R' => '3800.00',
        'SA804B' => '22000.00',
    ];

    /** The scenario code that is made by an admin and stays unpriced. */
    private const UNPRICED_CODE = 'SITE-LOCAL-1';

    /** sha256 of the dump-derived files as they are on master (computed before the overlay work). */
    private const FILE_SHA256 = [
        'icd10.json' => '5f88b1e418949f3bffed14e6e249314cbced26d33ba282358c1e40cd1ff3c465',
        'manifest.json' => '882d4ca205e6a3035056dad8cec826f4dfc8fe8be8c8a55c3cd06da6bb30607a',
        'services.json' => '35653f0406a8818c527fae08353a392fb28f11276d5c5c08fe74c62e6f253a7f',
        'superbill.json' => '75101312cd54011e784c4b3ba32697b1bf9f86947c2ca6a1d8cab9f283252044',
        'tosp.json' => '2985bc0d03a656d5ceae98a84030aa30f1d2e443188ccf3a47e0559d373f2594',
    ];

    private function root(): string
    {
        return dirname(__DIR__, 7) . self::MODULE;
    }

    private function dataset(): CatalogueDataset
    {
        return new CatalogueDataset($this->root() . '/data/catalogue');
    }

    /**
     * @return array<mixed>
     */
    private function json(string $path): array
    {
        $text = file_get_contents($path);
        $this->assertIsString($text, $path);
        $data = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($data, $path);
        return $data;
    }

    /**
     * @return array<mixed>
     */
    private function arrayOf(mixed $value): array
    {
        $this->assertIsArray($value);
        return $value;
    }

    private function stringOf(mixed $value): string
    {
        $this->assertIsString($value);
        return $value;
    }

    /**
     * @return array<string, mixed>
     */
    private function keyed(mixed $value): array
    {
        $keyed = [];
        foreach ($this->arrayOf($value) as $key => $item) {
            $keyed[(string) $key] = $item;
        }
        return $keyed;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function overlay(): array
    {
        $path = $this->root() . '/data/catalogue/fee_overlay.json';
        $this->assertFileExists($path);
        $data = $this->json($path);
        foreach (['entries', 'fees', 'overlay', 'codes'] as $wrapper) {
            if (isset($data[$wrapper]) && is_array($data[$wrapper])) {
                $data = $data[$wrapper];
                break;
            }
        }
        $rows = [];
        foreach ($data as $row) {
            $rows[] = $this->keyed($row);
        }
        return $rows;
    }

    /**
     * @return array<string, CodeEntry> upper case code => dump row (a code is unique across the two files)
     */
    private function dumpRows(): array
    {
        $rows = [];
        foreach ([...$this->dataset()->tosp(), ...$this->dataset()->services()] as $entry) {
            $rows[strtoupper($entry->code)] = $entry;
        }
        return $rows;
    }

    /**
     * @return array<string, string> upper case code => overlay fee
     */
    private function overlayFees(): array
    {
        $fees = [];
        foreach ($this->overlay() as $row) {
            $this->assertIsString($row['code'] ?? null);
            $this->assertIsString($row['fee'] ?? null);
            $fees[strtoupper($row['code'])] = $row['fee'];
        }
        return $fees;
    }

    /**
     * @return list<array{id: string, codes: list<string>, gross: string}>
     */
    private function scenarios(): array
    {
        $scenarios = [];
        foreach ($this->arrayOf($this->json($this->root() . '/data/demo_scenarios.json')['scenarios'] ?? null) as $item) {
            $scenario = $this->keyed($item);
            $codes = [];
            foreach ($this->arrayOf($scenario['codes'] ?? null) as $lineItem) {
                $line = $this->keyed($lineItem);
                // A diagnosis line is not a billed procedure and carries no fee.
                if ($line['type'] === 'ICD10') {
                    continue;
                }
                $codes[] = $this->stringOf($line['code'] ?? null);
            }
            $panel = $this->keyed($scenario['panel'] ?? null);
            $scenarios[] = ['id' => $this->stringOf($scenario['id'] ?? null), 'codes' => $codes, 'gross' => $this->stringOf($panel['gross'] ?? null)];
        }
        return $scenarios;
    }

    /**
     * The fee the fee sheet would show for a code once seeded: the dump fee, else the overlay fee.
     */
    private function seededFee(string $code): ?string
    {
        $dump = $this->dumpRows()[strtoupper($code)] ?? null;
        if ($dump?->fee !== null) {
            return $dump->fee;
        }
        return $this->overlayFees()[strtoupper($code)] ?? null;
    }

    #[Test]
    public function everyCodeAScenarioAddsHasAPositiveTwoDecimalFee(): void
    {
        $checked = 0;
        foreach ($this->scenarios() as $scenario) {
            foreach ($scenario['codes'] as $code) {
                if ($code === self::UNPRICED_CODE) {
                    continue;
                }
                $fee = $this->seededFee($code);
                $this->assertNotNull($fee, $scenario['id'] . ' ' . $code . ' has no fee');
                $this->assertMatchesRegularExpression('/^\d+\.\d{2}$/', $fee, $scenario['id'] . ' ' . $code);
                $this->assertGreaterThan(0.0, (float) $fee, $scenario['id'] . ' ' . $code);
                $checked++;
            }
        }
        $this->assertGreaterThan(40, $checked);
    }

    #[Test]
    public function theSiteLocalCodeStaysUnpriced(): void
    {
        $this->assertNull($this->dumpRows()[self::UNPRICED_CODE] ?? null);
        $this->assertArrayNotHasKey(self::UNPRICED_CODE, $this->overlayFees());
        $this->assertNull($this->seededFee(self::UNPRICED_CODE));
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function contractProvider(): array
    {
        $rows = [];
        foreach (self::CONTRACT as $code => $fee) {
            $rows[$code] = [$code, $fee];
        }
        return $rows;
    }

    #[Test]
    #[DataProvider('contractProvider')]
    public function theOverlayCarriesThePlannedFee(string $code, string $fee): void
    {
        $this->assertSame($fee, $this->overlayFees()[$code] ?? null);
    }

    #[Test]
    public function theOverlayHoldsExactlyThePlannedCodes(): void
    {
        $fees = $this->overlayFees();
        ksort($fees);
        $expected = self::CONTRACT;
        ksort($expected);
        $this->assertSame($expected, $fees);
    }

    #[Test]
    public function theOverlayNeverTouchesACodeThatAlreadyHasADumpFee(): void
    {
        $dump = $this->dumpRows();
        $seen = [];
        foreach ($this->overlay() as $row) {
            $code = strtoupper($this->stringOf($row['code'] ?? null));
            $this->assertArrayHasKey($code, $dump, $code . ' is not in tosp.json or services.json');
            $this->assertNull($dump[$code]->fee, $code . ' already has a dump fee');
            $this->assertArrayNotHasKey($code, $seen, $code . ' is listed twice');
            $seen[$code] = true;
        }
    }

    #[Test]
    public function everyOverlayEntryIsWellFormed(): void
    {
        $dump = $this->dumpRows();
        foreach ($this->overlay() as $row) {
            $code = $this->stringOf($row['code'] ?? null);
            $this->assertIsString($row['type'] ?? null, $code);
            $this->assertSame($dump[strtoupper($code)]->typeKey ?? null, $row['type'], $code . ' type');
            $this->assertIsString($row['fee'] ?? null, $code);
            $this->assertMatchesRegularExpression('/^\d+(\.\d{1,2})?$/', $row['fee'], $code);
            $this->assertGreaterThan(0.0, (float) $row['fee'], $code);
            $this->assertIsString($row['source'] ?? null, $code);
            $this->assertNotSame('', trim($row['source']), $code . ' source');
            if (array_key_exists('superbill', $row)) {
                $this->assertIsString($row['superbill'], $code);
            }
        }
    }

    #[Test]
    public function theDumpDerivedFilesAreUnchanged(): void
    {
        foreach (self::FILE_SHA256 as $file => $sha) {
            $this->assertSame($sha, hash_file('sha256', $this->root() . '/data/catalogue/' . $file), $file);
        }
    }

    #[Test]
    public function theManifestKeepsItsCountsAndSourceHash(): void
    {
        $manifest = $this->json($this->root() . '/data/catalogue/manifest.json');
        $this->assertSame('a1da5b7a30a0e2701bd01496b2a31cac84924bb319450df0cf35121afbac67e7', $manifest['source_sha256']);
        $this->assertSame(['tosp' => 2120, 'services' => 23, 'icd10' => 50, 'superbill' => 2, 'prices' => 41], $manifest['counts']);
        $dataset = $this->dataset();
        $priced = array_filter([...$dataset->tosp(), ...$dataset->services()], static fn(CodeEntry $c): bool => $c->fee !== null);
        $this->assertCount(41, $priced);
    }

    #[Test]
    public function everyScenarioGrossAndExpectedBlockIsAsOnMaster(): void
    {
        // Hashed in id order: reordering the data file (S09 and S11 of SYN-P03 swapped to match the capture order of
        // steps 45 and 46) changes the file-order hash de2a617b... but not one gross value. Both orders were shown to
        // give the values below: the old file (git HEAD before the swap) and the new file hash to fa011e31... sorted by id.
        $byId = [];
        foreach ($this->scenarios() as $scenario) {
            $byId[$scenario['id']] = $scenario['gross'];
        }
        ksort($byId);
        $gross = '';
        foreach ($byId as $id => $value) {
            $gross .= $id . '=' . $value . "\n";
        }
        $this->assertCount(51, $this->scenarios());
        $this->assertCount(51, $byId);
        $this->assertSame('fa011e31cdf518e3af4561ebd0bbc8e000338a60b772af0670cdc01adfa8b580', hash('sha256', $gross), 'gross values');

        $expected = [];
        foreach ($this->arrayOf($this->json(dirname(__DIR__, 7) . '/docs/omnisyn/walkthrough/capture/scenarios.json')['steps'] ?? null) as $step) {
            if (is_array($step) && array_key_exists('expected', $step)) {
                $expected[] = [$step['id'], $step['expected']];
            }
        }
        // PR #28 (419bfc2e7d..954df3913d) turned 27 dropdown-only scenarios into capture steps 41-67, each with an
        // expected block: 25 + 27 = 52. The pairs of the 25 steps that existed before keep the original pin (shown
        // unchanged against `git show 419bfc2e7d^:docs/omnisyn/walkthrough/capture/scenarios.json`), so no earlier
        // expectation was altered; the pin of all 52 pairs then guards the new ones against later edits.
        $added = [
            'S04', 'S05', 'S06', 'S07', 'S09', 'S11', 'S13', 'S14', 'S15', 'S16', 'S17', 'S19', 'S20', 'S21', 'S23', 'S24',
            'S27', 'S28', 'S29', 'S30', 'S32', 'S42', 'S43', 'S45', 'S46', 'S47', 'S48',
        ];
        $earlier = array_values(array_filter($expected, static fn(array $pair): bool => !in_array($pair[0], $added, true)));
        $this->assertCount(25, $earlier);
        // The hash covers the [id, expected] pairs of the walkthrough steps in capture/scenarios.json. The 2026-12-19
        // recapture (PR #25, the panel now prints the error codes) revised the expected error codes of S03, S31, S36,
        // S37 and S40; nothing else in the expected blocks changed since it was first pinned.
        $this->assertSame('e4044e85fa458d68fe0f418694ccb8326c4c9443214e9e80b905393b07e5cd68', hash('sha256', json_encode($earlier, JSON_THROW_ON_ERROR)), 'expected blocks of the 25 earlier steps');
        $this->assertCount(52, $expected);
        $this->assertSame('adac13f7f936ea747302d46fd9df874baf33e65add6a64713dece74695f34f04', hash('sha256', json_encode($expected, JSON_THROW_ON_ERROR)), 'expected blocks of all 52 steps');
    }

    #[Test]
    public function scenariosThreeAndTwentyOneHaveALineSumEqualToTheirGross(): void
    {
        foreach (['S03', 'S21'] as $id) {
            foreach ($this->scenarios() as $scenario) {
                if ($scenario['id'] !== $id) {
                    continue;
                }
                $sum = 0;
                foreach ($scenario['codes'] as $code) {
                    $sum += (int) round(100 * (float) $this->seededFee($code));
                }
                $this->assertSame((int) round(100 * (float) $scenario['gross']), $sum, $id);
            }
        }
    }
}
