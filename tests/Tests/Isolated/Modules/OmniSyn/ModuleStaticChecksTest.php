<?php

/**
 * Source-level invariants of the OmniSyn module, checked with the PHP tokenizer and plain file reads.
 *
 * Covers plan acceptance criteria 1, 2, 3 (content), 8, 22 (no decision field) and the invariants
 * on superglobals, direct output, exception messages and secrets.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

#[Group('isolated')]
#[Group('omnisyn')]
final class ModuleStaticChecksTest extends TestCase
{
    private static function moduleDir(): string
    {
        return dirname(__DIR__, 5) . '/interface/modules/custom_modules/oe-module-omnisyn';
    }

    /**
     * @return list<string>
     */
    private static function files(string $extension, string $sub = ''): array
    {
        $root = self::moduleDir() . ($sub !== '' ? '/' . $sub : '');
        if (!is_dir($root)) {
            return [];
        }
        $found = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && $file->getExtension() === $extension) {
                $found[] = $file->getPathname();
            }
        }
        sort($found);
        return $found;
    }

    /**
     * @return list<string>
     */
    private function phpFiles(string $sub = ''): array
    {
        $files = self::files('php', $sub);
        $this->assertNotSame([], $files, 'no PHP files found under the module ' . $sub);
        return $files;
    }

    /**
     * @return list<array{0: int|string, 1: string}>
     */
    private static function tokens(string $file): array
    {
        $out = [];
        foreach (token_get_all((string) file_get_contents($file)) as $token) {
            if (is_array($token)) {
                if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT || $token[0] === T_WHITESPACE) {
                    continue;
                }
                $out[] = [$token[0], $token[1]];
            } else {
                $out[] = [$token, $token];
            }
        }
        return $out;
    }

    #[Test]
    public function everySrcFileDeclaresStrictTypes(): void
    {
        foreach ($this->phpFiles('src') as $file) {
            $this->assertMatchesRegularExpression('/^<\?php\b.*?declare\(strict_types=1\);/s', (string) file_get_contents($file), $file);
        }
    }

    #[Test]
    public function noSuperglobalRequestInputOrFilterInputAnywhereInTheModule(): void
    {
        foreach ($this->phpFiles() as $file) {
            foreach (self::tokens($file) as [$id, $text]) {
                if ($id === T_VARIABLE) {
                    $this->assertNotContains($text, ['$_GET', '$_POST', '$_REQUEST', '$_COOKIE', '$_ENV', '$GLOBALS'], $file . ' reads ' . $text);
                }
                if ($id === T_STRING) {
                    $this->assertNotSame('filter_input', $text, $file);
                    $this->assertNotSame('getenv', $text, $file . ' reads the environment at runtime');
                }
            }
        }
    }

    #[Test]
    public function noDirectOutputInSrc(): void
    {
        foreach ($this->phpFiles('src') as $file) {
            foreach (self::tokens($file) as [$id, $text]) {
                $this->assertNotContains($id, [T_ECHO, T_PRINT, T_EXIT, T_INLINE_HTML], $file . ' prints or exits directly: ' . $text);
            }
        }
    }

    #[Test]
    public function exceptionMessagesAreNeverUsedInTheWebLayer(): void
    {
        foreach (self::files('php', 'src/Web') as $file) {
            foreach (self::tokens($file) as [$id, $text]) {
                $this->assertNotSame('getMessage', $text, $file . ' exposes an exception message');
            }
        }
        $this->assertNotSame([], self::files('php', 'src/Web'), 'src/Web is missing');
    }

    #[Test]
    public function theModuleNeverMentionsADecisionFieldOrTheEnvVarNames(): void
    {
        $checked = 0;
        foreach (['php', 'twig', 'js', 'sql', 'json'] as $extension) {
            foreach (self::files($extension) as $file) {
                $content = (string) file_get_contents($file);
                $this->assertStringNotContainsString('decided_by', $content, $file);
                $this->assertStringNotContainsString('OMNISYN_', $content, $file . ': env var names belong in README and the integration test only');
                $checked++;
            }
        }
        $this->assertGreaterThan(5, $checked);
    }

    #[Test]
    public function noEnvironmentValueAppearsInTheModuleOrTheOmniSynTests(): void
    {
        $values = [];
        foreach (['OMNISYN_BASE_URL', 'OMNISYN_INTEGRATION_ID', 'OMNISYN_INTEGRATION_KEY'] as $name) {
            $value = getenv($name);
            if (is_string($value) && strlen($value) >= 6) {
                $values[] = $value;
            }
        }
        $scanned = 0;
        $roots = [self::moduleDir(), __DIR__];
        foreach ($roots as $root) {
            if (!is_dir($root)) {
                continue;
            }
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));
            foreach ($it as $file) {
                if (!$file instanceof \SplFileInfo || !$file->isFile()) {
                    continue;
                }
                $content = (string) file_get_contents($file->getPathname());
                $scanned++;
                foreach ($values as $value) {
                    $this->assertStringNotContainsString($value, $content, 'an environment value is written to ' . $file->getPathname());
                }
            }
        }
        $this->assertGreaterThan(5, $scanned);
    }

    #[Test]
    public function composerJsonIsAnOpenemrModule(): void
    {
        $path = self::moduleDir() . '/composer.json';
        $this->assertFileExists($path);
        $json = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($json);
        $this->assertSame('openemr-module', $json['type'] ?? null);
    }

    #[Test]
    public function tableSqlCreatesTheFourTablesAndTheBackgroundServiceRowIdempotently(): void
    {
        $path = self::moduleDir() . '/table.sql';
        $this->assertFileExists($path);
        $sql = (string) file_get_contents($path);
        foreach (['omnisyn_settings', 'omnisyn_outbox', 'omnisyn_circuit', 'omnisyn_patient_sync'] as $table) {
            $this->assertMatchesRegularExpression('/^#IfNotTable\s+' . $table . '\s*$/m', $sql, $table . ' needs an #IfNotTable guard');
            $this->assertStringContainsString('CREATE TABLE `' . $table . '`', $sql);
        }
        $this->assertMatchesRegularExpression('/^#IfNotRow\s+background_services\s+name\s+OmniSynOutbox\s*$/m', $sql);
        $this->assertStringContainsString("'OpenEMR\\\\Modules\\\\OmniSyn\\\\OutboxTask::run'", $sql, 'static method reference, backslashes escaped for SQL');
        $this->assertStringContainsString("'/interface/modules/custom_modules/oe-module-omnisyn/scripts/outbox_task.php'", $sql);
        $this->assertFileExists(self::moduleDir() . '/scripts/outbox_task.php');
        $this->assertFileExists(self::moduleDir() . '/src/OutboxTask.php');
        $this->assertDoesNotMatchRegularExpression('/\bAFTER\b/', $sql, 'no AFTER in upgrade SQL');
        $this->assertMatchesRegularExpression('/UNIQUE[^;]*idempotency_key/is', $sql, 'repeating a skip must collapse onto one outbox row');
    }

    #[Test]
    public function cleanupSqlDropsTheFourTablesAndTheBackgroundServiceRow(): void
    {
        $path = self::moduleDir() . '/cleanup.sql';
        $this->assertFileExists($path);
        $sql = (string) file_get_contents($path);
        foreach (['omnisyn_settings', 'omnisyn_outbox', 'omnisyn_circuit', 'omnisyn_patient_sync'] as $table) {
            $this->assertMatchesRegularExpression('/DROP TABLE[^;]*' . $table . '/i', $sql, $table);
        }
        $this->assertStringContainsString('OmniSynOutbox', $sql);
    }

    #[Test]
    public function theOutboxTableHasNoFreeTextColumns(): void
    {
        $sql = (string) file_get_contents(self::moduleDir() . '/table.sql');
        $this->assertSame(1, preg_match('/CREATE TABLE `omnisyn_outbox`\s*\((.*?)\)\s*ENGINE/is', $sql, $m), 'omnisyn_outbox definition not found');
        $this->assertDoesNotMatchRegularExpression('/\b(text|mediumtext|longtext|blob)\b/i', $m[1], 'no free-text or blob column in the outbox');
        $this->assertStringNotContainsString('response_body', $m[1]);
        $this->assertStringNotContainsString('request_body', $m[1]);
    }

    #[Test]
    public function readmeNamesTheEnvVarsAndTheScenarioTable(): void
    {
        $path = self::moduleDir() . '/README.md';
        $this->assertFileExists($path);
        $readme = (string) file_get_contents($path);
        foreach (['OMNISYN_BASE_URL', 'OMNISYN_INTEGRATION_ID', 'OMNISYN_INTEGRATION_KEY'] as $name) {
            $this->assertStringContainsString($name, $readme);
        }
        $this->assertMatchesRegularExpression('/scenario/i', $readme);
        $this->assertMatchesRegularExpression('/not run|expected/i', $readme);
    }
}
