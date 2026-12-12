<?php

/**
 * Immutable snapshot of the module settings. Secrets are redacted from debug output.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Settings;

final readonly class OmniSynSettings
{
    /**
     * @param array<string, string> $roleMap ACL group title => CLINIC_CLERK|CLINIC_DOCTOR
     * @param list<string> $tospCodeTypes billing code types that hold TOSP codes
     * @param array<string, string> $residencyMap raw patient value => SC|PR|EP|MDW
     * @param array<int, string> $patientTokenOverrides pid => token (optional demo mapping)
     */
    public function __construct(
        public bool $enabled,
        public string $baseUrl,
        public string $integrationId,
        public string $integrationKey,
        public string $salt,
        public int $timeoutMs,
        public int $circuitFailureThreshold,
        public int $circuitCooldownSeconds,
        public int $backoffCapSeconds,
        public array $roleMap,
        public array $tospCodeTypes,
        public ?string $residencyFieldId,
        public array $residencyMap,
        public array $patientTokenOverrides,
        public string $siteId,
    ) {
    }

    public function hasCredentials(): bool
    {
        return $this->baseUrl !== '' && $this->integrationId !== '' && $this->integrationKey !== '';
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['enabled' => $this->enabled ? 'yes' : 'no', 'secrets' => 'redacted'];
    }
}
