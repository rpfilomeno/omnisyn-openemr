<?php

/**
 * Default values for every module setting, in one place.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Settings;

final class Defaults
{
    public const ENABLED = false;
    public const TIMEOUT_MS = 3000;
    public const CIRCUIT_FAILURE_THRESHOLD = 5;
    public const CIRCUIT_COOLDOWN_SECONDS = 60;
    public const BACKOFF_CAP_SECONDS = 900;
    public const BACKOFF_BASE_SECONDS = 60;
    public const OUTBOX_INTERVAL_MINUTES = 5;
    public const OUTBOX_BATCH = 20;
    /** Outgoing calls one user-facing check may spend: patient PUT, validate and one retry. */
    public const CHECK_BUDGET_CALLS = 3;
    /** Extra time the browser waits beyond the server budget before it gives up. */
    public const CHECK_ABORT_MARGIN_MS = 10000;
    public const TOKEN_LIFETIME_SECONDS = 60;
    public const TOKEN_BACKDATE_SECONDS = 5;
    public const SITE_ID = 'default';
}
