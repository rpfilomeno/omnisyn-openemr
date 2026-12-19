<?php

/**
 * Reads data/catalogue/fee_overlay.json: fees for seeded codes that the dump-derived files carry without one. Kept apart from CatalogueDataset so the dump files, their counts and their SHA-256 stay as the dump gave them.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision\Catalogue;

final readonly class FeeOverlay
{
    public const FILE = 'fee_overlay.json';

    /**
     * @param string $directory the directory that holds the JSON data files
     */
    public function __construct(private string $directory)
    {
    }

    /**
     * @return list<FeeOverlayEntry>
     */
    public function entries(): array
    {
        $path = $this->directory . '/' . self::FILE;
        $json = is_file($path) ? file_get_contents($path) : false;
        if ($json === false) {
            throw new \RuntimeException('The fee overlay data file cannot be read');
        }
        try {
            $data = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \UnexpectedValueException('The fee overlay data file is not valid JSON', 0, $e);
        }
        if (!is_array($data)) {
            throw new \UnexpectedValueException('The fee overlay data file does not hold a list');
        }
        $entries = [];
        foreach ($data as $row) {
            if (!is_array($row)) {
                throw new \UnexpectedValueException('The fee overlay data file holds a row that is not an object');
            }
            $entries[] = new FeeOverlayEntry(
                $this->text($row, 'type'),
                $this->text($row, 'code'),
                $this->fee($row),
                is_string($row['superbill'] ?? null) ? $row['superbill'] : '',
                $this->text($row, 'source'),
            );
        }
        return $entries;
    }

    /**
     * @param array<array-key, mixed> $row
     */
    private function text(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        if (!is_string($value) || $value === '') {
            throw new \UnexpectedValueException('The fee overlay data file holds a row without a text value');
        }
        return $value;
    }

    /**
     * @param array<array-key, mixed> $row
     */
    private function fee(array $row): string
    {
        $fee = $this->text($row, 'fee');
        if (preg_match('/^\d+(\.\d{1,2})?$/', $fee) !== 1 || (float) $fee <= 0.0) {
            throw new \UnexpectedValueException('The fee overlay data file holds a fee that is not a positive amount');
        }
        return $fee;
    }
}
