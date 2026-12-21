<?php

/**
 * Plan dropdown-diagnosis-description, criteria 1 and 2: the data-fill JSON of each dropdown option carries, for a
 * diagnosis code, the description the store holds for it, and an empty one when the store has none. The store is a
 * fake; the scenarios are read from the module's real data/demo_scenarios.json.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance;

require_once dirname(__DIR__) . '/Support/autoload.php';

use DOMDocument;
use DOMXPath;
use OpenEMR\Modules\OmniSyn\Demo\DemoScenarios;
use OpenEMR\Modules\OmniSyn\Demo\DemoScenarioSelector;
use OpenEMR\Modules\OmniSyn\Demo\DiagnosisDescriptions;
use OpenEMR\Modules\OmniSyn\Demo\PubpidReader;
use OpenEMR\Modules\OmniSyn\Demo\QueryUtilsDiagnosisDescriptions;
use OpenEMR\Modules\OmniSyn\Provision\Catalogue\CodeEntry;
use OpenEMR\Modules\OmniSyn\Provision\CodeStore;
use OpenEMR\Modules\OmniSyn\Provision\DemoPatients;
use OpenEMR\Modules\OmniSyn\Provision\DemoResetMode;
use OpenEMR\Modules\OmniSyn\Web\ResultPresenter;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Demo\CollectingLogger;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ToolbarTwig;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class DemoScenarioDiagnosisDescriptionTest extends TestCase
{
    private const FILE = __DIR__ . '/../../../../../../interface/modules/custom_modules/oe-module-omnisyn/data/demo_scenarios.json';

    /**
     * A fake store: describes only the types it is given a map for, like the real one describes only ICD10.
     *
     * @param array<string, string> $byCode ICD10 code => description
     */
    private static function store(array $byCode): DiagnosisDescriptions
    {
        return new class ($byCode) implements DiagnosisDescriptions {
            /** @param array<string, string> $byCode */
            public function __construct(private readonly array $byCode)
            {
            }

            public function describe(string $type, string $code): string
            {
                return $type === 'ICD10' ? ($this->byCode[$code] ?? '') : '';
            }
        };
    }

    /**
     * @return array<string, list<array{type: string, code: string, description: string}>> scenario id => fill codes
     */
    private static function fillCodes(DiagnosisDescriptions $store): array
    {
        $pubpids = DemoPatients::pubpids();
        $reader = new class ($pubpids) implements PubpidReader {
            /** @param list<string> $pubpids */
            public function __construct(private readonly array $pubpids)
            {
            }

            public function pubpid(int $pid): ?string
            {
                return $this->pubpids[$pid - 1] ?? null;
            }
        };
        $codes = new class implements CodeStore {
            public function typeId(string $typeKey): int
            {
                return 1;
            }

            public function exists(string $code, int $typeId): bool
            {
                return true;
            }

            public function existingCodes(int $typeId): array
            {
                return [];
            }

            public function insertEntry(CodeEntry $entry, int $typeId): int
            {
                return 0;
            }
        };
        $selector = new DemoScenarioSelector(
            DemoResetMode::On,
            DemoScenarios::fromFile(self::FILE, new CollectingLogger()),
            $reader,
            $codes,
            $store,
        );
        $scenarios = [];
        foreach (array_keys($pubpids) as $index) {
            foreach ($selector->forPatient($index + 1) as $scenario) {
                $scenarios[$scenario->id] = $scenario;
            }
        }
        self::assertNotSame([], $scenarios);

        // Through the real toolbar template: what the browser reads from the option attribute.
        $html = (new ResultPresenter(ToolbarTwig::env()))->toolbar(array_values($scenarios));
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
        libxml_clear_errors();
        $options = (new DOMXPath($dom))->query('//select[contains(@class,"omnisyn-demo-scenario")]/option[@data-fill]');
        self::assertNotFalse($options);
        self::assertSame(count($scenarios), $options->length);
        $out = [];
        foreach ($options as $option) {
            self::assertInstanceOf(\DOMElement::class, $option);
            $fill = json_decode($option->getAttribute('data-fill'), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($fill);
            self::assertIsString($fill['id']);
            self::assertIsArray($fill['codes']);
            /** @var list<array{type: string, code: string, description: string}> $fillCodes */
            $fillCodes = $fill['codes'];
            $out[$fill['id']] = $fillCodes;
        }
        return $out;
    }

    /**
     * @return list<array{string, string, string}> [scenario id, type, code] of the data file's codes
     */
    private static function fileCodes(): array
    {
        $raw = file_get_contents(self::FILE);
        self::assertIsString($raw);
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        $out = [];
        self::assertIsArray($data['scenarios'] ?? null);
        foreach ($data['scenarios'] as $scenario) {
            self::assertIsArray($scenario);
            self::assertIsString($scenario['id'] ?? null);
            self::assertIsArray($scenario['codes'] ?? null);
            foreach ($scenario['codes'] as $code) {
                self::assertIsArray($code);
                self::assertIsString($code['type'] ?? null);
                self::assertIsString($code['code'] ?? null);
                $out[] = [$scenario['id'], $code['type'], $code['code']];
            }
        }
        return $out;
    }

    #[Test]
    public function everyIcd10CodeCarriesTheStoredDescriptionAndOtherTypesCarryNone(): void
    {
        $descriptions = [];
        foreach (self::fileCodes() as [, $type, $code]) {
            if ($type === 'ICD10') {
                $descriptions[$code] = 'Stored text of ' . $code;
            }
        }
        self::assertArrayHasKey('K80.20', $descriptions, 'the data file holds the S33 diagnosis');
        $fills = self::fillCodes(self::store($descriptions));

        $icd = 0;
        foreach (self::fileCodes() as [$id, $type, $code]) {
            if (!isset($fills[$id])) {
                continue;
            }
            $matches = array_values(array_filter(
                $fills[$id],
                static fn(array $c): bool => $c['type'] === $type && $c['code'] === $code,
            ));
            self::assertCount(1, $matches, $id . ' ' . $type . '|' . $code . ' is in its fill once');
            if ($type === 'ICD10') {
                self::assertSame('Stored text of ' . $code, $matches[0]['description'], $id . ' ' . $code);
                $icd++;
            } else {
                self::assertSame('', $matches[0]['description'], $id . ' ' . $code . ' is not a diagnosis');
            }
        }
        self::assertGreaterThan(0, $icd);
        self::assertSame('Stored text of K80.20', array_values(array_filter(
            $fills['S33'],
            static fn(array $c): bool => $c['code'] === 'K80.20',
        ))[0]['description']);
    }

    #[Test]
    public function aCodeTheStoreDoesNotHoldGetsAnEmptyDescriptionAndRenderingDoesNotFail(): void
    {
        $fills = self::fillCodes(self::store([]));
        self::assertArrayHasKey('S33', $fills);
        foreach ($fills as $id => $codes) {
            foreach ($codes as $code) {
                self::assertSame('', $code['description'], $id . ' ' . $code['code']);
            }
        }
    }

    #[Test]
    public function aDescriptionWithMarkupAndQuotesSurvivesTheAttributeRoundTripUnchanged(): void
    {
        $hostile = '"><b>x</b> \'quoted\' & <script>alert(1)</script>';
        $fills = self::fillCodes(self::store(['K80.20' => $hostile]));
        $k80 = array_values(array_filter($fills['S33'], static fn(array $c): bool => $c['code'] === 'K80.20'));
        self::assertSame($hostile, $k80[0]['description']);
    }

    #[Test]
    public function theQueryUtilsStoreAnswersEmptyForNonDiagnosisTypesAndEmptyCodesWithoutTouchingTheDatabase(): void
    {
        $store = new QueryUtilsDiagnosisDescriptions(new CollectingLogger());
        self::assertSame('', $store->describe('CPT4', 'SA710B'));
        self::assertSame('', $store->describe('HCPCS', 'OS-POSTOP'));
        self::assertSame('', $store->describe('ICD10', ''));
    }
}
