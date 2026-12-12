<?php

/**
 * Builds the patient PUT body: age and residency only, nothing guessed.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Mapping;

use OpenEMR\Modules\OmniSyn\Patient\AgeCalculator;
use OpenEMR\Modules\OmniSyn\Patient\PatientFacts;
use OpenEMR\Modules\OmniSyn\Patient\PatientMapResult;
use OpenEMR\Modules\OmniSyn\Patient\SetupIssue;

final readonly class PatientAttributeMapper
{
    private const RESIDENCY = ['SC', 'PR', 'EP', 'MDW'];
    private const MAX_AGE = 120;

    /**
     * @param array<string, string> $residencyMap raw patient value => SC|PR|EP|MDW
     */
    public function __construct(
        private AgeCalculator $age,
        private BodyAllowList $allowList,
        private ?string $residencyFieldId,
        private array $residencyMap,
    ) {
    }

    public function map(PatientFacts $facts): PatientMapResult
    {
        if ($this->residencyFieldId === null) {
            return new PatientMapResult(null, SetupIssue::ResidencyFieldUnset);
        }
        $raw = trim($facts->residencyValue ?? '');
        if ($raw === '') {
            return new PatientMapResult(null, SetupIssue::ResidencyNotRecorded);
        }
        $residency = $this->residencyMap[$raw] ?? null;
        if ($residency === null) {
            foreach ($this->residencyMap as $key => $value) {
                if (strcasecmp((string) $key, $raw) === 0) {
                    $residency = $value;
                    break;
                }
            }
        }
        if ($residency === null || !in_array($residency, self::RESIDENCY, true)) {
            return new PatientMapResult(null, SetupIssue::ResidencyUnmapped);
        }
        $years = $facts->dateOfBirth === null ? null : $this->age->years($facts->dateOfBirth);
        if ($years === null || $years > self::MAX_AGE) {
            return new PatientMapResult(null, SetupIssue::AgeUnavailable);
        }
        $body = ['age' => $years, 'residency' => $residency];
        $this->allowList->assertPatient($body);
        return new PatientMapResult($body, null);
    }
}
