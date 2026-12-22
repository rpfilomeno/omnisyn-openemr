<?php

/**
 * Plan omnisyn-saved-sheet-toolbar, criteria 15, 16 (lists) and 17: the table definition, the cleanup script, the
 * covered-table list, the module version and the placement rules for the new code, read from the files.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance;

require_once dirname(__DIR__) . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Provision\DemoPatientPurger;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class EncounterPanelStaticTest extends TestCase
{
    private const TABLE = 'omnisyn_encounter_panel';

    private static function moduleDir(): string
    {
        return dirname(__DIR__, 6) . '/interface/modules/custom_modules/oe-module-omnisyn';
    }

    private static function read(string $relative): string
    {
        return (string) file_get_contents(self::moduleDir() . '/' . $relative);
    }

    /**
     * The guarded block of the new table: from its #IfNotTable line to the #EndIf.
     */
    private static function block(): string
    {
        self::assertSame(1, preg_match('/^#IfNotTable\s+' . self::TABLE . '\s*$(.*?)^#EndIf\s*$/ms', self::read('table.sql'), $m), 'table.sql needs an #IfNotTable ' . self::TABLE . ' ... #EndIf block');
        return $m[1];
    }

    /**
     * @return array<string, string> column name => the full column line without the trailing comma
     */
    private static function columns(): array
    {
        self::assertSame(1, preg_match('/CREATE TABLE `' . self::TABLE . '`\s*\((.*?)\)\s*ENGINE/is', self::block(), $m), 'CREATE TABLE definition not found');
        $columns = [];
        foreach (preg_split('/\R/', $m[1]) ?: [] as $line) {
            if (preg_match('/^\s*`([a-z_]+)`\s+(.*?),?\s*$/', $line, $c) === 1) {
                $columns[$c[1]] = $c[2];
            }
        }
        return $columns;
    }

    /**
     * @return list<string> relative paths of the PHP files under src/Panel
     */
    private static function panelFiles(): array
    {
        $dir = self::moduleDir() . '/src/Panel';
        self::assertDirectoryExists($dir);
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                $files[] = 'src/Panel/' . substr($file->getPathname(), strlen($dir) + 1);
            }
        }
        sort($files);
        self::assertNotSame([], $files);
        return $files;
    }

    #[Test]
    public function tableSqlCreatesTheTableWithAGuardInnoDbAndATableComment(): void
    {
        $sql = self::read('table.sql');
        $this->assertMatchesRegularExpression('/^#IfNotTable\s+' . self::TABLE . '\s*$/m', $sql);
        $this->assertStringContainsString('CREATE TABLE `' . self::TABLE . '`', $sql);
        $this->assertMatchesRegularExpression('/\)\s*ENGINE\s*=\s*InnoDB\b[^;]*\bCOMMENT\s*=?\s*\'[^\']{5,}\'\s*;/i', self::block(), 'ENGINE = InnoDB and a table COMMENT');
        $this->assertSame(1, substr_count($sql, 'CREATE TABLE `' . self::TABLE . '`'), 'defined once');
    }

    #[Test]
    public function theTableHasExactlyTheDesignedColumnsWithTheirTypes(): void
    {
        $columns = self::columns();

        $this->assertSame(['id', 'pid', 'encounter', 'claim_type', 'care_setting', 'updated_by', 'updated_at'], array_keys($columns));
        $this->assertMatchesRegularExpression('/^bigint\(20\) NOT NULL AUTO_INCREMENT\b/i', $columns['id']);
        $this->assertMatchesRegularExpression('/^bigint\(20\) NOT NULL\b(?!.*AUTO_INCREMENT)/i', $columns['pid']);
        $this->assertMatchesRegularExpression('/^bigint\(20\) NOT NULL\b(?!.*AUTO_INCREMENT)/i', $columns['encounter']);
        $this->assertMatchesRegularExpression('/^varchar\(32\) DEFAULT NULL\b/i', $columns['claim_type']);
        $this->assertMatchesRegularExpression('/^varchar\(32\) DEFAULT NULL\b/i', $columns['care_setting']);
        $this->assertMatchesRegularExpression('/^varchar\(64\) NOT NULL\b/i', $columns['updated_by']);
        $this->assertMatchesRegularExpression('/^datetime NOT NULL\b/i', $columns['updated_at']);
    }

    #[Test]
    public function everyColumnCarriesAComment(): void
    {
        foreach (self::columns() as $name => $definition) {
            $this->assertMatchesRegularExpression('/\bCOMMENT\s+\'[^\']{3,}\'/i', $definition, 'column ' . $name . ' needs a COMMENT');
        }
    }

    #[Test]
    public function theTableHasAPrimaryKeyOnIdAndAUniqueKeyOnPidAndEncounter(): void
    {
        $block = self::block();

        $this->assertMatchesRegularExpression('/PRIMARY KEY\s*\(`id`\)/i', $block);
        $this->assertMatchesRegularExpression('/UNIQUE KEY\s+`?[a-z_]+`?\s*\(\s*`pid`\s*,\s*`encounter`\s*\)/i', $block);
    }

    #[Test]
    public function theTableHasNoFreeTextBlobForeignKeyOrAfterAndNoTrailingLineComment(): void
    {
        $block = self::block();

        $this->assertDoesNotMatchRegularExpression('/\b(text|tinytext|mediumtext|longtext|blob|json)\b\s*(NOT NULL|DEFAULT|COMMENT|,)/i', preg_replace('/COMMENT\s+\'[^\']*\'/i', '', $block) ?? '');
        $this->assertDoesNotMatchRegularExpression('/FOREIGN KEY|REFERENCES/i', $block);
        $this->assertDoesNotMatchRegularExpression('/\bAFTER\b/', self::read('table.sql'));
        foreach (preg_split('/\R/', $block) ?: [] as $line) {
            $this->assertDoesNotMatchRegularExpression('/\S.*--/', preg_replace('/\'[^\']*\'/', '', $line) ?? '', 'a statement line must not end in a -- comment: ' . $line);
        }
        $this->assertMatchesRegularExpression('/;\s*$/', rtrim($block), 'the statement ends with a semicolon at a line end');
    }

    #[Test]
    public function theExistingTablesInTableSqlAreUntouched(): void
    {
        $sql = self::read('table.sql');
        foreach (['omnisyn_settings', 'omnisyn_outbox', 'omnisyn_circuit', 'omnisyn_patient_sync'] as $table) {
            $this->assertMatchesRegularExpression('/^#IfNotTable\s+' . $table . '\s*$/m', $sql, $table);
        }
        $this->assertSame(5, preg_match_all('/^#IfNotTable\s+omnisyn_[a-z_]+\s*$/m', $sql), 'the four old tables plus the new one');
    }

    #[Test]
    public function cleanupSqlDropsTheTableAndStillDropsTheOthers(): void
    {
        $sql = self::read('cleanup.sql');

        $this->assertMatchesRegularExpression('/^DROP TABLE IF EXISTS `' . self::TABLE . '`;\s*$/m', $sql);
        foreach (['omnisyn_settings', 'omnisyn_outbox', 'omnisyn_circuit', 'omnisyn_patient_sync'] as $table) {
            $this->assertStringContainsString('`' . $table . '`', $sql);
        }
    }

    #[Test]
    public function theDemoPurgerCoversTheTableAndTheReadmeListsIt(): void
    {
        $this->assertContains(self::TABLE, DemoPatientPurger::COVERED_TABLES);
        $this->assertNotContains(self::TABLE, DemoPatientPurger::NOT_COVERED_TABLES);
        $this->assertStringContainsString('`' . self::TABLE . '`', self::read('README.md'));
    }

    #[Test]
    public function theModuleVersionIsRaisedSoTheModuleManagerOffersTheSqlUpgrade(): void
    {
        $text = self::read('version.php');
        $parts = [];
        foreach (['major', 'minor', 'patch'] as $part) {
            $this->assertSame(1, preg_match('/\$v_' . $part . "\\s*=\\s*'(\\d+)'/", $text, $m));
            $parts[] = $m[1];
        }
        $this->assertSame(1, preg_match('/\$v_database\s*=\s*(\d+)/', $text, $db));
        $raised = version_compare(implode('.', $parts), '0.1.0', '>') || (int) $db[1] > 1;
        $this->assertTrue($raised, 'the version before this change was 0.1.0 with v_database 1; one of them must go up');
    }

    #[Test]
    public function theNewPanelClassesHaveStrictTypesTheLicenseTagAndNoForbiddenConstructs(): void
    {
        $required = ['src/Panel/EncounterPanelRepositoryInterface.php', 'src/Panel/StoredPanel.php', 'src/Panel/SavedSheetPanel.php'];
        $files = self::panelFiles();
        foreach ($required as $file) {
            $this->assertContains($file, $files, $file);
        }
        foreach (array_merge($files, ['src/Web/CheckController.php']) as $file) {
            $text = self::read($file);
            $code = (string) preg_replace('#/\*.*?\*/#s', '', $text);
            $this->assertStringContainsString('declare(strict_types=1);', $text, $file);
            $this->assertMatchesRegularExpression('#@license\s+https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3#', $text, $file);
            $this->assertDoesNotMatchRegularExpression('/\$_(GET|POST|REQUEST|COOKIE|FILES|SERVER|SESSION)\b|\$GLOBALS\b|filter_input\s*\(/', $code, $file);
            $this->assertDoesNotMatchRegularExpression('/catch\s*\(\s*\\\\?(Throwable|Exception|Error)\b/', $code, $file . ' catches a broad type');
            $this->assertStringNotContainsString('getMessage', $code, $file . ' must not use an exception message');
            $this->assertDoesNotMatchRegularExpression('/\b(echo|print)\b\s/', $code, $file . ' prints');
        }
    }

    #[Test]
    public function sqlLivesOnlyInQueryUtilsNowdocsInThePanelClasses(): void
    {
        $sawQueryUtils = false;
        foreach (self::panelFiles() as $file) {
            $text = self::read($file);
            $withoutNowdocs = (string) preg_replace("/<<<'SQL'.*?^\\s*SQL\\b/ms", '', $text);
            $code = (string) preg_replace('#/\*.*?\*/#s', '', $withoutNowdocs);
            $this->assertDoesNotMatchRegularExpression('/[\'"]\s*(SELECT|INSERT|UPDATE|DELETE|REPLACE)\b/i', $code, $file . ' has SQL outside a nowdoc');
            $this->assertDoesNotMatchRegularExpression('/(?<![:>\w])sql(Statement|Query|Insert|FetchArray)\s*\(|\$GLOBALS\[.adodb.\]|->query\(|->exec\(/', $code, $file . ' bypasses QueryUtils');
            if (str_contains($text, self::TABLE)) {
                $sawQueryUtils = true;
                $this->assertStringContainsString('QueryUtils', $text, $file . ' names the table, so it must go through QueryUtils');
                $this->assertStringContainsString("<<<'SQL'", $text, $file);
            }
        }
        $this->assertTrue($sawQueryUtils, 'a QueryUtils implementation of the repository exists under src/Panel');
    }

    #[Test]
    public function aRepositoryImplementationUsesTheUpsertOnTheUniqueKey(): void
    {
        $all = '';
        foreach (self::panelFiles() as $file) {
            $all .= self::read($file);
        }
        $this->assertMatchesRegularExpression('/INSERT\s+INTO\s+`?' . self::TABLE . '`?/i', $all);
        $this->assertMatchesRegularExpression('/ON\s+DUPLICATE\s+KEY\s+UPDATE/i', $all);
        $this->assertMatchesRegularExpression('/DELETE\s+FROM\s+`?' . self::TABLE . '`?/i', $all, 'two empty values delete the row');
    }

    #[Test]
    public function noCoreFileNamesAModuleClass(): void
    {
        $root = dirname(__DIR__, 6);
        $hits = [];
        foreach (['src', 'library', 'templates'] as $sub) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $sub, RecursiveDirectoryIterator::SKIP_DOTS));
            foreach ($it as $file) {
                if (!$file instanceof \SplFileInfo || !$file->isFile() || !in_array($file->getExtension(), ['php', 'twig'], true)) {
                    continue;
                }
                if (preg_match('/OpenEMR\\\\+Modules\\\\+OmniSyn\\\\+Panel\\b/', (string) file_get_contents($file->getPathname())) === 1) {
                    $hits[] = substr($file->getPathname(), strlen($root) + 1);
                }
            }
        }
        $this->assertSame([], $hits);
    }
}
