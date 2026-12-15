<?php

/**
 * The committed code list data files, the converter that makes them and the band vocabulary of the mapper.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Provision\Catalogue;

require_once dirname(__DIR__, 2) . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Mapping\TospBand;
use OpenEMR\Modules\OmniSyn\Provision\Catalogue\Build\CatalogueBuilder;
use OpenEMR\Modules\OmniSyn\Provision\Catalogue\CatalogueDataset;
use OpenEMR\Modules\OmniSyn\Provision\Catalogue\CodeEntry;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class CatalogueDataTest extends TestCase
{
    private static function dataDir(): string
    {
        return dirname(__DIR__, 7) . '/interface/modules/custom_modules/oe-module-omnisyn/data/catalogue';
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function decode(string $json): array
    {
        $decoded = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        return $decoded;
    }

    #[Test]
    public function theManifestCountsEqualTheRowsOfTheDataFiles(): void
    {
        $dataset = new CatalogueDataset(self::dataDir());
        $manifest = self::decode((string) file_get_contents(self::dataDir() . '/manifest.json'));
        $counts = $manifest['counts'] ?? null;
        $this->assertIsArray($counts);
        $prices = count(array_filter([...$dataset->tosp(), ...$dataset->services()], static fn(CodeEntry $code): bool => $code->fee !== null));
        $this->assertSame(count($dataset->tosp()), $counts['tosp']);
        $this->assertSame(count($dataset->services()), $counts['services']);
        $this->assertSame(count($dataset->diagnoses()), $counts['icd10']);
        $this->assertSame(count($dataset->superbill()), $counts['superbill']);
        $this->assertSame($prices, $counts['prices']);
        $sha = $manifest['source_sha256'] ?? null;
        $this->assertIsString($sha);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $sha);
    }

    #[Test]
    public function theBandsTheMapperAcceptsAreExactlyTheBandsOfTheProcedureCodes(): void
    {
        $vocabulary = TospBand::load(self::dataDir() . '/manifest.json');
        $bands = [];
        foreach ((new CatalogueDataset(self::dataDir()))->tosp() as $code) {
            $band = $vocabulary->fromShortText($code->shortText);
            $this->assertNotNull($band, 'every procedure code names a band: ' . $code->code);
            $bands[$band] = true;
        }
        $found = array_map(strval(...), array_keys($bands));
        sort($found);
        $expected = $vocabulary->bands;
        sort($expected);
        $this->assertSame($expected, $found);
    }

    #[Test]
    public function aShortTextThatIsNotExactlyTospAndABandNamesNoBand(): void
    {
        $vocabulary = TospBand::load(self::dataDir() . '/manifest.json');
        $this->assertSame('3A', $vocabulary->fromShortText('TOSP 3A'));
        $this->assertSame('MSP', $vocabulary->fromShortText('TOSP MSP'));
        foreach (['', '3A', 'TOSP 3D', 'tosp 3A', 'TOSP 3A ', ' TOSP 3A', 'TOSP  3A', 'OmniSyn demo code 3A'] as $text) {
            $this->assertNull($vocabulary->fromShortText($text), $text);
        }
    }

    #[Test]
    public function aMissingOrBandlessManifestIsRefused(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        TospBand::load(self::dataDir() . '/no-such-manifest.json');
    }

    #[Test]
    public function everyCodeIsUniqueIgnoringCaseAndTheServiceCodesAreOutpatientCodes(): void
    {
        $dataset = new CatalogueDataset(self::dataDir());
        foreach ([$dataset->tosp(), $dataset->services()] as $codes) {
            $keys = array_map(static fn(CodeEntry $code): string => strtolower($code->code), $codes);
            $this->assertCount(count($keys), array_unique($keys));
        }
        foreach ($dataset->services() as $code) {
            $this->assertStringStartsWith('OS-', $code->code);
            $this->assertSame('omn_svc', $code->superbill);
        }
    }

    #[Test]
    public function theConverterTurnsADumpIntoSortedDeterministicFiles(): void
    {
        $dump = <<<'SQL'
        -- a comment with a quote ' that is not a string
        SET NAMES utf8mb4;
        INSERT INTO list_options (list_id, option_id, title, seq, activity) VALUES
          ('superbill','omn_b','Second',91,1),
          ('superbill','omn_a','First',90,1);
        INSERT INTO codes (code, code_type, code_text, code_text_short, modifier, units, fee, superbill, related_code, taxrates, active, reportable, financial_reporting) VALUES
          ('B2',@ct_cpt4,'[1A] O''BRIEN; TEST','TOSP 1A','',1,NULL,'','','',1,1,1),
          ('A1',@ct_cpt4,'[2B] PLAIN','TOSP 2B','',1,12.50,'omn_a','','',1,1,1);
        INSERT INTO codes (code, code_type, code_text, code_text_short, modifier, units, fee, superbill, related_code, taxrates, active, reportable, financial_reporting) VALUES
          ('OS-X',@ct_hcpcs,'Service','scheme=CDMP','',1,100.00,'omn_b','','',1,1,1);
        INSERT INTO icd10_dx_order_code (dx_code, formatted_dx_code, valid_for_coding, short_desc, long_desc, active, revision) SELECT 'K8020','K80.20','1','Short','Long, with comma',1,0 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM icd10_dx_order_code WHERE formatted_dx_code = 'K80.20' AND active = 1);
        SQL;
        $files = (new CatalogueBuilder())->build($dump, 'dump.sql');
        $this->assertSame(
            "[\n    {\"code\":\"A1\",\"text\":\"[2B] PLAIN\",\"short\":\"TOSP 2B\",\"fee\":\"12.50\",\"superbill\":\"omn_a\"},\n"
            . "    {\"code\":\"B2\",\"text\":\"[1A] O'BRIEN; TEST\",\"short\":\"TOSP 1A\",\"fee\":null,\"superbill\":\"\"}\n]\n",
            $files['tosp.json'],
        );
        $this->assertStringContainsString('"code":"OS-X"', $files['services.json']);
        $this->assertStringContainsString('"formatted":"K80.20"', $files['icd10.json']);
        $this->assertMatchesRegularExpression('/omn_a.*omn_b/s', $files['superbill.json']);
        $this->assertSame(hash('sha256', $dump), self::decode($files['manifest.json'])['source_sha256'] ?? null);
        $this->assertSame($files, (new CatalogueBuilder())->build($dump, 'dump.sql'));
    }

    #[Test]
    public function theConverterRefusesADumpItCannotReproduceExactly(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        (new CatalogueBuilder())->build(
            "INSERT INTO codes (code, code_type, code_text, code_text_short, modifier, units, fee, superbill, related_code, taxrates, active, reportable, financial_reporting) VALUES\n"
            . "  ('A1',@ct_cpt4,'x','TOSP 2B','',1,NULL,'','','',0,1,1);",
            'dump.sql',
        );
    }
}
