<?php

/**
 * The shipped code list data against values read independently from the source dump, and the converter's behaviour.
 *
 * The fixture ../fixtures/dump_spot_rows.json was produced by a separate parser straight from the dump
 * (sha256 a1da5b7a...): every priced code, the named spot rows and every 50th row of the code file, all 50 diagnoses.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance;

require_once dirname(__DIR__) . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Mapping\TospBand;
use OpenEMR\Modules\OmniSyn\Provision\Catalogue\Build\CatalogueBuilder;
use OpenEMR\Modules\OmniSyn\Provision\Catalogue\CatalogueDataset;
use OpenEMR\Modules\OmniSyn\Provision\Catalogue\CodeEntry;
use OpenEMR\Modules\OmniSyn\Provision\DemoPatients;
use OpenEMR\Modules\OmniSyn\Provision\EnvVar;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class CodeListDataAcceptanceTest extends TestCase
{
    private const SHA256 = 'a1da5b7a30a0e2701bd01496b2a31cac84924bb319450df0cf35121afbac67e7';

    private static function moduleDir(): string
    {
        return dirname(__DIR__, 6) . '/interface/modules/custom_modules/oe-module-omnisyn';
    }

    private static function dataDir(): string
    {
        return self::moduleDir() . '/data/catalogue';
    }

    /**
     * @return array<string, mixed>
     */
    private static function fixture(): array
    {
        $decoded = json_decode((string) file_get_contents(dirname(__DIR__) . '/fixtures/dump_spot_rows.json'), true, 16, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        $typed = [];
        foreach ($decoded as $key => $value) {
            $typed[(string) $key] = $value;
        }
        return $typed;
    }

    /**
     * @return array<string, CodeEntry> by code
     */
    private static function entriesByCode(): array
    {
        $dataset = new CatalogueDataset(self::dataDir());
        $out = [];
        foreach ([...$dataset->tosp(), ...$dataset->services()] as $entry) {
            $out[$entry->code] = $entry;
        }
        return $out;
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function fixtureList(string $key): array
    {
        $value = self::fixture()[$key] ?? null;
        self::assertIsArray($value);
        return $value;
    }

    private static function asInt(mixed $value): int
    {
        self::assertIsInt($value);
        return $value;
    }

    #[Test]
    public function theRowCountsEqualTheCountsOfTheDump(): void
    {
        $dataset = new CatalogueDataset(self::dataDir());
        $counts = self::fixtureList('counts');
        $this->assertCount(self::asInt($counts['cpt4']), $dataset->tosp());
        $this->assertCount(2120, $dataset->tosp());
        $this->assertCount(23, $dataset->services());
        $this->assertCount(50, $dataset->diagnoses());
        $this->assertCount(2, $dataset->superbill());
        $priced = array_filter([...$dataset->tosp(), ...$dataset->services()], static fn(CodeEntry $entry): bool => $entry->fee !== null);
        $this->assertCount(41, $priced);
        foreach ($dataset->tosp() as $entry) {
            $this->assertSame('CPT4', $entry->typeKey);
        }
        foreach ($dataset->services() as $entry) {
            $this->assertSame('HCPCS', $entry->typeKey);
        }
    }

    #[Test]
    public function theManifestHoldsTheDumpChecksumAndTheDumpCounts(): void
    {
        $manifest = json_decode((string) file_get_contents(self::dataDir() . '/manifest.json'), true, 8, JSON_THROW_ON_ERROR);
        $this->assertIsArray($manifest);
        $this->assertSame(self::SHA256, $manifest['source_sha256']);
        $this->assertSame('OmniSyn_OpenEMR_Codes.sql', $manifest['source_file']);
        $this->assertSame(['tosp' => 2120, 'services' => 23, 'icd10' => 50, 'superbill' => 2, 'prices' => 41], $manifest['counts']);
    }

    #[Test]
    public function everySpotRowEqualsTheDumpRowValueForValue(): void
    {
        $entries = self::entriesByCode();
        $rows = self::fixtureList('codes');
        $this->assertGreaterThanOrEqual(60, count($rows));
        foreach ($rows as $row) {
            $this->assertIsArray($row);
            $code = $row['code'];
            $this->assertIsString($code);
            $this->assertArrayHasKey($code, $entries, $code);
            $entry = $entries[$code];
            $this->assertSame($row['type'], $entry->typeKey, $code . ' type');
            $this->assertSame($row['text'], $entry->text, $code . ' text');
            $this->assertSame($row['short'], $entry->shortText, $code . ' short text');
            $this->assertSame($row['fee'], $entry->fee, $code . ' fee');
            $this->assertSame($row['superbill'], $entry->superbill, $code . ' superbill');
        }
    }

    #[Test]
    public function theNamedSpotRowsHaveTheDumpValues(): void
    {
        $entries = self::entriesByCode();
        $this->assertStringStartsWith('[3A] BREAST, DUCTAL LESIONS', $entries['SA701B']->text);
        $this->assertSame('TOSP 3A', $entries['SA701B']->shortText);
        $this->assertNull($entries['SA701B']->fee);
        $this->assertSame('6200.00', $entries['OSD-2B-POLYP']->fee);
        $this->assertSame('omn_tosp', $entries['OSD-2B-POLYP']->superbill);
        $this->assertSame('2000.00', $entries['OS-ONC-PEMB']->fee);
        $this->assertSame('5000.00', $entries['OS-WI-PROC']->fee);
        $this->assertSame('250.00', $entries['OS-WI-CONS']->fee);
        $this->assertSame('omn_svc', $entries['OS-WI-CONS']->superbill);
        $osd = array_values(array_filter(array_keys($entries), static fn(string $code): bool => str_starts_with($code, 'OSD-')));
        sort($osd);
        $this->assertSame(['OSD-1C-SCRCOL', 'OSD-2B-POLYP', 'OSD-2B-UMBH', 'OSD-3B-KNEESCOPE', 'OSD-MSP-SKIN'], $osd);
    }

    #[Test]
    public function everyDiagnosisEqualsTheDumpRow(): void
    {
        $dataset = new CatalogueDataset(self::dataDir());
        $byFormatted = [];
        foreach ($dataset->diagnoses() as $diagnosis) {
            $byFormatted[$diagnosis->formattedCode] = $diagnosis;
        }
        $expected = self::fixtureList('diagnoses');
        $this->assertCount(50, $expected);
        $this->assertCount(50, $byFormatted);
        foreach ($expected as $row) {
            $this->assertIsArray($row);
            $formatted = $row['formatted'];
            $this->assertIsString($formatted);
            $this->assertArrayHasKey($formatted, $byFormatted);
            $this->assertSame($row['dx'], $byFormatted[$formatted]->dxCode, $formatted);
            $this->assertSame($row['short'], $byFormatted[$formatted]->shortText, $formatted);
            $this->assertSame($row['long'], $byFormatted[$formatted]->longText, $formatted);
        }
        $this->assertSame('K8020', $byFormatted['K80.20']->dxCode);
        $this->assertSame('Calculus of gallbladder w/o cholecystitis w/o obstruction', $byFormatted['K80.20']->shortText);
    }

    #[Test]
    public function theSuperbillCategoriesHaveTheDumpTitlesAndSequence(): void
    {
        $options = [];
        foreach ((new CatalogueDataset(self::dataDir()))->superbill() as $option) {
            $options[$option->optionId] = [$option->title, $option->sequence];
        }
        ksort($options);
        $this->assertSame(
            ['omn_svc' => ['OmniSyn - outpatient service codes', 91], 'omn_tosp' => ['OmniSyn - surgical (TOSP) scenario codes', 90]],
            $options
        );
    }

    #[Test]
    public function theBandSetIsExactlyTheBandsOfTheDumpAndEveryProcedureNamesOne(): void
    {
        $vocabulary = TospBand::load(self::dataDir() . '/manifest.json');
        $this->assertSame(self::fixtureList('bands'), $vocabulary->bands);
        $bandOf = self::fixtureList('band_of');
        $entries = self::entriesByCode();
        foreach ($bandOf as $code => $band) {
            $this->assertSame($band, $vocabulary->fromShortText($entries[(string) $code]->shortText), (string) $code);
        }
        foreach ((new CatalogueDataset(self::dataDir()))->services() as $service) {
            $this->assertNull($vocabulary->fromShortText($service->shortText), $service->code . ' is not a TOSP code');
        }
    }

    #[Test]
    public function theManifestBandsAreExactlyTheBandsOfTheShortTextsInTheProcedureFileAndTheReadmeExists(): void
    {
        $manifest = json_decode((string) file_get_contents(self::dataDir() . '/manifest.json'), true, 8, JSON_THROW_ON_ERROR);
        $this->assertIsArray($manifest);
        $listed = $manifest['bands'] ?? null;
        $this->assertIsArray($listed);
        $found = [];
        foreach (self::entriesByCode() as $entry) {
            if (str_starts_with($entry->shortText, 'TOSP ')) {
                $found[substr($entry->shortText, 5)] = true;
            }
        }
        $expected = array_map(strval(...), array_keys($found));
        sort($expected);
        $sorted = $listed;
        sort($sorted);
        $this->assertSame($expected, $sorted);
        $this->assertSame(self::fixtureList('bands'), $listed, 'and they equal the bands read from the dump');
        $this->assertFileExists(self::dataDir() . '/README.md');
        $this->assertNotSame('', trim((string) file_get_contents(self::dataDir() . '/README.md')));
    }

    #[Test]
    public function theElevenBandCodesAreTheDemoBandsAndNoCatalogueCodeCollidesWithOne(): void
    {
        $this->assertSame(self::fixtureList('band_codes'), DemoPatients::CODES);
        $upper = array_map(strtoupper(...), array_keys(self::entriesByCode()));
        $this->assertSame([], array_values(array_intersect($upper, DemoPatients::CODES)));
        $this->assertCount(2143, array_unique($upper), 'codes are unique ignoring case');
    }

    #[Test]
    public function noValueSetDataAndNoSeedCodesVariableExistAnywhereInTheModule(): void
    {
        foreach (['tosp.json', 'services.json', 'icd10.json', 'superbill.json', 'manifest.json'] as $file) {
            $this->assertStringNotContainsStringIgnoringCase('valueset', (string) file_get_contents(self::dataDir() . '/' . $file), $file);
        }
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::moduleDir() . '/src', \FilesystemIterator::SKIP_DOTS));
        $php = 0;
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $php++;
            $this->assertStringNotContainsString('SEED_CODES', (string) file_get_contents($file->getPathname()), $file->getPathname());
        }
        $this->assertGreaterThan(50, $php);
        foreach (EnvVar::cases() as $case) {
            $this->assertStringNotContainsString('CODES', $case->value, 'no environment variable for the code lists');
        }
    }

    private const SYNTHETIC_HEADER = "INSERT INTO codes (code, code_type, code_text, code_text_short, modifier, units, fee, superbill, related_code, taxrates, active, reportable, financial_reporting) VALUES\n";

    private static function syntheticDump(bool $reverse): string
    {
        $codes = [
            "  ('B2',@ct_cpt4,'[1A] O''BRIEN; TEST','TOSP 1A','',1,NULL,'','','',1,1,1)",
            "  ('A1',@ct_cpt4,'[2B] PLAIN','TOSP 2B','',1,12.50,'omn_tosp','','',1,1,1)",
            "  ('C3',@ct_cpt4,'[MSP] SKIN','TOSP MSP','',1,0.5,'omn_tosp','','',1,1,1)",
        ];
        $services = ["  ('OS-Z',@ct_hcpcs,'Zed','x','',1,10.00,'omn_svc','','',1,1,1)", "  ('OS-A',@ct_hcpcs,'Ay','y','',1,NULL,'omn_svc','','',1,1,1)"];
        $options = ["  ('superbill','omn_tosp','Surgical',90,1)", "  ('superbill','omn_svc','Services',91,1)"];
        if ($reverse) {
            $codes = array_reverse($codes);
            $services = array_reverse($services);
            $options = array_reverse($options);
        }
        $icd = "INSERT INTO icd10_dx_order_code (dx_code, formatted_dx_code, valid_for_coding, short_desc, long_desc, active, revision) SELECT 'K8020','K80.20','1','Short','Long',1,0 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM icd10_dx_order_code WHERE formatted_dx_code = 'K80.20' AND active = 1);";
        return "SET NAMES utf8mb4;\nINSERT INTO list_options (list_id, option_id, title, seq, activity) VALUES\n" . implode(",\n", $options) . ";\n"
            . self::SYNTHETIC_HEADER . implode(",\n", $codes) . ";\n"
            . self::SYNTHETIC_HEADER . implode(",\n", $services) . ";\n" . $icd . "\n";
    }

    #[Test]
    public function theConverterOutputDoesNotDependOnTheOrderOfTheDumpRowsAndIsRepeatable(): void
    {
        $builder = new CatalogueBuilder();
        $forward = $builder->build(self::syntheticDump(false), 'd.sql');
        $backward = $builder->build(self::syntheticDump(true), 'd.sql');
        $this->assertSame(['icd10.json', 'manifest.json', 'services.json', 'superbill.json', 'tosp.json'], $this->sortedKeys($forward));
        foreach (['icd10.json', 'services.json', 'superbill.json', 'tosp.json'] as $file) {
            $this->assertSame($forward[$file], $backward[$file], $file);
        }
        $this->assertSame($forward, $builder->build(self::syntheticDump(false), 'd.sql'));
        $tosp = self::rows($forward['tosp.json']);
        $this->assertSame(['A1', 'B2', 'C3'], array_column($tosp, 'code'), 'sorted by code');
        $this->assertSame("[1A] O'BRIEN; TEST", $tosp[1]['text'], 'the doubled quote is read as one quote');
        $this->assertSame(['12.50', null, '0.5'], [$tosp[0]['fee'], $tosp[1]['fee'], $tosp[2]['fee']]);
        $manifest = json_decode($forward['manifest.json'], true, 8, JSON_THROW_ON_ERROR);
        $this->assertIsArray($manifest);
        $this->assertSame(['tosp' => 3, 'services' => 2, 'icd10' => 1, 'superbill' => 2, 'prices' => 3], $manifest['counts']);
        $this->assertSame(hash('sha256', self::syntheticDump(false)), $manifest['source_sha256']);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function rows(string $json): array
    {
        $decoded = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        $rows = [];
        foreach ($decoded as $row) {
            self::assertIsArray($row);
            $typed = [];
            foreach ($row as $key => $value) {
                $typed[(string) $key] = $value;
            }
            $rows[] = $typed;
        }
        return $rows;
    }

    /**
     * @param array<string, string> $files
     * @return list<string>
     */
    private function sortedKeys(array $files): array
    {
        $keys = array_keys($files);
        sort($keys);
        return $keys;
    }

    #[Test]
    public function theConverterScriptWritesTheFilesAndFailsWithExitCodeOneOnBadInput(): void
    {
        $dir = sys_get_temp_dir() . '/omnisyn-conv-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $dump = $dir . '/dump.sql';
        file_put_contents($dump, self::syntheticDump(false));
        $script = self::moduleDir() . '/scripts/build_catalogue.php';
        $run = static function (string ...$args) use ($script): int {
            $process = new Process([PHP_BINARY, $script, ...$args]);
            $process->run();
            return $process->getExitCode() ?? -1;
        };
        try {
            $this->assertSame(0, $run($dump, $dir . '/out1'));
            $this->assertSame(0, $run($dump, $dir . '/out2'));
            foreach (['icd10.json', 'manifest.json', 'services.json', 'superbill.json', 'tosp.json'] as $file) {
                $this->assertFileExists($dir . '/out1/' . $file);
                $this->assertSame(file_get_contents($dir . '/out1/' . $file), file_get_contents($dir . '/out2/' . $file), $file);
            }
            $this->assertSame(1, $run($dir . '/missing.sql', $dir . '/out3'));
            $this->assertSame(1, $run($dump));
            file_put_contents($dir . '/bad.sql', "INSERT INTO codes (code, code_type, code_text, code_text_short, modifier, units, fee, superbill, related_code, taxrates, active, reportable, financial_reporting) VALUES\n  ('A1',@ct_cpt4,'x','TOSP 2B','',1,NULL,'','','',0,1,1);");
            $this->assertSame(1, $run($dir . '/bad.sql', $dir . '/out4'));
        } finally {
            (new Filesystem())->remove($dir);
        }
    }
}
