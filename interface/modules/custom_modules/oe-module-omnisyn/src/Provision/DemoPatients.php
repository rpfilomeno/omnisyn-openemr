<?php

/**
 * The fixed catalogue of synthetic demo patients and billing codes, shared by the seeder and the demo reset.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

final readonly class DemoPatients
{
    public const CODE_TYPE_KEY = 'CPT4';
    public const CODES = ['1B', '2B', '2C', '3A', '3B', '4A', '5A', '5B', 'MSP'];
    public const DEFAULT_RESIDENCY = 'Singaporean';
    public const SEX = 'Female';
    public const FIRST_NAME = 'Synthetic';
    public const PUBPID_PREFIX = 'SYN-';

    /** Pubpid suffix and age in years; the residency value is the default unless one is named in RESIDENCY_EXCEPTIONS. */
    private const AGES = [
        'P01' => 38,
        'P03' => 56,
        'P06' => 29,
        'P07' => 44,
        'P09' => 7,
        'P10' => 35,
        'P13' => 58,
    ];
    private const RESIDENCY_EXCEPTIONS = ['P07' => 'Permanent Resident'];

    /**
     * @return list<DemoPatient>
     */
    public static function all(): array
    {
        $patients = [];
        foreach (self::AGES as $suffix => $age) {
            $patients[] = new DemoPatient(
                self::PUBPID_PREFIX . $suffix,
                self::FIRST_NAME,
                $suffix,
                $age,
                self::RESIDENCY_EXCEPTIONS[$suffix] ?? self::DEFAULT_RESIDENCY,
            );
        }
        return $patients;
    }

    /**
     * @return list<string>
     */
    public static function pubpids(): array
    {
        return array_map(static fn(DemoPatient $patient): string => $patient->pubpid, self::all());
    }
}
