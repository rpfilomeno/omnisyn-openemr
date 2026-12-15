<?php

/**
 * In-memory CatalogueExtras for the isolated tests.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Provision\Catalogue;

use OpenEMR\Modules\OmniSyn\Provision\Catalogue\CatalogueExtras;
use OpenEMR\Modules\OmniSyn\Provision\Catalogue\CatalogueSuperbill;
use OpenEMR\Modules\OmniSyn\Provision\Catalogue\DiagnosisEntry;

final class MemoryCatalogueExtras implements CatalogueExtras
{
    /** @var array<int, string> code id => price */
    public array $prices = [];
    /** @var array<string, DiagnosisEntry> */
    public array $diagnoses = [];
    /** @var array<string, CatalogueSuperbill> */
    public array $superbill = [];
    /** @var array<string, bool> type key => active */
    public array $activeTypes = [];
    public bool $failOnDiagnosis = false;

    public function __construct(private readonly bool $diagnosisTable = true)
    {
    }

    public function insertPrice(int $codeId, string $price): void
    {
        if (isset($this->prices[$codeId])) {
            throw new \RuntimeException('Duplicate price');
        }
        $this->prices[$codeId] = $price;
    }

    public function tableExists(string $table): bool
    {
        return $this->diagnosisTable;
    }

    public function diagnosisExists(string $formattedCode): bool
    {
        return isset($this->diagnoses[$formattedCode]);
    }

    public function insertDiagnosis(DiagnosisEntry $diagnosis): void
    {
        if ($this->failOnDiagnosis) {
            throw new \RuntimeException('Injected failure');
        }
        $this->diagnoses[$diagnosis->formattedCode] = $diagnosis;
    }

    public function superbillExists(string $optionId): bool
    {
        return isset($this->superbill[$optionId]);
    }

    public function insertSuperbill(CatalogueSuperbill $option): void
    {
        $this->superbill[$option->optionId] = $option;
    }

    public function activateCodeType(string $typeKey): bool
    {
        if (($this->activeTypes[$typeKey] ?? true) === true) {
            return false;
        }
        $this->activeTypes[$typeKey] = true;
        return true;
    }
}
