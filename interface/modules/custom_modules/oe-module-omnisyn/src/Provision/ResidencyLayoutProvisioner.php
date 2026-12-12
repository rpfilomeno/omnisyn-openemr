<?php

/**
 * Provisioning step 3: the patient_data column and demographics layout row for the residency field.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

use OpenEMR\Modules\OmniSyn\Settings\SettingsRules;

final readonly class ResidencyLayoutProvisioner
{
    private const TITLE = 'Citizenship';

    public function __construct(private LayoutStore $store, private SettingsRules $rules)
    {
    }

    /**
     * Acts only when the stored residency field is the one the environment asks for, so an admin's own choice is
     * never extended. An existing column or layout row is left as it is.
     *
     * @param string|null $envField the field the environment asks for (value or default), null when refused or not set
     * @param string|null $storedField the field currently stored in the settings
     */
    public function apply(?string $envField, ?string $storedField): ProvisionReport
    {
        $report = new ProvisionReport();
        if ($envField === null || $envField !== $storedField || !$this->rules->isValidFieldId($envField)) {
            return $report->with(Step::Layout, 'residency_field', Outcome::Skipped);
        }

        if ($this->store->columnExists($envField)) {
            $report = $report->with(Step::Layout, 'column', Outcome::AlreadyPresent);
        } else {
            $this->store->addColumn($envField);
            $report = $report->with(Step::Layout, 'column', Outcome::Applied);
        }

        if ($this->store->layoutRowExists($envField)) {
            return $report->with(Step::Layout, 'layout_row', Outcome::AlreadyPresent);
        }
        $group = $this->store->demographicsGroup();
        if ($group === null) {
            return $report->with(Step::Layout, 'layout_row', Outcome::Skipped);
        }
        $this->store->addTextField($envField, self::TITLE, $group);
        return $report->with(Step::Layout, 'layout_row', Outcome::Applied);
    }
}
