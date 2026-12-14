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
                    // $_GET is allowed only in bin/provision.php (the CLI site selector), see the allow-list test.
                    $this->assertNotContains($text, ['$_POST', '$_REQUEST', '$_COOKIE', '$_ENV', '$GLOBALS'], $file . ' reads ' . $text);
                    if ($file !== self::moduleDir() . '/bin/provision.php') {
                        $this->assertNotSame('$_GET', $text, $file . ' reads $_GET outside bin/provision.php');
                    }
                }
                if ($id === T_STRING) {
                    $this->assertNotSame('filter_input', $text, $file);
                    if ($file !== self::moduleDir() . '/src/Provision/ProcessEnvReader.php') {
                        $this->assertNotSame('getenv', $text, $file . ' reads the environment outside ProcessEnvReader');
                    }
                    $this->assertNotSame('putenv', $text, $file . ' writes the environment');
                }
            }
        }
    }

    /**
     * Plan 15 / R1: the provisioning feature needs getenv, the OMNISYN_ literals and one $_GET write exactly once.
     * The allow-list is asserted as an exact set, so a new reader in any other file fails here.
     */
    #[Test]
    public function theEnvironmentSeamsAreExactlyTheThreeAllowListedFiles(): void
    {
        $getenv = [];
        $get = [];
        $prefix = [];
        foreach ($this->phpFiles() as $file) {
            $relative = substr($file, strlen(self::moduleDir()) + 1);
            foreach (self::tokens($file) as [$id, $text]) {
                if ($id === T_STRING && $text === 'getenv') {
                    $getenv[$relative] = true;
                }
                if ($id === T_VARIABLE && $text === '$_GET') {
                    $get[$relative] = true;
                }
            }
            if (str_contains((string) file_get_contents($file), 'OMNISYN_')) {
                $prefix[$relative] = true;
            }
        }
        $this->assertSame(['src/Provision/ProcessEnvReader.php'], array_keys($getenv), 'getenv only in ProcessEnvReader');
        $this->assertSame(['bin/provision.php'], array_keys($get), '$_GET only in bin/provision.php');
        $this->assertSame(['src/Provision/EnvVar.php'], array_keys($prefix), 'OMNISYN_ only in EnvVar');
    }

    #[Test]
    public function bootstrapAndTheRuntimeSettingsFactoryNeverReferenceTheEnvReader(): void
    {
        $bootstrap = (string) file_get_contents(self::moduleDir() . '/src/Bootstrap.php');
        foreach (['EnvReader', 'EnvVar', 'ProcessEnvReader'] as $name) {
            $this->assertStringNotContainsString($name, $bootstrap, 'Bootstrap must not touch the environment');
        }
        $factory = (string) file_get_contents(self::moduleDir() . '/src/ServiceFactory.php');
        $lines = explode("\n", $factory);
        $start = null;
        foreach ($lines as $i => $line) {
            if (preg_match('/function\s+settings\s*\(/', $line) === 1) {
                $start = $i;
                break;
            }
        }
        $this->assertNotNull($start, 'ServiceFactory::settings() not found');
        $body = [];
        $depth = 0;
        $opened = false;
        for ($i = $start; $i < count($lines); $i++) {
            $body[] = $lines[$i];
            $depth += substr_count($lines[$i], '{') - substr_count($lines[$i], '}');
            $opened = $opened || str_contains($lines[$i], '{');
            if ($opened && $depth <= 0) {
                break;
            }
        }
        $text = implode("\n", $body);
        foreach (['EnvReader', 'EnvVar', 'ProcessEnvReader', 'provisioner'] as $name) {
            $this->assertStringNotContainsString($name, $text, 'ServiceFactory::settings() must not touch the environment');
        }
    }

    /**
     * Plan 21: the core menu definition is not edited; the link comes from a MenuEvent listener.
     */
    #[Test]
    public function theCoreStandardMenuIsByteIdenticalToMaster(): void
    {
        $path = dirname(__DIR__, 5) . '/interface/main/tabs/menu/menus/standard.json';
        $content = (string) file_get_contents($path);
        $blobHash = sha1('blob ' . strlen($content) . "\0" . $content);
        $this->assertSame('b6d12ab55dd5e62d71c7fc705fbdcaba2b92fd76', $blobHash);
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
                if ($file !== self::moduleDir() . '/src/Provision/EnvVar.php') {
                    $this->assertStringNotContainsString('OMNISYN_', $content, $file . ': env var names belong in EnvVar, the README and the integration test only');
                }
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

    /**
     * Plan 2.1 C and criterion 31: the example sidecar passes the OMNISYN_ variables by bare name only.
     */
    #[Test]
    public function theExampleComposeSidecarPassesTheEnvironmentByBareNameOnly(): void
    {
        $path = self::moduleDir() . '/docker/compose.provision.example.yml';
        $this->assertFileExists($path);
        $this->assertStringNotContainsString('=', implode('', array_filter(
            explode("\n", (string) file_get_contents($path)),
            static fn (string $line): bool => preg_match('/^\s*-\s*OMNISYN_/', $line) === 1
        )), 'a variable is passed with a value');
        $parsed = \Symfony\Component\Yaml\Yaml::parseFile($path);
        $this->assertIsArray($parsed);
        $services = $parsed['services'] ?? null;
        $this->assertIsArray($services);
        $sidecar = $services['omnisyn-provision'] ?? null;
        $this->assertIsArray($sidecar);
        $environment = $sidecar['environment'] ?? null;
        $this->assertIsArray($environment);
        $names = [];
        foreach ($environment as $key => $value) {
            if (is_int($key)) {
                $this->assertIsString($value);
                $names[] = $value;
                continue;
            }
            $this->assertNull($value, $key . ' carries a value');
            $names[] = $key;
        }
        $this->assertNotSame([], $names);
        foreach ($names as $name) {
            $this->assertMatchesRegularExpression('/^OMNISYN_[A-Z_]+$/D', $name, 'only bare OMNISYN_ names, no value');
        }
        $this->assertSame(['openemr'], $sidecar['volumes_from'] ?? null);
        $this->assertSame('on-failure:3', $sidecar['restart'] ?? null, 'restart on failure, capped at three tries');
        $this->assertSame([], $sidecar['entrypoint'] ?? null);
        $dependsOn = $sidecar['depends_on'] ?? null;
        $this->assertIsArray($dependsOn);
        $openemr = $dependsOn['openemr'] ?? null;
        $this->assertIsArray($openemr);
        $this->assertSame('service_healthy', $openemr['condition'] ?? null);
    }

    /**
     * `up --wait` on a stack that holds a one-shot sidecar reports failure when the sidecar exits, so neither the
     * compose file's header comment nor the README may recommend it with the sidecar.
     */
    #[Test]
    public function neitherTheComposeHeaderNorTheReadmeRecommendsWaitWithTheSidecar(): void
    {
        $compose = (string) file_get_contents(self::moduleDir() . '/docker/compose.provision.example.yml');
        $warning = '/\b(not|never|avoid|without|don\'t|do not)\b/i';
        $blocks = [];
        $current = '';
        foreach (explode("\n", $compose) as $line) {
            if (str_starts_with(ltrim($line), '#')) {
                $current .= ' ' . $line;
                continue;
            }
            $blocks[] = $current;
            $current = '';
        }
        $blocks[] = $current;
        foreach ($blocks as $block) {
            if (str_contains($block, '--wait')) {
                $this->assertMatchesRegularExpression($warning, $block, 'a --wait mention in the compose comments must be a warning: ' . $block);
            }
        }
        $readme = (string) file_get_contents(self::moduleDir() . '/README.md');
        foreach (preg_split('/\n\s*\n/', $readme) ?: [] as $paragraph) {
            if (str_contains($paragraph, '--wait') && str_contains($paragraph, 'compose.provision')) {
                $this->assertMatchesRegularExpression($warning, $paragraph, 'README recommends --wait with the sidecar: ' . $paragraph);
            }
        }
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
        $this->assertStringContainsString("'OpenEMR\\\\Modules\\\\OmniSyn\\\\run_outbox_task'", $sql, 'namespaced function name (no ::), backslashes escaped for SQL, resolvable by function_exists() and is_callable() runners');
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

    /**
     * Demo users plan, criterion 21: the new classes exist, the new env var name is declared in EnvVar only.
     */
    #[Test]
    public function theDemoUserClassesExistAndTheNewEnvVarIsDeclaredInEnvVarOnly(): void
    {
        foreach (['DemoUser', 'DemoUsers', 'DemoUserSeeder', 'DemoRoleMapMerger', 'DemoUserStore', 'QueryUtilsDemoUserStore', 'PasswordHasher', 'AuthHashPasswordHasher', 'DemoFacility'] as $class) {
            $this->assertFileExists(self::moduleDir() . '/src/Provision/' . $class . '.php', $class);
        }
        $envVar = (string) file_get_contents(self::moduleDir() . '/src/Provision/EnvVar.php');
        $this->assertMatchesRegularExpression("/case\\s+DEMO_PASSWORD\\s*=\\s*'OMNISYN_DEMO_PASSWORD'\\s*;/", $envVar);
        $step = (string) file_get_contents(self::moduleDir() . '/src/Provision/Step.php');
        $this->assertMatchesRegularExpression("/case\\s+DemoUsers\\s*=\\s*'demo_users'\\s*;/", $step);
        foreach ($this->phpFiles() as $file) {
            if ($file !== self::moduleDir() . '/src/Provision/EnvVar.php') {
                $this->assertStringNotContainsString('OMNISYN_DEMO_PASSWORD', (string) file_get_contents($file), $file);
            }
        }
    }

    /**
     * Demo users plan, criterion 21: password hashing, ACL assignment and the user inserts live in the two new
     * Provision implementations only.
     */
    #[Test]
    public function onlyTheDemoUserImplementationsHashPasswordsAssignAclOrInsertUsers(): void
    {
        $allowed = [
            'AuthHash' => ['src/Provision/AuthHashPasswordHasher.php'],
            'setUserAro' => ['src/Provision/QueryUtilsDemoUserStore.php'],
        ];
        $insert = ['src/Provision/QueryUtilsDemoUserStore.php'];
        $found = ['AuthHash' => [], 'setUserAro' => [], 'insert' => []];
        foreach ($this->phpFiles() as $file) {
            $relative = substr($file, strlen(self::moduleDir()) + 1);
            foreach (self::tokens($file) as [$id, $text]) {
                if ($id === T_STRING && $text === 'AuthHash') {
                    $found['AuthHash'][$relative] = true;
                }
                if ($id === T_STRING && $text === 'setUserAro') {
                    $found['setUserAro'][$relative] = true;
                }
                if ($id === T_STRING && $text === 'password_hash') {
                    $this->fail($relative . ' calls password_hash directly; use the core AuthHash');
                }
            }
            if (preg_match('/INSERT\s+INTO\s+`?(users|users_secure)`?[\s(]/i', (string) file_get_contents($file)) === 1) {
                $found['insert'][$relative] = true;
            }
        }
        foreach (array_keys($found['AuthHash']) as $relative) {
            $this->assertContains($relative, $allowed['AuthHash'], 'AuthHash is only for the hasher');
        }
        foreach (array_keys($found['setUserAro']) as $relative) {
            $this->assertContains($relative, $allowed['setUserAro'], 'setUserAro is only for the store');
        }
        foreach (array_keys($found['insert']) as $relative) {
            $this->assertContains($relative, $insert, 'users/users_secure inserts are only for the store');
        }
        $this->assertSame(['src/Provision/AuthHashPasswordHasher.php'], array_keys($found['AuthHash']), 'the hasher wraps core AuthHash');
        $this->assertSame(['src/Provision/QueryUtilsDemoUserStore.php'], array_keys($found['setUserAro']));
        $this->assertSame(['src/Provision/QueryUtilsDemoUserStore.php'], array_keys($found['insert']));
    }

    #[Test]
    public function bothComposeFilesPassTheDemoPasswordByBareNameOnly(): void
    {
        foreach (['docker/compose.provision.example.yml', 'docker/docker-compose.yml'] as $relative) {
            $path = self::moduleDir() . '/' . $relative;
            $this->assertFileExists($path);
            $parsed = \Symfony\Component\Yaml\Yaml::parseFile($path);
            $this->assertIsArray($parsed);
            $services = $parsed['services'] ?? null;
            $this->assertIsArray($services);
            $sidecar = $services['omnisyn-provision'] ?? null;
            $this->assertIsArray($sidecar, $relative);
            $environment = $sidecar['environment'] ?? null;
            $this->assertIsArray($environment, $relative);
            $bare = false;
            foreach ($environment as $key => $value) {
                if ($value === 'OMNISYN_DEMO_PASSWORD' && is_int($key)) {
                    $bare = true;
                }
                if ($key === 'OMNISYN_DEMO_PASSWORD') {
                    $this->assertNull($value, $relative . ': a value is written into the file');
                    $bare = true;
                }
            }
            $this->assertTrue($bare, $relative . ' lists OMNISYN_DEMO_PASSWORD');
            foreach (explode("\n", (string) file_get_contents($path)) as $line) {
                if (preg_match('/^\s*-\s*OMNISYN_DEMO_PASSWORD/', $line) === 1) {
                    $this->assertDoesNotMatchRegularExpression('/=/', $line, $relative . ' passes a value');
                }
            }
        }
    }

    #[Test]
    public function theSingleFileComposeHeaderRepeatsTheDemoWarning(): void
    {
        $header = '';
        foreach (explode("\n", (string) file_get_contents(self::moduleDir() . '/docker/docker-compose.yml')) as $line) {
            if (str_starts_with($line, '#')) {
                $header .= ' ' . $line;
            } elseif (trim($line) !== '') {
                break;
            }
        }
        $this->assertMatchesRegularExpression('/\bOMNISYN_SEED_DEMO\b/', $header);
        $this->assertMatchesRegularExpression('/\bdemo\b[^.]*\bpassword\b|\bpassword\b[^.]*\bdemo\b/i', $header);
        $this->assertMatchesRegularExpression('/WARNING|warning|never/', $header);
        $this->assertMatchesRegularExpression('/real data|real patient|untrusted/i', $header);
        foreach (['Clinicians', 'medical', 'Administrators', 'CLINIC_DOCTOR'] as $keyword) {
            $this->assertStringContainsStringIgnoringCase($keyword, $header, 'the compose header names: ' . $keyword);
        }
    }

    /**
     * Demo users plan, criterion 22: a WARNING section with the required statements, in order.
     */
    #[Test]
    public function theReadmeWarnsAboutTheDemoUsersInTheRequiredOrder(): void
    {
        $readme = (string) file_get_contents(self::moduleDir() . '/README.md');
        $this->assertStringContainsString('OMNISYN_DEMO_PASSWORD', $readme);
        $lines = explode("\n", $readme);
        $start = null;
        foreach ($lines as $i => $line) {
            if (preg_match('/^(#+)\s.*WARNING/', $line) === 1) {
                $start = $i;
                break;
            }
        }
        $this->assertNotNull($start, 'a section headed with the word WARNING');
        $this->assertSame(1, preg_match('/^(#+)/', $lines[$start], $level));
        $section = '';
        for ($i = $start + 1; $i < count($lines); $i++) {
            if (preg_match('/^(#+)\s/', $lines[$i], $m) === 1 && strlen($m[1]) <= strlen($level[1])) {
                break;
            }
            $section .= $lines[$i] . "\n";
        }
        $ordered = [
            'seed opt-in' => '/OMNISYN_SEED_DEMO/',
            'publicly known' => '/publicly known|public(ly)? known|well[- ]known|known credential/i',
            'real data' => '/real (patient )?data/i',
            'untrusted network' => '/untrusted network/i',
            'override' => '/OMNISYN_DEMO_PASSWORD/',
            'never changed on re-run' => '/never (changed|modified|overwritten|updated|touched)|not (changed|modified|touched)|left (as they are|unchanged)/i',
            'expiry' => '/password_expiration_days/',
            'clinicians' => '/Clinicians/',
        ];
        $offset = 0;
        foreach ($ordered as $what => $pattern) {
            $this->assertSame(1, preg_match($pattern, $section, $match, PREG_OFFSET_CAPTURE, $offset), 'WARNING section, in order: ' . $what);
            $offset = (int) $match[0][1] + 1;
        }
        foreach (['demo_clerk', 'demo_doctor', 'demo_billing', 'Front Office', 'Physicians', 'Accounting'] as $name) {
            $this->assertStringContainsString($name, $section, 'the section lists ' . $name);
        }
        foreach (['Clinicians', 'medical', 'Administrators', 'CLINIC_DOCTOR'] as $keyword) {
            $this->assertStringContainsStringIgnoringCase($keyword, $section, 'the WARNING section names the clinical write access and the role spill-over: ' . $keyword);
        }
    }

    /**
     * @return array{0: array<string, mixed>, 1: string} the parsed services of the single-file compose, and its text
     */
    private static function singleFileCompose(): array
    {
        $path = self::moduleDir() . '/docker/docker-compose.yml';
        $text = (string) file_get_contents($path);
        $parsed = \Symfony\Component\Yaml\Yaml::parse($text);
        self::assertIsArray($parsed);
        $services = $parsed['services'] ?? null;
        self::assertIsArray($services);
        $typed = [];
        foreach ($services as $name => $service) {
            $typed[(string) $name] = $service;
        }
        return [$typed, $text];
    }

    /**
     * @return list<string> the non-comment lines of a file
     */
    private static function codeLines(string $text): array
    {
        return array_values(array_filter(
            explode("\n", $text),
            static fn (string $line): bool => preg_match('/^\s*#/', $line) !== 1
        ));
    }

    #[Test]
    public function theResetVolumesTokenIsPassedByBareNameToTheMysqlAndOpenemrServices(): void
    {
        [$services] = self::singleFileCompose();
        foreach (['mysql', 'openemr'] as $name) {
            $service = $services[$name] ?? null;
            $this->assertIsArray($service, $name);
            $environment = $service['environment'] ?? null;
            $this->assertIsArray($environment, $name . ' environment');
            $bare = false;
            foreach ($environment as $key => $value) {
                if ($key === 'OMNISYN_RESET_VOLUMES') {
                    $this->assertNull($value, $name . ': a value is written into the file');
                    $bare = true;
                }
                if (is_int($key) && $value === 'OMNISYN_RESET_VOLUMES') {
                    $bare = true;
                }
                if (is_int($key) && is_string($value)) {
                    $this->assertDoesNotMatchRegularExpression('/^OMNISYN_RESET_VOLUMES\s*=/', $value, $name . ': passes a value');
                }
            }
            $this->assertTrue($bare, $name . ' lists the bare name OMNISYN_RESET_VOLUMES');
        }
    }

    #[Test]
    public function theResetVolumesTokenIsNotInTheOverrideFileAndHasNoNonEmptyDefault(): void
    {
        $override = (string) file_get_contents(self::moduleDir() . '/docker/compose.provision.example.yml');
        foreach (self::codeLines($override) as $line) {
            $this->assertStringNotContainsString('OMNISYN_RESET_VOLUMES', $line, 'the override file must not carry the reset token');
        }
        [, $text] = self::singleFileCompose();
        $this->assertSame(0, preg_match('/\$\{OMNISYN_RESET_VOLUMES:?[-+?=][ \t]*[^}\s]/', $text), 'a non-empty default for the token');
        $this->assertSame(0, preg_match('/OMNISYN_RESET_VOLUMES[ \t]*=[ \t]*[^\s\'"]/', implode("\n", self::codeLines($text))), 'a value assigned to the token');
        $this->assertSame(0, preg_match('/OMNISYN_RESET_VOLUMES:[ \t]*["\']?[^\s"\'#]/', implode("\n", self::codeLines($text))), 'a value assigned to the token in map form');
    }

    #[Test]
    public function theWipeLogicOnlyRunsForANonEmptyTokenAndComparesAgainstTheMarkerFile(): void
    {
        [$services, $text] = self::singleFileCompose();
        $code = implode("\n", self::codeLines($text));
        $this->assertStringContainsString('.omnisyn-reset-token', $code, 'the token is compared against this marker file');
        $this->assertSame(
            1,
            preg_match('/(\[+|\btest)\s+(-n|-z|!\s+-z)\s+"?\$\$?\{?OMNISYN_RESET_VOLUMES\b/', $code),
            'the wrapper tests that the token is non-empty before it does anything'
        );
        foreach (['mysql', 'openemr'] as $name) {
            $service = $services[$name] ?? null;
            $this->assertIsArray($service, $name);
            $wrapper = json_encode([$service['entrypoint'] ?? null, $service['command'] ?? null], JSON_THROW_ON_ERROR);
            $this->assertStringContainsString('OMNISYN_RESET_VOLUMES', $wrapper, $name . ' wraps its start with the reset logic');
            $this->assertStringContainsString('.omnisyn-reset-token', $wrapper, $name);
        }
    }

    #[Test]
    public function theAlwaysValueWipesOnlyANewlyCreatedContainerUsingAContainerLocalMarker(): void
    {
        [$services, $text] = self::singleFileCompose();
        $code = implode("\n", self::codeLines($text));
        $this->assertSame(
            1,
            preg_match('/"\$\$OMNISYN_RESET_VOLUMES"\s*=\s*always\b/', $code),
            'the token value "always" is recognised'
        );
        $this->assertDoesNotMatchRegularExpression('~/(var|vol)[^\s"\']*\.omnisyn-container-seen~', $code, 'the container marker is not in a volume path');
        foreach (['mysql', 'openemr'] as $name) {
            $service = $services[$name] ?? null;
            $this->assertIsArray($service, $name);
            $parts = array_merge((array) ($service['entrypoint'] ?? []), (array) ($service['command'] ?? []));
            $wrapper = implode("\n", array_filter($parts, is_string(...)));
            $this->assertStringContainsString('always', $wrapper, $name);
            $this->assertStringContainsString('new container', $wrapper, $name . ' logs the reason');
            $this->assertStringContainsString('if [ -e /.omnisyn-container-seen ]; then return 0; fi', $wrapper, $name . ' skips the wipe when the marker exists');
            $this->assertStringContainsString(': > /.omnisyn-container-seen', $wrapper, $name . ' writes the marker at the container root');
            $this->assertStringContainsString('[ -n "$$OMNISYN_RESET_VOLUMES" ] || return 0', $wrapper, $name . ' never wipes for an unset or empty token');
        }
        $this->assertGreaterThanOrEqual(2, substr_count($code, 'reason="new container"'));
    }

    #[Test]
    public function noServiceMountsOrUsesTheDockerSocket(): void
    {
        [$services, $text] = self::singleFileCompose();
        foreach ($services as $name => $service) {
            $encoded = json_encode($service, JSON_THROW_ON_ERROR);
            $this->assertStringNotContainsString('docker.sock', $encoded, $name);
            $this->assertStringNotContainsString('DOCKER_HOST', $encoded, $name);
            $this->assertStringNotContainsString('/var/run/docker', $encoded, $name);
        }
        $this->assertStringNotContainsString('docker.sock', implode("\n", self::codeLines($text)));
    }

    #[Test]
    public function theReadmeDocumentsResettingTheVolumesOnDeploy(): void
    {
        $lines = explode("\n", (string) file_get_contents(self::moduleDir() . '/README.md'));
        $start = null;
        foreach ($lines as $i => $line) {
            if (preg_match('/^#+\s+Resetting the volumes on deploy\b/i', $line) === 1) {
                $start = $i;
                break;
            }
        }
        $this->assertNotNull($start, 'a section headed "Resetting the volumes on deploy"');
        $this->assertSame(1, preg_match('/^(#+)/', $lines[$start], $level));
        $section = '';
        for ($i = $start + 1; $i < count($lines); $i++) {
            if (preg_match('/^(#+)\s/', $lines[$i], $m) === 1 && strlen($m[1]) <= strlen($level[1])) {
                break;
            }
            $section .= $lines[$i] . "\n";
        }
        $this->assertStringContainsString('OMNISYN_RESET_VOLUMES', $section);
        $this->assertMatchesRegularExpression('/token/i', $section);
        $this->assertMatchesRegularExpression('/data loss|loses? (all )?(of )?(the )?data|destroy|deletes? (all )?(the )?data|permanently/i', $section, 'the section warns about data loss');
        $this->assertMatchesRegularExpression('/compose\.provision|override file/i', $section, 'the section names the override file');
        $this->assertMatchesRegularExpression('/(does not|doesn\'t|will not|never|not)\b[^.]*\breset|no reset/i', $section, 'the override file does not reset');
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
