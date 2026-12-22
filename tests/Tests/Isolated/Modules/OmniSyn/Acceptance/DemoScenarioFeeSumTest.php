<?php

/**
 * Plan demo-gross-fee-desync, criteria 1 to 4 and 10 (data half): the fee-sheet total a scenario produces (line fee when the
 * scenario gives one, catalogue price otherwise, the fee overlay winning over tosp.json and services.json) equals the
 * scenario's Gross SGD, except for the pinned exception. Gross values and the catalogue files stay as they were.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class DemoScenarioFeeSumTest extends TestCase
{
    private const EXCEPTIONS = ['UNPRICED'];

    private const WITH_FEE = [
        'S05', 'S06', 'S08', 'S20', 'S23', 'S25', 'S28', 'S34', 'S35', 'S37', 'S38', 'S40', 'S43', 'S44', 'S45', 'S46', 'S48',
    ];

    private const CATALOGUE_SHA256 = [
        'tosp.json' => '2985bc0d03a656d5ceae98a84030aa30f1d2e443188ccf3a47e0559d373f2594',
        'services.json' => '35653f0406a8818c527fae08353a392fb28f11276d5c5c08fe74c62e6f253a7f',
        'fee_overlay.json' => '43ebdd81f1f4764b6f2fbb5239480256a77744f7f92874a5e33438947e380a6b',
        'manifest.json' => '882d4ca205e6a3035056dad8cec826f4dfc8fe8be8c8a55c3cd06da6bb30607a',
    ];

    private static function dataDir(): string
    {
        return dirname(__DIR__, 6) . '/interface/modules/custom_modules/oe-module-omnisyn/data';
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function load(string $path): array
    {
        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new \UnexpectedValueException('Expected a JSON object or list');
        }
        return $decoded;
    }

    /**
     * @return list<array{id: string, gross: string, codes: list<array{type: string, code: string, fee: ?string}>}>
     */
    private static function scenarios(): array
    {
        $out = [];
        $list = self::load(self::dataDir() . '/demo_scenarios.json')['scenarios'] ?? [];
        if (!is_array($list)) {
            throw new \UnexpectedValueException('scenarios must be a list');
        }
        foreach ($list as $entry) {
            if (!is_array($entry) || !is_string($entry['id'] ?? null) || !is_array($entry['codes'] ?? null)) {
                throw new \UnexpectedValueException('Bad scenario entry');
            }
            $panel = is_array($entry['panel'] ?? null) ? $entry['panel'] : [];
            $codes = [];
            foreach ($entry['codes'] as $code) {
                if (!is_array($code) || !is_string($code['type'] ?? null) || !is_string($code['code'] ?? null)) {
                    throw new \UnexpectedValueException('Bad code entry');
                }
                $fee = $code['fee'] ?? null;
                if ($fee !== null && !is_string($fee)) {
                    throw new \UnexpectedValueException('fee must be a string');
                }
                $codes[] = ['type' => $code['type'], 'code' => $code['code'], 'fee' => $fee];
            }
            $gross = $panel['gross'] ?? '';
            $out[] = ['id' => $entry['id'], 'gross' => is_string($gross) ? $gross : '', 'codes' => $codes];
        }
        return $out;
    }

    /**
     * The catalogue price of every code in cents; the overlay wins over tosp.json and services.json.
     *
     * @return array<string, int>
     */
    private static function catalogueCents(): array
    {
        $prices = [];
        foreach (['tosp.json', 'services.json', 'fee_overlay.json'] as $file) {
            foreach (self::load(self::dataDir() . '/catalogue/' . $file) as $row) {
                if (!is_array($row) || !is_string($row['code'] ?? null)) {
                    continue;
                }
                $fee = $row['fee'] ?? null;
                if (is_string($fee) && $fee !== '') {
                    $prices[$row['code']] = self::cents($fee);
                }
            }
        }
        return $prices;
    }

    private static function cents(string $decimal): int
    {
        $parts = explode('.', $decimal);
        return ((int) $parts[0]) * 100 + (int) str_pad(substr($parts[1] ?? '', 0, 2), 2, '0');
    }

    /**
     * @param array{id: string, gross: string, codes: list<array{type: string, code: string, fee: ?string}>} $scenario
     * @param array<string, int> $catalogue
     */
    private static function feeSheetTotal(array $scenario, array $catalogue): int
    {
        $total = 0;
        foreach ($scenario['codes'] as $code) {
            if ($code['type'] === 'ICD10') {
                continue;
            }
            $total += $code['fee'] !== null ? self::cents($code['fee']) : ($catalogue[$code['code']] ?? 0);
        }
        return $total;
    }

    #[Test]
    public function thereAreFiftyOneScenarios(): void
    {
        $this->assertCount(51, self::scenarios());
    }

    #[Test]
    public function everyScenarioFeeSheetTotalEqualsItsGrossExceptThePinnedException(): void
    {
        $catalogue = self::catalogueCents();
        $mismatched = [];
        foreach (self::scenarios() as $scenario) {
            $this->assertNotSame('', $scenario['gross'], $scenario['id'] . ' has a gross');
            if (self::feeSheetTotal($scenario, $catalogue) !== self::cents($scenario['gross'])) {
                $mismatched[] = $scenario['id'];
            }
        }
        $this->assertSame(self::EXCEPTIONS, $mismatched);
    }

    #[Test]
    public function theUnpricedScenarioStaysUnpriced(): void
    {
        $catalogue = self::catalogueCents();
        foreach (self::scenarios() as $scenario) {
            if ($scenario['id'] !== 'UNPRICED') {
                continue;
            }
            $this->assertSame('SITE-LOCAL-1', $scenario['codes'][0]['code']);
            $this->assertArrayNotHasKey('SITE-LOCAL-1', $catalogue);
            foreach ($scenario['codes'] as $code) {
                $this->assertNull($code['fee'], 'UNPRICED carries no fee');
            }
            $this->assertSame(0, self::feeSheetTotal($scenario, $catalogue));
            $this->assertSame(480000, self::cents($scenario['gross']));
            return;
        }
        $this->fail('UNPRICED scenario missing');
    }

    #[Test]
    public function theScenariosCarryingAFeeArePinned(): void
    {
        $with = [];
        foreach (self::scenarios() as $scenario) {
            foreach ($scenario['codes'] as $code) {
                if ($code['fee'] !== null) {
                    $with[] = $scenario['id'];
                    break;
                }
            }
        }
        sort($with);
        $expected = self::WITH_FEE;
        sort($expected);
        $this->assertSame($expected, $with);
    }

    #[Test]
    public function aScenarioWhoseCatalogueSumAlreadyEqualsItsGrossCarriesNoFee(): void
    {
        $catalogue = self::catalogueCents();
        $matching = 0;
        foreach (self::scenarios() as $scenario) {
            $bare = $scenario;
            $bare['codes'] = array_map(static fn(array $c): array => ['type' => $c['type'], 'code' => $c['code'], 'fee' => null], $scenario['codes']);
            if (self::feeSheetTotal($bare, $catalogue) !== self::cents($scenario['gross'])) {
                continue;
            }
            $matching++;
            foreach ($scenario['codes'] as $code) {
                $this->assertNull($code['fee'], $scenario['id'] . ' already matches and needs no fee');
            }
        }
        $this->assertSame(33, $matching);
    }

    #[Test]
    public function everyFeeIsAPlainPositiveDecimal(): void
    {
        $seen = 0;
        foreach (self::scenarios() as $scenario) {
            foreach ($scenario['codes'] as $code) {
                if ($code['fee'] === null) {
                    continue;
                }
                $seen++;
                $this->assertMatchesRegularExpression('/^\d+(\.\d{1,2})?$/', $code['fee'], $scenario['id']);
                $this->assertGreaterThan(0, self::cents($code['fee']), $scenario['id']);
            }
        }
        $this->assertGreaterThanOrEqual(17, $seen);
    }

    #[Test]
    public function aSingleCodeScenarioFeeEqualsItsGross(): void
    {
        $checked = [];
        foreach (self::scenarios() as $scenario) {
            if (!in_array($scenario['id'], self::WITH_FEE, true) || $scenario['id'] === 'S28') {
                continue;
            }
            $this->assertCount(1, $scenario['codes'], $scenario['id']);
            $this->assertNotNull($scenario['codes'][0]['fee'], $scenario['id']);
            $this->assertSame(self::cents($scenario['gross']), self::cents($scenario['codes'][0]['fee']), $scenario['id']);
            $checked[] = $scenario['id'];
        }
        $this->assertCount(16, $checked);
    }

    #[Test]
    public function theS28SplitSumsToFourThousandTwoHundredWithTheCataloguePriceOnSa710b(): void
    {
        $catalogue = self::catalogueCents();
        foreach (self::scenarios() as $scenario) {
            if ($scenario['id'] !== 'S28') {
                continue;
            }
            $this->assertSame(420000, self::cents($scenario['gross']));
            $byCode = [];
            foreach ($scenario['codes'] as $code) {
                $byCode[$code['code']] = $code;
            }
            $codes = array_keys($byCode);
            sort($codes);
            $this->assertSame(['OSD-2B-POLYP', 'SA710B'], $codes);
            $this->assertNull($byCode['SA710B']['fee'], 'SA710B keeps the catalogue price');
            $this->assertNotNull($byCode['OSD-2B-POLYP']['fee']);
            $this->assertSame(220000, $catalogue['SA710B']);
            $this->assertSame(
                420000 - $catalogue['SA710B'],
                self::cents((string) $byCode['OSD-2B-POLYP']['fee']),
            );
            $this->assertSame(420000, self::feeSheetTotal($scenario, $catalogue));
            return;
        }
        $this->fail('S28 missing');
    }

    #[Test]
    public function theCatalogueFilesAreByteIdenticalToTheBranchBase(): void
    {
        foreach (self::CATALOGUE_SHA256 as $file => $sha) {
            $this->assertSame($sha, hash_file('sha256', self::dataDir() . '/catalogue/' . $file), $file);
        }
    }
}
