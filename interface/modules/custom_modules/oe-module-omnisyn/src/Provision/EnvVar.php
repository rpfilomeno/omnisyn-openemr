<?php

/**
 * The provisioning variables. This is the only file that holds their names.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

enum EnvVar: string
{
    case BASE_URL = 'OMNISYN_BASE_URL';
    case INTEGRATION_ID = 'OMNISYN_INTEGRATION_ID';
    case INTEGRATION_KEY = 'OMNISYN_INTEGRATION_KEY';
    case ROLE_MAP = 'OMNISYN_ROLE_MAP';
    case TOSP_CODE_TYPE = 'OMNISYN_TOSP_CODE_TYPE';
    case RESIDENCY_FIELD = 'OMNISYN_RESIDENCY_FIELD';
    case RESIDENCY_MAP = 'OMNISYN_RESIDENCY_MAP';
    case PATIENT_TOKEN_OVERRIDES = 'OMNISYN_PATIENT_TOKEN_OVERRIDES';
    case KILL_SWITCH = 'OMNISYN_KILL_SWITCH';
    case SEED_DEMO = 'OMNISYN_SEED_DEMO';
    case DEMO_PASSWORD = 'OMNISYN_DEMO_PASSWORD';
    case DEMO_LOGIN_PICKER = 'OMNISYN_DEMO_LOGIN_PICKER';
}
