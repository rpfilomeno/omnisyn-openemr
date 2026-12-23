<?php

/**
 * Builds the validate body from a snapshot using only the closed allow-list.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Mapping;

final readonly class FeeSheetMapper
{
    public const NOTE_CODE_DROPPED = 'A code did not match the OmniSyn format and was not sent.';
    public const NOTE_TOO_MANY_CODES = 'More than 20 procedure codes: none were sent.';
    public const NOTE_DATE_DROPPED = 'The service date was not valid and was not sent.';
    public const NOTE_PASSTHROUGH_DROPPED = 'A value typed in the OmniSyn panel was not valid and was not sent.';

    public const NOTE_FEE_UNREADABLE = 'A fee could not be read, so the bill total was not sent.';

    private const MAX_TOSP = 20;
    private const CODE_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,63}$/D';
    private const DIAGNOSIS_PATTERN = '/^[A-Z]\d{2}(\.\d{1,4})?$/D';
    private const CLAIM_TYPES = ['DAY_SURGERY', 'CDMP', 'ONCOLOGY', 'COB', 'PRE_POST', 'WORK_INJURY', 'SOC_OUTPATIENT', 'ACUTE_GP', 'PERSONAL_ACCIDENT', 'SOC'];
    private const CARE_SETTINGS = ['OUTPATIENT', 'DAY_SURGERY', 'INPATIENT'];
    private const MAX_GROSS = 100000000;

    /**
     * @param list<string> $tospCodeTypes billing code types that hold TOSP codes
     */
    public function __construct(
        private PatientTokenFactory $patients,
        private EncounterRefFactory $encounters,
        private FacilityTokenFactory $facilities,
        private BodyAllowList $allowList,
        private array $tospCodeTypes,
        private ?TospBandResolver $bands = null,
    ) {
    }

    public function map(FeeSheetSnapshot $snapshot): MappingResult
    {
        $notes = [];
        // Keys are written one by one from the closed list. A field with no source is not set at all.
        $body = [
            'patient_token' => $this->patients->forPid($snapshot->pid),
            'encounter_ref' => $this->encounters->forEncounter($snapshot->pid, $snapshot->encounter),
            'facility_id' => $this->facilities->forFacility($snapshot->facilityId),
        ];

        if ($snapshot->serviceDate !== null) {
            if ($this->validDate($snapshot->serviceDate)) {
                $body['service_date'] = $snapshot->serviceDate;
            } else {
                $notes[] = self::NOTE_DATE_DROPPED;
            }
        }

        $tosp = $this->tospCodes($snapshot, $notes);
        if ($tosp !== []) {
            $body['tosp_codes'] = $tosp;
        }

        $diagnosis = $this->primaryDiagnosis($snapshot);
        if ($diagnosis !== null) {
            $body['primary_diagnosis'] = $diagnosis;
        }

        if ($snapshot->claimType !== null) {
            if (in_array($snapshot->claimType, self::CLAIM_TYPES, true)) {
                $body['claim_type'] = $snapshot->claimType;
            } else {
                $notes[] = self::NOTE_PASSTHROUGH_DROPPED;
            }
        }
        if ($snapshot->careSetting !== null) {
            if (in_array($snapshot->careSetting, self::CARE_SETTINGS, true)) {
                $body['care_setting'] = $snapshot->careSetting;
            } else {
                $notes[] = self::NOTE_PASSTHROUGH_DROPPED;
            }
        }
        if ($snapshot->grossSgd !== null) {
            if ($snapshot->grossSgd >= 0 && $snapshot->grossSgd <= self::MAX_GROSS) {
                $body['gross_sgd'] = $snapshot->grossSgd;
            } else {
                $notes[] = self::NOTE_PASSTHROUGH_DROPPED;
            }
        } elseif (!$snapshot->grossTyped && $snapshot->billTotal !== null && !$this->pricedFromLineItems($body, $snapshot)) {
            // OmniSyn rejects a claim with no gross_sgd, so the posted line fees are summed. Typed values win above.
            $this->addBillTotal($body, $snapshot->billTotal, $notes);
        }

        // Validated pass-through values come after the module's own keys and can never replace one.
        foreach ($snapshot->clerk->values as $key => $value) {
            if (!array_key_exists($key, $body)) {
                $body[$key] = $value;
            }
        }
        if ($snapshot->clerk->lineItems !== [] && !array_key_exists('line_items', $body)) {
            $body['line_items'] = $snapshot->clerk->lineItems;
        }

        $this->allowList->assertValidate($body);
        return new MappingResult($body, $notes);
    }

    /**
     * The engine prices oncology claims and the CDL scheme from line_items, so they need no gross_sgd.
     *
     * @param array<string, mixed> $body
     */
    private function pricedFromLineItems(array $body, FeeSheetSnapshot $snapshot): bool
    {
        return ($body['claim_type'] ?? null) === 'ONCOLOGY' || ($snapshot->clerk->values['scheme'] ?? null) === 'CDL';
    }

    /**
     * @param array<string, mixed> $body
     * @param list<string> $notes
     */
    private function addBillTotal(array &$body, BillTotal $total, array &$notes): void
    {
        if ($total->unreadable) {
            $notes[] = self::NOTE_FEE_UNREADABLE;
            return;
        }
        if ($total->isTooLarge()) {
            $notes[] = self::NOTE_PASSTHROUGH_DROPPED;
            return;
        }
        if ($total->cents === null) {
            return;
        }
        // Whole amounts go as integers; the rest is cents / 100, the nearest double to the exact two-decimal value.
        $body['gross_sgd'] = $total->cents % 100 === 0 ? intdiv($total->cents, 100) : $total->cents / 100;
    }

    /**
     * @param list<string> $notes
     * @return list<string>
     */
    private function tospCodes(FeeSheetSnapshot $snapshot, array &$notes): array
    {
        if ($this->tospCodeTypes === []) {
            return [];
        }
        $types = array_map(strtoupper(...), $this->tospCodeTypes);
        $codes = [];
        foreach ($snapshot->lines as $line) {
            if (!in_array(strtoupper($line->codeType), $types, true)) {
                continue;
            }
            // A value that fails its pattern is dropped, never rewritten.
            if (preg_match(self::CODE_PATTERN, $line->code) !== 1) {
                $notes[] = self::NOTE_CODE_DROPPED;
                continue;
            }
            $codes[] = $line->code;
        }
        if (count($codes) > self::MAX_TOSP) {
            $notes[] = self::NOTE_TOO_MANY_CODES;
            return [];
        }
        return $this->asBands($codes, $types);
    }

    /**
     * The engine prices bands, so a seeded procedure code is sent as its band. A code the resolver does not know a
     * band for (a band code itself, or a site's own code) is sent as it is.
     *
     * @param list<string> $codes
     * @param list<string> $types upper case code type keys that hold TOSP codes
     * @return list<string>
     */
    private function asBands(array $codes, array $types): array
    {
        if ($this->bands === null || $codes === []) {
            return $codes;
        }
        $bands = $this->bands->bands($codes, $types);
        return array_map(static fn(string $code): string => $bands[strtoupper($code)] ?? $code, $codes);
    }

    private function primaryDiagnosis(FeeSheetSnapshot $snapshot): ?string
    {
        $diagnoses = [];
        foreach ($snapshot->lines as $line) {
            if (str_starts_with(strtoupper($line->codeType), 'ICD')) {
                $diagnoses[] = $line->code;
            }
        }
        $diagnoses = array_values(array_unique($diagnoses));
        if (count($diagnoses) !== 1) {
            return null;
        }
        $code = $diagnoses[0];
        return preg_match(self::DIAGNOSIS_PATTERN, $code) === 1 ? $code : null;
    }

    private function validDate(string $date): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $m) !== 1) {
            return false;
        }
        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }
}
