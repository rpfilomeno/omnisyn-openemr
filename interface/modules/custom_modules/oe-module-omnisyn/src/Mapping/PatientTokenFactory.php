<?php

/**
 * Opaque patient token: salted HMAC of site and pid, or an admin demo override.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Mapping;

final readonly class PatientTokenFactory
{
    private const OVERRIDE_PATTERN = '/^(SYN|OEMR)-[A-Za-z0-9-]{2,40}$/D';

    /**
     * @param array<int, string> $overrides pid => token
     */
    public function __construct(
        private string $salt,
        private string $siteId,
        private array $overrides = [],
    ) {
    }

    public function forPid(int $pid): string
    {
        $override = $this->overrides[$pid] ?? null;
        if ($override !== null && preg_match(self::OVERRIDE_PATTERN, $override) === 1) {
            return $override;
        }
        return 'OEMR-' . substr(hash_hmac('sha256', 'patient|' . $this->siteId . '|' . $pid, $this->salt), 0, 24);
    }
}
