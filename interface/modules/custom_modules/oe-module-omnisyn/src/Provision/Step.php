<?php

/**
 * The provisioning steps a report entry belongs to.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

enum Step: string
{
    case Module = 'module';
    case Settings = 'settings';
    case Layout = 'layout';
    case Demo = 'demo';
    case DemoUsers = 'demo_users';
}
