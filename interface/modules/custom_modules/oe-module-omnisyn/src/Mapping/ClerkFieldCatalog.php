<?php

/**
 * The single table of keys a clerk may type, with the rule of each one.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Mapping;

final class ClerkFieldCatalog
{
    // Bounds below come from the OmniSyn contract (docs/omnisyn/openapi.json, ValidateFields in claims.ts).
    /** AmountInput: min 0, max 100_000_000. */
    public const MAX_AMOUNT = 100000000;
    /** days_since_accident: max 36_500. */
    public const MAX_DAYS_SINCE_ACCIDENT = 36500;
    /** mc_days and light_duty_days: max 366. */
    public const MAX_DAYS = 366;
    /** line_items: array max 50. */
    public const MAX_LINE_ITEMS = 50;
    // The contract Token pattern is /^[A-Za-z0-9][A-Za-z0-9_.:-]{0,63}$/. The module sends a narrower form: upper-case
    // letters and digits in segments joined by single hyphens, at most 64 characters in all. Mixed-case, word-like,
    // underscore, dot and colon values are refused because they can carry a name or a phone number.
    private const MAX_TOKEN_LENGTH = 64;
    private const TOKEN_PATTERN = '/^[A-Z0-9]{1,16}(-[A-Z0-9]{1,16}){0,7}$/D';
    // Identity guard 1: an NRIC or FIN shape anywhere in the value, in any case.
    private const NRIC_ANYWHERE_PATTERN = '/[STFGM][0-9]{7}[A-Z]/i';
    // Identity guard 3: any run of 7 or more consecutive digits in the raw value (NRIC digits, phone).
    private const DIGIT_RUN_PATTERN = '/\d{7,}/';
    // Identity guard 2: only all-digit segments with 7 or more digits in total (phone, NRIC digits).
    private const SEPARATORS_PATTERN = '/[-._: ]/';
    // Rule i: most digits a reference may hold in all. Rule j: digits of an NRIC.
    private const MAX_TOTAL_DIGITS = 8;
    private const NRIC_DIGITS = 7;
    // Rule f: consecutive digit-only segments must total fewer than this many digits.
    private const MAX_ADJACENT_DIGITS = 8;
    // Rule h: longest letters-only segment (the fixtures need CHRONIC and DISPUTED).
    private const MAX_WORD_LENGTH = 8;
    private const PHONE_MIN_DIGITS = 7;
    /** Agreed reference prefixes: the only openings accepted for accident_ref and admission_token (case-sensitive). */
    public const REFERENCE_PREFIXES = ['PA-ACC-', 'WICA-', 'OMN-EP-ADM-'];
    /** Keys that must start with an agreed prefix. Line item codes have no agreed prefix. */
    private const PREFIXED_KEYS = ['accident_ref', 'admission_token'];
    /** LINE_ITEM_TYPES in codes.ts. */
    public const LINE_ITEM_TYPES = ['CDL_DRUG', 'NON_CDL_DRUG', 'SERVICE'];
    /** Keys of one line item the module sends; the free text keys of the contract are not among them. */
    public const LINE_ITEM_KEYS = ['type', 'amount', 'code', 'drug_code'];

    /** @var list<ClerkGroup>|null */
    private static ?array $groups = null;

    /**
     * @return list<ClerkGroup>
     */
    public static function groups(): array
    {
        if (self::$groups !== null) {
            return self::$groups;
        }
        $tri = ClerkFieldKind::TriState;
        self::$groups = [
            new ClerkGroup('general', 'General', [], [
                new ClerkField('screening', $tri, 'Screening'),
                new ClerkField('exclusion', $tri, 'Pre-existing exclusion'),
                new ClerkField('panel_specialist', $tri, 'Panel specialist'),
                new ClerkField('named_doctor', $tri, 'Named doctor'),
                new ClerkField('at_enrolled_clinic', $tri, 'Enrolled clinic'),
                new ClerkField('approved_log_sgd', ClerkFieldKind::Amount, 'Approved e-LOG SGD', [], self::MAX_AMOUNT),
                // Always shown: some scenarios carry a scheme with no claim type. MODELLED_SCHEMES in codes.ts.
                new ClerkField('scheme', ClerkFieldKind::Enum, 'Scheme', ['CDMP', 'CDL']),
                // CDMP_CHRONICITIES in codes.ts.
                new ClerkField('cdmp_chronicity', ClerkFieldKind::Enum, 'CDMP chronicity', ['SINGLE', 'COMPLEX']),
            ]),
            new ClerkGroup('specialist', 'Specialist outpatient', ['SOC_OUTPATIENT', 'SOC'], [
                // VALID_REFERRAL_SOURCES in codes.ts, plus PRIVATE_GP_NON_CHAS, an unlisted source the engine re-prices (ERR-36).
                new ClerkField('referral', ClerkFieldKind::PickList, 'Referral source', [
                    'POLYCLINIC', 'CHAS_GP', 'A_AND_E', 'INPATIENT_DISCHARGE', 'DAY_SURGERY', 'SOC_CROSS_REFERRAL', 'PRIVATE_GP_NON_CHAS',
                ]),
                // Values the engine reads: outpatient.ts compares service with SCAN.
                new ClerkField('service', ClerkFieldKind::PickList, 'Service', ['SCAN', 'CONSULT']),
                // Values the engine reads: outpatient.ts and surgery.ts compare scan_type with PLAIN_XRAY.
                new ClerkField('scan_type', ClerkFieldKind::PickList, 'Scan type', ['PLAIN_XRAY', 'MRI', 'CT']),
            ]),
            new ClerkGroup('accident', 'Accident', ['WORK_INJURY', 'PERSONAL_ACCIDENT', 'SOC_OUTPATIENT', 'SOC'], [
                // ACCIDENT_FLAGS and ACCIDENT_STATUSES in codes.ts.
                new ClerkField('accident_flag', ClerkFieldKind::Enum, 'Accident flag', ['NO', 'WORKPLACE', 'NON_WORKPLACE']),
                new ClerkField('accident_status', ClerkFieldKind::Enum, 'Accident status', ['UNCONFIRMED', 'CONFIRMED', 'DISPUTED', 'DISMISSED']),
                new ClerkField('accident_ref', ClerkFieldKind::Token, 'Accident reference'),
                new ClerkField('days_since_accident', ClerkFieldKind::Number, 'Days since accident', [], self::MAX_DAYS_SINCE_ACCIDENT),
                // Service types the engine recognises for a personal accident benefit (pa.ts).
                new ClerkField('service_type', ClerkFieldKind::PickList, 'Service type', [
                    'CONSULT', 'A_AND_E', 'XRAY', 'MRI', 'CT', 'SCAN', 'PHYSIO', 'TCM', 'ACUPUNCTURE', 'CHIROPRACTIC', 'MEDICAL', 'DRESSING',
                ]),
                new ClerkField('mc_days', ClerkFieldKind::WholeNumber, 'MC days', [], self::MAX_DAYS),
                new ClerkField('light_duty_days', ClerkFieldKind::WholeNumber, 'Light duty days', [], self::MAX_DAYS),
            ]),
            new ClerkGroup('cob', 'Other payer (COB)', ['COB'], [
                // SERVICE_CLASSES in codes.ts.
                new ClerkField('service_class', ClerkFieldKind::Enum, 'Service class', ['SURGICAL', 'SPECIALIST']),
                new ClerkField('other_payer_paid_sgd', ClerkFieldKind::Amount, 'Other payer paid SGD', [], self::MAX_AMOUNT),
            ]),
            new ClerkGroup('prepost', 'Pre and post admission', ['PRE_POST'], [
                new ClerkField('admission_token', ClerkFieldKind::Token, 'Admission reference'),
            ]),
        ];
        return self::$groups;
    }

    /**
     * Claim types of the oncology line rows group.
     *
     * @return list<string>
     */
    public static function lineItemClaimTypes(): array
    {
        return ['ONCOLOGY'];
    }

    /**
     * @return array<string, ClerkField> by wire key, in catalog order
     */
    public static function fields(): array
    {
        $all = [];
        foreach (self::groups() as $group) {
            foreach ($group->fields as $field) {
                $all[$field->key] = $field;
            }
        }
        return $all;
    }

    public static function find(string $key): ?ClerkField
    {
        return self::fields()[$key] ?? null;
    }

    /**
     * Reads typed text. Null means the text is not valid for the field.
     */
    public static function parseText(ClerkField $field, string $text): bool|int|float|string|null
    {
        $value = match ($field->kind) {
            ClerkFieldKind::TriState => match ($text) {
                'true' => true,
                'false' => false,
                default => null,
            },
            ClerkFieldKind::Enum, ClerkFieldKind::PickList, ClerkFieldKind::Token => $text,
            ClerkFieldKind::Amount, ClerkFieldKind::Number => self::number($text),
            ClerkFieldKind::WholeNumber => preg_match('/^\d{1,9}$/D', $text) === 1 ? (int) $text : null,
        };
        return $value !== null && self::accepts($field, $value) ? $value : null;
    }

    /**
     * True when the typed value is valid for the field. Used by the parser and by the value object.
     */
    public static function accepts(ClerkField $field, bool|int|float|string $value): bool
    {
        return match ($field->kind) {
            ClerkFieldKind::TriState => is_bool($value),
            ClerkFieldKind::Enum, ClerkFieldKind::PickList => is_string($value) && in_array($value, $field->options, true),
            ClerkFieldKind::Token => is_string($value) && self::tokenAllowed($value) && self::prefixAllowed($field->key, $value),
            ClerkFieldKind::Amount, ClerkFieldKind::Number => (is_int($value) || is_float($value)) && $value >= 0 && $value <= $field->max,
            ClerkFieldKind::WholeNumber => is_int($value) && $value >= 0 && $value <= $field->max,
        };
    }

    /**
     * One line item of an oncology claim: type and amount are required, code and drug_code are optional.
     *
     * @param array<array-key, mixed> $row
     */
    public static function acceptsLineItem(array $row): bool
    {
        foreach (array_keys($row) as $key) {
            if (!is_string($key) || !in_array($key, self::LINE_ITEM_KEYS, true)) {
                return false;
            }
        }
        $type = $row['type'] ?? null;
        $amount = $row['amount'] ?? null;
        if (!is_string($type) || !in_array($type, self::LINE_ITEM_TYPES, true) || !self::amountAllowed($amount)) {
            return false;
        }
        foreach (['code', 'drug_code'] as $key) {
            if (array_key_exists($key, $row) && !(is_string($row[$key]) && self::tokenAllowed($row[$key]))) {
                return false;
            }
        }
        return true;
    }

    public static function amountAllowed(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && $value >= 0 && $value <= self::MAX_AMOUNT;
    }

    /**
     * accident_ref and admission_token must start with an agreed prefix and have at least one more character.
     */
    private static function prefixAllowed(string $key, string $value): bool
    {
        if (!in_array($key, self::PREFIXED_KEYS, true)) {
            return true;
        }
        foreach (self::REFERENCE_PREFIXES as $prefix) {
            if (str_starts_with($value, $prefix) && strlen($value) > strlen($prefix)) {
                return true;
            }
        }
        return false;
    }

    public static function tokenAllowed(string $value): bool
    {
        if (strlen($value) > self::MAX_TOKEN_LENGTH || preg_match(self::TOKEN_PATTERN, $value) !== 1) {
            return false;
        }
        // Rule d: a run of 7 or more digits. Rule a: an NRIC or FIN shape. Rule e: the same shape with separators removed.
        $stripped = (string) preg_replace(self::SEPARATORS_PATTERN, '', $value);
        if (
            preg_match(self::DIGIT_RUN_PATTERN, $value) === 1
            || preg_match(self::NRIC_ANYWHERE_PATTERN, $value) === 1
            || preg_match(self::NRIC_ANYWHERE_PATTERN, $stripped) === 1
        ) {
            return false;
        }
        // Rules i, j and k: digits scattered between letters still make a phone number or an NRIC.
        if (self::scatteredIdentity($value)) {
            return false;
        }
        // Rule g: at least one digit, so a bare name is refused.
        if (preg_match('/\d/', $value) !== 1) {
            return false;
        }
        $allDigits = 0;
        $adjacentDigits = 0;
        foreach (explode('-', $value) as $segment) {
            if (preg_match('/^\d+$/D', $segment) === 1) {
                $allDigits += strlen($segment);
                $adjacentDigits += strlen($segment);
                // Rule f: consecutive digit-only segments must total fewer than 8 digits.
                if ($adjacentDigits >= self::MAX_ADJACENT_DIGITS) {
                    return false;
                }
                continue;
            }
            $adjacentDigits = 0;
            // Rule h: a letters-only segment is a word of at most 8 letters.
            if (preg_match('/^[A-Z]+$/D', $segment) === 1 && strlen($segment) > self::MAX_WORD_LENGTH) {
                return false;
            }
        }
        // Rule b: only digit segments are a phone-like number when they total 7 or more digits.
        return !($allDigits === strlen(str_replace('-', '', $value)) && $allDigits >= self::PHONE_MIN_DIGITS);
    }

    /**
     * Rule i: 8 or more digits in all. Rule j: exactly 7 digits and a final letter once everything that is
     * not a letter or digit is removed (letters may sit between the digits). Rule k: 7 or more digits with no run of
     * more than 2 consecutive digits.
     */
    private static function scatteredIdentity(string $value): bool
    {
        $digits = preg_match_all('/\d/', $value);
        if ($digits === false) {
            return true;
        }
        if ($digits >= self::MAX_TOTAL_DIGITS) {
            return true;
        }
        $alnum = (string) preg_replace('/[^A-Za-z0-9]/', '', $value);
        if ($digits === self::NRIC_DIGITS && preg_match('/[A-Za-z]$/D', $alnum) === 1) {
            return true;
        }
        return $digits >= self::PHONE_MIN_DIGITS && preg_match('/\d{3}/', $value) !== 1;
    }

    /**
     * Whole numbers become int, decimals float. No sign, exponent or space.
     */
    public static function number(string $text): int|float|null
    {
        if (preg_match('/^\d{1,9}$/D', $text) === 1) {
            return (int) $text;
        }
        if (preg_match('/^\d{1,9}\.\d{1,6}$/D', $text) === 1) {
            return (float) $text;
        }
        return null;
    }
}
