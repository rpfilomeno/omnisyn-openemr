<?php

/**
 * Reads and writes the patient_data column and demographics layout row behind the residency field.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

interface LayoutStore
{
    public function columnExists(string $field): bool;

    /**
     * Adds a TEXT column to patient_data, as the layout editor does for a new demographics field.
     */
    public function addColumn(string $field): void;

    public function layoutRowExists(string $field): bool;

    /**
     * The group a new demographics field goes into: the group of the core language field, else the lowest
     * demographics group. Null when the demographics layout has no row at all.
     */
    public function demographicsGroup(): ?string;

    /**
     * Inserts a text field row into the demographics layout, after the last field of the group.
     */
    public function addTextField(string $field, string $title, string $group): void;
}
