<?php

/**
 * Why a patient cannot be sent to OmniSyn. These are local states, not skipped checks.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Patient;

enum SetupIssue: string
{
    case ResidencyFieldUnset = 'RESIDENCY_FIELD_UNSET';
    case ResidencyNotRecorded = 'RESIDENCY_NOT_RECORDED';
    case ResidencyUnmapped = 'RESIDENCY_UNMAPPED';
    case PatientNotFound = 'PATIENT_NOT_FOUND';
    case AgeUnavailable = 'AGE_UNAVAILABLE';
}
