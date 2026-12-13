<?php

/**
 * Whether the demo reset button exists on this stack.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

enum DemoResetMode
{
    case Off;
    case On;

    /**
     * On only when the demo seed flag is exactly 1: byte for byte, not trimmed (unlike provisioning). That flag is the
     * only operator-set marker that says this stack holds synthetic data only. The reader gives null for an unset or
     * blank variable, so a blank value is Off.
     */
    public static function fromEnv(EnvReader $env): self
    {
        return $env->get(EnvVar::SEED_DEMO) === '1' ? self::On : self::Off;
    }
}
