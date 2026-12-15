<?php

/**
 * The tables of the code lists other than codes: prices, diagnoses, fee-sheet categories and code type activation.
 * Only reads and inserts, except that activateCodeType switches an inactive code type on.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision\Catalogue;

interface CatalogueExtras
{
    /**
     * Inserts the standard-level price of a code that was just inserted.
     */
    public function insertPrice(int $codeId, string $price): void;

    public function tableExists(string $table): bool;

    /**
     * Whether an active diagnosis with this formatted code exists.
     */
    public function diagnosisExists(string $formattedCode): bool;

    public function insertDiagnosis(DiagnosisEntry $diagnosis): void;

    public function superbillExists(string $optionId): bool;

    public function insertSuperbill(CatalogueSuperbill $option): void;

    /**
     * Switches an inactive code type on.
     *
     * @return bool true when the type was inactive and is now active, false when it was already active or does not exist
     */
    public function activateCodeType(string $typeKey): bool;
}
