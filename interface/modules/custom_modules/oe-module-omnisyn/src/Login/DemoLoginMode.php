<?php

/**
 * How the demo login picker behaves, parsed once from the environment.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Login;

use OpenEMR\Modules\OmniSyn\Provision\EnvReader;
use OpenEMR\Modules\OmniSyn\Provision\EnvVar;

enum DemoLoginMode
{
    case Off;
    /** The dropdown fills the username only. */
    case UsernameOnly;
    /** The dropdown also fills the password field with the demo password, which then sits in the page. */
    case Prefill;

    /**
     * The picker needs both the picker flag and the demo seed flag; anything unexpected is Off.
     */
    public static function fromEnv(EnvReader $env): self
    {
        $seed = $env->get(EnvVar::SEED_DEMO);
        if ($seed === null || trim($seed) !== '1') {
            return self::Off;
        }
        return match ($env->get(EnvVar::DEMO_LOGIN_PICKER)) {
            '1' => self::UsernameOnly,
            'prefill' => self::Prefill,
            default => self::Off,
        };
    }
}
