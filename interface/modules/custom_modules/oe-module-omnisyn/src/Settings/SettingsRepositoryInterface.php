<?php

/**
 * Persistence boundary for module settings.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Settings;

interface SettingsRepositoryInterface
{
    public function load(): OmniSynSettings;

    /**
     * Stores plain values by key. A null key leaves the stored integration key unchanged.
     *
     * @param array<string, string> $values
     */
    public function save(array $values, ?string $integrationKey): void;

    public function hasIntegrationKey(): bool;
}
