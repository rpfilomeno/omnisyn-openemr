<?php

/**
 * Synthetic OmniSyn response bodies shaped like docs/omnisyn/openapi.json. No real data.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

final class Fixtures
{
    public const ENCOUNTER_REF = 'ENC-0123456789abcdef01234567';
    public const PATIENT_TOKEN = 'SYN-P01';

    /**
     * @return array<string, mixed>
     */
    public static function settlement(): array
    {
        return [
            'corp' => 2200,
            'subsidy' => 0,
            'ip' => 0,
            'medisave' => 0,
            'cash' => 0,
            'total' => 2200,
            'known_total_sgd' => 2200,
            'prevented_leakage_sgd' => 0,
        ];
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    public static function claim(string $status = 'CLEARED', array $overrides = []): array
    {
        return array_merge([
            'status' => $status,
            'err_codes' => [],
            'si_template' => 'SI-01',
            'settlement' => self::settlement(),
            'as_of' => '2026-11-27',
            'provenance' => 'RULE_AS_OF=2026-11-27 + MOH-TOSP-2026-11-27-1B=420.00',
            'claim_ref' => 'CLM-DEMO-0001',
            'encounter_ref' => self::ENCOUNTER_REF,
            'source' => 'OPENEMR',
        ], $overrides);
    }

    /**
     * @return array<string, mixed>
     */
    public static function clerkItem(string $code, string $reason, string $recommendation, string $resolution, int|float $priority): array
    {
        return [
            'code' => $code,
            'category' => 'Rule',
            'reason' => $reason,
            'recommendation' => $recommendation,
            'resolution' => $resolution,
            'priority' => $priority,
        ];
    }

    /**
     * A claim body as OmniSyn would send it with a validate-able request body.
     *
     * @return array<string, mixed>
     */
    public static function validateBody(): array
    {
        return [
            'patient_token' => self::PATIENT_TOKEN,
            'encounter_ref' => self::ENCOUNTER_REF,
            'service_date' => '2026-11-27',
            'facility_id' => Wire::FACILITY_TOKEN,
            'tosp_codes' => ['1B'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function eventBody(string $reason = 'TIMEOUT'): array
    {
        return [
            'kind' => 'CHECK_SKIPPED',
            'encounter_ref' => self::ENCOUNTER_REF,
            'reason' => $reason,
            'occurred_at' => '2026-11-27T09:30:00.000Z',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function patientBody(): array
    {
        return ['age' => 54, 'residency' => 'SC'];
    }
}
