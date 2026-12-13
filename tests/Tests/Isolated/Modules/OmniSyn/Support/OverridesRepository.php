<?php

/**
 * Test double: settings repository with settable token overrides, recording every save.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use OpenEMR\Modules\OmniSyn\Settings\OmniSynSettings;
use OpenEMR\Modules\OmniSyn\Settings\SettingsRepository;
use OpenEMR\Modules\OmniSyn\Settings\SettingsRepositoryInterface;

final class OverridesRepository implements SettingsRepositoryInterface
{
    /** @var list<array{values: array<string, string>, key: ?string}> */
    public array $saves = [];

    /**
     * @param array<int, string> $overrides pid => token
     */
    public function __construct(public array $overrides = [])
    {
    }

    public function load(): OmniSynSettings
    {
        return new OmniSynSettings(
            enabled: true,
            baseUrl: 'https://omnisyn.invalid.example',
            integrationId: Wire::INTEGRATION_ID,
            integrationKey: Wire::FAKE_KEY,
            salt: Wire::FAKE_SALT,
            timeoutMs: 3000,
            circuitFailureThreshold: 5,
            circuitCooldownSeconds: 60,
            backoffCapSeconds: 900,
            roleMap: [],
            tospCodeTypes: ['TOSP'],
            residencyFieldId: 'residency',
            residencyMap: ['Singaporean' => 'SC'],
            patientTokenOverrides: $this->overrides,
            siteId: 'default',
        );
    }

    /**
     * @param array<string, string> $values
     */
    public function save(array $values, ?string $integrationKey): void
    {
        $this->saves[] = ['values' => $values, 'key' => $integrationKey];
        if (isset($values[SettingsRepository::KEY_TOKEN_OVERRIDES])) {
            $decoded = json_decode($values[SettingsRepository::KEY_TOKEN_OVERRIDES], true, 512, JSON_THROW_ON_ERROR);
            $this->overrides = [];
            if (is_array($decoded)) {
                foreach ($decoded as $pid => $token) {
                    if (is_string($token)) {
                        $this->overrides[(int) $pid] = $token;
                    }
                }
            }
        }
    }

    public function hasIntegrationKey(): bool
    {
        return true;
    }
}
