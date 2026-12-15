<?php

/**
 * Loads the committed code list data files into typed objects. Parses once; nothing downstream re-validates.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision\Catalogue;

final readonly class CatalogueDataset
{
    public const TOSP_TYPE = 'CPT4';
    public const SERVICES_TYPE = 'HCPCS';
    public const FILE_TOSP = 'tosp.json';
    public const FILE_SERVICES = 'services.json';
    public const FILE_ICD10 = 'icd10.json';
    public const FILE_SUPERBILL = 'superbill.json';

    /**
     * @param string $directory the directory that holds the JSON data files
     */
    public function __construct(private string $directory)
    {
    }

    /**
     * The procedure codes (CPT4 slot): the TOSP schedule and the demo procedure codes.
     *
     * @return list<CodeEntry>
     */
    public function tosp(): array
    {
        return $this->codes(self::FILE_TOSP, self::TOSP_TYPE);
    }

    /**
     * The outpatient service codes (HCPCS slot).
     *
     * @return list<CodeEntry>
     */
    public function services(): array
    {
        return $this->codes(self::FILE_SERVICES, self::SERVICES_TYPE);
    }

    /**
     * @return list<DiagnosisEntry>
     */
    public function diagnoses(): array
    {
        $diagnoses = [];
        foreach ($this->rows(self::FILE_ICD10) as $row) {
            $diagnoses[] = new DiagnosisEntry(
                $this->text($row, 'dx_code'),
                $this->text($row, 'formatted'),
                $this->text($row, 'short'),
                $this->text($row, 'long'),
            );
        }
        return $diagnoses;
    }

    /**
     * @return list<CatalogueSuperbill>
     */
    public function superbill(): array
    {
        $options = [];
        foreach ($this->rows(self::FILE_SUPERBILL) as $row) {
            $sequence = $row['seq'] ?? null;
            if (!is_int($sequence)) {
                throw new \UnexpectedValueException('A catalogue data file holds a row without a whole number');
            }
            $options[] = new CatalogueSuperbill($this->text($row, 'option_id'), $this->text($row, 'title'), $sequence);
        }
        return $options;
    }

    /**
     * @return list<CodeEntry>
     */
    private function codes(string $file, string $typeKey): array
    {
        $codes = [];
        foreach ($this->rows($file) as $row) {
            $fee = $row['fee'] ?? null;
            if ($fee !== null && !is_string($fee)) {
                throw new \UnexpectedValueException('A catalogue data file holds a fee that is not text');
            }
            $codes[] = new CodeEntry(
                $typeKey,
                $this->text($row, 'code'),
                $this->text($row, 'text'),
                $this->text($row, 'short'),
                $fee,
                $this->text($row, 'superbill'),
            );
        }
        return $codes;
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private function rows(string $file): array
    {
        $path = $this->directory . '/' . $file;
        $json = is_file($path) ? file_get_contents($path) : false;
        if ($json === false) {
            throw new \RuntimeException('A catalogue data file cannot be read');
        }
        try {
            $data = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \UnexpectedValueException('A catalogue data file is not valid JSON', 0, $e);
        }
        if (!is_array($data)) {
            throw new \UnexpectedValueException('A catalogue data file does not hold a list');
        }
        $rows = [];
        foreach ($data as $row) {
            if (!is_array($row)) {
                throw new \UnexpectedValueException('A catalogue data file holds a row that is not an object');
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * @param array<array-key, mixed> $row
     */
    private function text(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        if (!is_string($value)) {
            throw new \UnexpectedValueException('A catalogue data file holds a row without a text value');
        }
        return $value;
    }
}
