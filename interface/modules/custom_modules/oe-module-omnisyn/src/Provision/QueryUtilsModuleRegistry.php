<?php

/**
 * ModuleRegistry over the modules and module_acl_sections tables.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\InfoTxt;
use OpenEMR\Modules\OmniSyn\BackgroundServiceSwitch;
use OpenEMR\Services\Utils\SQLUpgradeService;

final readonly class QueryUtilsModuleRegistry implements ModuleRegistry
{
    private const MODULE_TYPE_CUSTOM = 0;

    /**
     * @param string $directory module directory name, as stored in modules.mod_directory
     * @param string $moduleRoot absolute path of the module directory (info.txt, version.php, table.sql)
     */
    public function __construct(
        private string $directory,
        private string $moduleRoot,
        private BackgroundServiceSwitch $service,
    ) {
    }

    /**
     * Registered means both the modules row and its ACL section row exist, so a run that stopped between the two
     * inserts is registered again (and repaired) on the next run.
     */
    public function isRegistered(): bool
    {
        return $this->present(
            <<<'SQL'
            SELECT COUNT(*) AS present FROM modules
            INNER JOIN module_acl_sections ON module_acl_sections.module_id = modules.mod_id
            WHERE modules.mod_directory = ?
            SQL
        );
    }

    /**
     * Adds whichever of the two rows is missing, in one transaction. Writes nothing when both exist. The registry is
     * only called at the top level of a provisioning run, never inside another transaction, so a plain transaction is
     * enough (and it exists in released images that predate the nesting-safe variant).
     */
    public function register(): void
    {
        $name = InfoTxt::read($this->moduleRoot . '/info.txt')->name ?? $this->directory;
        QueryUtils::inTransaction(function () use ($name): void {
            if (!$this->modulesRowExists()) {
                $this->insertModulesRow($name);
            }
            $modId = QueryUtils::fetchSingleValue(
                <<<'SQL'
                SELECT mod_id FROM modules
                WHERE mod_directory = ?
                SQL,
                'mod_id',
                [$this->directory]
            );
            if (!is_numeric($modId)) {
                throw new \RuntimeException('The module row could not be read back after registration.');
            }
            $aclRows = QueryUtils::fetchSingleValue(
                <<<'SQL'
                SELECT COUNT(*) AS present FROM module_acl_sections
                WHERE module_id = ?
                SQL,
                'present',
                [(int) $modId]
            );
            if (is_numeric($aclRows) && (int) $aclRows > 0) {
                return;
            }
            QueryUtils::sqlStatementThrowException(
                <<<'SQL'
                INSERT INTO module_acl_sections (
                    section_id, section_name, parent_section, section_identifier, module_id
                )
                VALUES (?, ?, 0, ?, ?)
                SQL,
                [(int) $modId, $name, strtolower($this->directory), (int) $modId]
            );
        });
    }

    private function modulesRowExists(): bool
    {
        return $this->present(
            <<<'SQL'
            SELECT COUNT(*) AS present FROM modules
            WHERE mod_directory = ?
            SQL
        );
    }

    private function insertModulesRow(string $name): void
    {
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            INSERT INTO modules (
                mod_name,
                mod_active,
                mod_ui_name,
                mod_relative_link,
                mod_directory,
                directory,
                type,
                sql_version,
                acl_version,
                date
            )
            VALUES (?, 0, ?, ?, ?, '', ?, '', '', NOW())
            SQL,
            [
                $name,
                ucwords(strtolower($this->directory)),
                strtolower($this->directory . '/index.php'),
                $this->directory,
                self::MODULE_TYPE_CUSTOM,
            ]
        );
    }

    public function tablesInstalled(): bool
    {
        return $this->present(
            <<<'SQL'
            SELECT COUNT(*) AS present FROM modules
            WHERE mod_directory = ? AND sql_run = 1
            SQL
        );
    }

    public function runTableSql(): void
    {
        $upgrade = new SQLUpgradeService();
        $upgrade->setThrowExceptionOnError(true);
        $upgrade->setRenderOutputToScreen(false);
        $upgrade->upgradeFromSqlFile('table.sql', $this->moduleRoot);
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            UPDATE modules SET sql_run = 1, sql_version = ?
            WHERE mod_directory = ?
            SQL,
            [$this->sqlVersion(), $this->directory]
        );
    }

    public function activate(): void
    {
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            UPDATE modules SET mod_active = 1
            WHERE mod_directory = ?
            SQL,
            [$this->directory]
        );
    }

    public function isActive(): bool
    {
        return $this->present(
            <<<'SQL'
            SELECT COUNT(*) AS present FROM modules
            WHERE mod_directory = ? AND mod_active = 1
            SQL
        );
    }

    public function switchOutboxService(bool $active): void
    {
        $this->service->set($active);
    }

    /**
     * @param non-empty-string $sql a COUNT(*) AS present query with one placeholder for the module directory
     */
    private function present(string $sql): bool
    {
        $count = QueryUtils::fetchSingleValue($sql, 'present', [$this->directory]);
        return is_numeric($count) && (int) $count > 0;
    }

    /**
     * The "major.minor.patch" string the Module Manager records as the SQL version, read from version.php.
     */
    private function sqlVersion(): string
    {
        $contents = file_get_contents($this->moduleRoot . '/version.php');
        $parts = [];
        foreach (['major', 'minor', 'patch'] as $part) {
            if ($contents === false || preg_match('/\$v_' . $part . "\\s*=\\s*'(\\d+)'/", $contents, $found) !== 1) {
                throw new \RuntimeException('The module version file has no ' . $part . ' number.');
            }
            $parts[] = $found[1];
        }
        return implode('.', $parts);
    }
}
