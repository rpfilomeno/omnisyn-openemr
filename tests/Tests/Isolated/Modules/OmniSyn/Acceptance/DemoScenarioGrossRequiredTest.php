<?php

/**
 * Plan omnisyn-require-gross, criterion 21: the module will not call OmniSyn without a gross amount, so every demo
 * scenario must fill a non-blank gross unless it is an oncology (claim type ONCOLOGY or scheme CDL) scenario. The list
 * is derived from the data file; a scenario added later is held to the same rule.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance;

require_once dirname(__DIR__) . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Web\ResultPresenter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class DemoScenarioGrossRequiredTest extends TestCase
{
    /**
     * @return array<string, array{id: string, claimType: string, scheme: string, gross: string}>
     */
    private static function scenarios(): array
    {
        $file = dirname(__DIR__, 6) . '/interface/modules/custom_modules/oe-module-omnisyn/data/demo_scenarios.json';
        $data = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        $list = $data['scenarios'] ?? null;
        self::assertIsArray($list);
        $out = [];
        foreach ($list as $entry) {
            self::assertIsArray($entry);
            $id = $entry['id'] ?? null;
            self::assertIsString($id);
            $panel = $entry['panel'] ?? [];
            $extra = $entry['extra'] ?? [];
            self::assertIsArray($panel);
            self::assertIsArray($extra);
            $claimType = $panel['claimType'] ?? '';
            $scheme = $extra['scheme'] ?? '';
            $gross = $panel['gross'] ?? '';
            $out[$id] = [
                'id' => $id,
                'claimType' => is_string($claimType) ? $claimType : '',
                'scheme' => is_string($scheme) ? $scheme : '',
                'gross' => is_string($gross) ? $gross : '',
            ];
        }
        return $out;
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function scenarioProvider(): iterable
    {
        foreach (array_keys(self::scenarios()) as $id) {
            yield $id => [$id];
        }
    }

    #[Test]
    public function theDataFileHasScenarios(): void
    {
        $this->assertNotSame([], self::scenarios());
        $this->assertArrayHasKey('S31', self::scenarios(), 'the oncology scenario is in the data');
        $this->assertArrayHasKey('S18', self::scenarios(), 'the blank-claim-type scenario is in the data');
    }

    #[Test]
    #[DataProvider('scenarioProvider')]
    public function everyScenarioFillsAGrossUnlessItIsExempt(string $id): void
    {
        $scenario = self::scenarios()[$id];
        $exempt = $scenario['claimType'] === 'ONCOLOGY' || $scenario['scheme'] === 'CDL';

        if ($exempt) {
            $this->assertContains($scenario['claimType'], ['', ...ResultPresenter::CLAIM_TYPES], $id . ' exempt scenario has a claim type the panel offers');
            $this->assertContains($scenario['scheme'], ['', 'CDMP', 'CDL'], $id . ' exempt scenario has a scheme the panel offers');
            $this->assertMatchesRegularExpression('/^(\\d+(\\.\\d+)?)?$/', trim($scenario['gross']), $id . ' exempt scenario has a blank gross or one the module accepts, never an unusable one');
            return;
        }
        $this->assertNotSame('', trim($scenario['gross']), $id . ' fills a gross, because the module will not call OmniSyn without one');
        $this->assertMatchesRegularExpression('/^\d+(\.\d+)?$/', $scenario['gross'], $id . ' gross is a number the module accepts');
    }

    #[Test]
    public function aBlankClaimTypeScenarioIsNotExemptAndKeepsItsGross(): void
    {
        $s18 = self::scenarios()['S18'] ?? null;
        $this->assertNotNull($s18);
        $this->assertSame('', $s18['claimType']);
        $this->assertSame('3800', $s18['gross']);
    }

    #[Test]
    public function theOncologyScenarioStillFillsItsGross(): void
    {
        $s31 = self::scenarios()['S31'] ?? null;
        $this->assertNotNull($s31);
        $this->assertSame('ONCOLOGY', $s31['claimType']);
        $this->assertSame('3500', $s31['gross'], 'oncology is exempt, but the scenario keeps the gross the engine ignores');
    }
}
