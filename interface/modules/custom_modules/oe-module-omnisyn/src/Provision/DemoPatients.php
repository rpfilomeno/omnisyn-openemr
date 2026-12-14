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
    public const CODES = ['1B', '1C', '2B', '2C', '3A', '3B', '4A', '5A', '5B', '7C', 'MSP'];
    public const SEX = 'Female';
    public const FIRST_NAME = 'Synthetic';
    public const PUBPID_PREFIX = 'SYN-';

    /** Stored residency text for each residency code the catalogue uses; the single place these texts are defined. */
    private const RESIDENCY_TEXTS = [
        'SC' => 'Singaporean',
        'PR' => 'Permanent Resident',
        'EP' => 'Employment Pass',
        'MDW' => 'Migrant Domestic Worker',
    ];

    /** Pubpid suffix and age in years; the residency is SC unless one is named in RESIDENCY_EXCEPTIONS. */
    private const AGES = [
        'P01' => 38,
        'P02' => 32,
        'P03' => 56,
        'P04' => 78,
        'P05' => 68,
        'P06' => 29,
        'P07' => 44,
        'P08' => 41,
        'P09' => 7,
        'P10' => 35,
        'P11' => 72,
        'P12' => 31,
        'P13' => 58,
        'P14' => 61,
        'P15' => 44,
        'P16' => 34,
    ];
    private const DEFAULT_RESIDENCY_CODE = 'SC';
    private const RESIDENCY_EXCEPTIONS = ['P07' => 'PR', 'P08' => 'EP', 'P12' => 'MDW'];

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
                self::RESIDENCY_TEXTS[self::RESIDENCY_EXCEPTIONS[$suffix] ?? self::DEFAULT_RESIDENCY_CODE],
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

    /**
     * The residency text to residency code pairs of every code the catalogue uses, for the residency map.
     *
     * @return array<string, string> stored residency text => SC|PR|EP|MDW
     */
    public static function residencyMap(): array
    {
        return array_flip(self::RESIDENCY_TEXTS);
    }
}
