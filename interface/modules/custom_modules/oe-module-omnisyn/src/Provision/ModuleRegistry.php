<?php

/**
 * The module's registration in the Module Manager tables.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

interface ModuleRegistry
{
    public function isRegistered(): bool;

    /**
     * Adds the modules row (inactive) and its ACL section row, as the Module Manager registration does.
     */
    public function register(): void;

    /**
     * True when the module's SQL was already run (modules.sql_run is 1).
     */
    public function tablesInstalled(): bool;

    /**
     * Runs table.sql through the core upgrade service (guarded, safe to repeat) and records the SQL version.
     * Throws on a failed statement.
     */
    public function runTableSql(): void;

    public function activate(): void;

    public function isActive(): bool;

    public function switchOutboxService(bool $active): void;
}
