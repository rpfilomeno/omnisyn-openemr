<?php

/**
 * In-memory settings store. save() records every call; a null key keeps the stored one, as the real repository does.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use OpenEMR\Modules\OmniSyn\Settings\OmniSynSettings;
use OpenEMR\Modules\OmniSyn\Settings\SettingsRepositoryInterface;

final class InMemorySettingsRepository implements SettingsRepositoryInterface
{
    /** @var list<array{values: array<string, string>, key: ?string}> */
    public array $saves = [];

    public function __construct(public ?string $storedKey = Wire::FAKE_KEY)
    {
    }

    public function load(): OmniSynSettings
    {
        return new OmniSynSettings(
            enabled: true,
            baseUrl: 'https://omnisyn.invalid.example',
            integrationId: Wire::INTEGRATION_ID,
            integrationKey: $this->storedKey ?? '',
            salt: Wire::FAKE_SALT,
            timeoutMs: 3000,
            circuitFailureThreshold: 5,
            circuitCooldownSeconds: 60,
            backoffCapSeconds: 900,
            roleMap: ['Clerks' => 'CLINIC_CLERK'],
            tospCodeTypes: ['TOSP'],
            residencyFieldId: 'residency',
            residencyMap: ['Singaporean' => 'SC'],
            patientTokenOverrides: [],
            siteId: 'default',
        );
    }

    /**
     * @param array<string, string> $values
     */
    public function save(array $values, ?string $integrationKey): void
    {
        $this->saves[] = ['values' => $values, 'key' => $integrationKey];
        if ($integrationKey !== null) {
            $this->storedKey = $integrationKey;
        }
    }

    public function hasIntegrationKey(): bool
    {
        return $this->storedKey !== null && $this->storedKey !== '';
    }
}
