<?php

/**
 * Plan demo-gross-fee-desync, criterion 8: the body sent to OmniSyn for a fee sheet posted with a scenario's lines is the
 * same whether the line prices are the scenario fees or the catalogue prices, carries no price or fee key, and keeps the
 * toolbar gross.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance;

require_once dirname(__DIR__) . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Mapping\BodyAllowList;
use OpenEMR\Modules\OmniSyn\Mapping\EncounterRefFactory;
use OpenEMR\Modules\OmniSyn\Mapping\FacilityTokenFactory;
use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetMapper;
use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetPostParser;
use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetSnapshot;
use OpenEMR\Modules\OmniSyn\Mapping\PatientTokenFactory;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Wire;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class DemoScenarioFeeBlindTest extends TestCase
{
    private const PID = 987654;
    private const ENCOUNTER = 555000111;

    /**
     * @param array<array-key, mixed> $bill
     * @return array<string, mixed>
     */
    private function body(array $bill, int $gross): array
    {
        $snapshot = new FeeSheetSnapshot(
            self::PID,
            self::ENCOUNTER,
            '2026-11-27',
            5,
            (new FeeSheetPostParser())->parse($bill),
            'DAY_SURGERY',
            'DAY_SURGERY',
            $gross,
        );
        $mapper = new FeeSheetMapper(
            new PatientTokenFactory(Wire::FAKE_SALT, 'default', [self::PID => 'OEMR-0123456789abcdef01234567']),
            new EncounterRefFactory(Wire::FAKE_SALT, 'default'),
            new FacilityTokenFactory(Wire::FAKE_SALT, 'default'),
            new BodyAllowList(),
            ['CPT4', 'HCPCS'],
        );
        return $mapper->map($snapshot)->body;
    }

    /**
     * @param array<array-key, mixed> $value
     * @return list<string>
     */
    private static function keys(array $value): array
    {
        $keys = [];
        foreach ($value as $key => $item) {
            $keys[] = (string) $key;
            if (is_array($item)) {
                $keys = [...$keys, ...self::keys($item)];
            }
        }
        return $keys;
    }

    #[Test]
    public function theBodyOfEveryFeeCarryingScenarioIsTheSameWithScenarioFeesAsWithCataloguePrices(): void
    {
        $path = dirname(__DIR__, 6) . '/interface/modules/custom_modules/oe-module-omnisyn/data/demo_scenarios.json';
        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);
        $list = $decoded['scenarios'] ?? [];
        $this->assertIsArray($list);
        $checked = 0;
        foreach ($list as $entry) {
            $this->assertIsArray($entry);
            $codes = $entry['codes'] ?? [];
            $this->assertIsArray($codes);
            $panel = is_array($entry['panel'] ?? null) ? $entry['panel'] : [];
            $hasFee = false;
            $scenarioBill = [];
            $catalogueBill = [];
            foreach ($codes as $n => $code) {
                $this->assertIsArray($code);
                $fee = isset($code['fee']) && is_string($code['fee']) ? $code['fee'] : '';
                $hasFee = $hasFee || $fee !== '';
                $line = ['code_type' => $code['type'], 'code' => $code['code'], 'units' => '1'];
                $scenarioBill[$n] = $line + ['price' => $fee !== '' ? $fee : '1.00', 'fee' => $fee !== '' ? $fee : '1.00'];
                $catalogueBill[$n] = $line + ['price' => '1.00', 'fee' => '1.00'];
            }
            if (!$hasFee) {
                continue;
            }
            $checked++;
            $grossText = $panel['gross'] ?? '0';
            $this->assertIsString($grossText);
            $gross = (int) $grossText;
            $id = $entry['id'] ?? '';
            $this->assertIsString($id);
            $with = $this->body($scenarioBill, $gross);
            $without = $this->body($catalogueBill, $gross);
            $this->assertSame($without, $with, $id);
            $this->assertSame($gross, $with['gross_sgd'], $id);
            $keys = self::keys($with);
            $this->assertNotContains('price', $keys);
            $this->assertNotContains('fee', $keys);
            $this->assertNotContains('fees', $keys);
        }
        $this->assertSame(17, $checked);
    }
}
