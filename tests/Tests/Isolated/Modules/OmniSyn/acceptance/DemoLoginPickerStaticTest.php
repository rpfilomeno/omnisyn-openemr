<?php

/**
 * Plan omnisyn-demo-login-picker, static guards (criteria 10 to 13): source and file contents only.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class DemoLoginPickerStaticTest extends TestCase
{
    /** sha256 of compose.provision.example.yml at the plan commit; the picker must not change it. */
    private const OVERRIDE_FILE_SHA256 = '038e6d20fd4b7a8f7b8d86b8f364d2e15ecab97d81b1bc406b029717d329f5ff';

    private const PICKER_VARS = ['OMNISYN_SEED_DEMO', 'OMNISYN_DEMO_LOGIN_PICKER', 'OMNISYN_DEMO_PASSWORD'];

    private static function moduleDir(): string
    {
        return dirname(__DIR__, 6) . '/interface/modules/custom_modules/oe-module-omnisyn';
    }

    /**
     * @return list<string>
     */
    private static function loginFiles(): array
    {
        $dir = self::moduleDir() . '/src/Login';
        $files = is_dir($dir) ? glob($dir . '/*.php') : [];
        self::assertIsArray($files);
        sort($files);
        return $files;
    }

    #[Test]
    public function theLoginNamespaceExistsWithTheDesignedClasses(): void
    {
        $names = array_map(static fn (string $f): string => basename($f, '.php'), self::loginFiles());
        foreach (['DemoLoginMode', 'DemoLoginEntry', 'DemoLoginView', 'DemoLoginUserProvider', 'QueryUtilsDemoLoginUserProvider', 'DemoLoginPickerListener', 'DemoLoginTwigPath'] as $class) {
            $this->assertContains($class, $names, 'src/Login/' . $class . '.php');
        }
    }

    #[Test]
    public function everyLoginFileIsStrictTypedLicensedAndInTheLoginNamespace(): void
    {
        $files = self::loginFiles();
        $this->assertNotSame([], $files);
        foreach ($files as $file) {
            $text = (string) file_get_contents($file);
            $this->assertStringContainsString('declare(strict_types=1);', $text, $file);
            $this->assertMatchesRegularExpression('/@license\s+https:\/\/github\.com\/openemr\/openemr\/blob\/master\/LICENSE GNU General Public License 3/', $text, $file);
            $this->assertStringContainsString('namespace OpenEMR\\Modules\\OmniSyn\\Login;', $text, $file);
            $this->assertDoesNotMatchRegularExpression('/\$_(GET|POST|REQUEST|ENV|SERVER|COOKIE|SESSION)\b|\$GLOBALS\b|filter_input\s*\(|\bgetenv\s*\(/', $text, $file);
            $this->assertDoesNotMatchRegularExpression('/\bOMNISYN_[A-Z_]+/', $text, $file . ' holds an env var literal');
            $this->assertDoesNotMatchRegularExpression('/^\s*(echo|print)\b/m', $text, $file . ' prints');
        }
    }

    #[Test]
    public function theFlagIsDeclaredInEnvVarOnlyAndNamedExactly(): void
    {
        $text = (string) file_get_contents(self::moduleDir() . '/src/Provision/EnvVar.php');
        $this->assertMatchesRegularExpression("/case DEMO_LOGIN_PICKER = 'OMNISYN_DEMO_LOGIN_PICKER';/", $text);
    }

    #[Test]
    public function theWiringReadsTheEnvironmentOnlyThroughTheFactoryMethod(): void
    {
        $factory = (string) file_get_contents(self::moduleDir() . '/src/ServiceFactory.php');
        $this->assertStringContainsString('function demoLoginPicker(', $factory);
        $bootstrap = (string) file_get_contents(self::moduleDir() . '/openemr.bootstrap.php');
        $this->assertStringContainsString('demoLoginPicker(', $bootstrap);
        $this->assertStringNotContainsString('EnvReader', $bootstrap);
        $this->assertStringNotContainsString('EnvVar', $bootstrap);
        // The listener registration sits after the existing Bootstrap subscription, outside the settings try/catch.
        $subscribe = strpos($bootstrap, '$bootstrap->subscribeToEvents();');
        $picker = strpos($bootstrap, 'demoLoginPicker(');
        $this->assertIsInt($subscribe);
        $this->assertIsInt($picker);
        $this->assertGreaterThan($subscribe, $picker);
        $this->assertSame(0, preg_match('/\bcatch\b/', substr($bootstrap, $subscribe)), 'no catch around the picker wiring');
    }

    #[Test]
    public function bootstrapClassStillNeverReferencesTheEnvironment(): void
    {
        $text = (string) file_get_contents(self::moduleDir() . '/src/Bootstrap.php');
        foreach (['EnvReader', 'EnvVar', 'ProcessEnvReader', 'DemoLogin'] as $name) {
            $this->assertStringNotContainsString($name, $text, 'Bootstrap mentions ' . $name);
        }
    }

    #[Test]
    public function theRuntimeSettingsFactoryMethodNeverReferencesTheEnvReader(): void
    {
        $factory = (string) file_get_contents(self::moduleDir() . '/src/ServiceFactory.php');
        $this->assertSame(1, preg_match('/public function settings\(\)[^{]*\{(.*?)\n    \}/s', $factory, $m));
        foreach (['EnvReader', 'EnvVar', 'ProcessEnvReader', 'DemoLogin'] as $name) {
            $this->assertStringNotContainsString($name, $m[1]);
        }
    }

    #[Test]
    public function theLoginScriptHasNoNetworkStorageOrUnsafeDomCalls(): void
    {
        $path = self::moduleDir() . '/public/js/omnisyn-demo-login.js';
        $this->assertFileExists($path);
        $js = (string) file_get_contents($path);
        $this->assertNotSame('', trim($js));
        foreach (['innerHTML', 'outerHTML', 'insertAdjacentHTML', 'eval', 'document.write', 'fetch', 'XMLHttpRequest', 'localStorage', 'sessionStorage', 'cookie', 'submit', 'WebSocket', 'sendBeacon'] as $forbidden) {
            $this->assertDoesNotMatchRegularExpression('/\b' . preg_quote($forbidden, '/') . '\b/', $js, 'the script uses ' . $forbidden);
        }
        $this->assertStringContainsString('authUser', $js);
        $this->assertStringContainsString('clearPass', $js);
        $this->assertStringContainsString('login_form', $js);
        $this->assertStringContainsString('omnisyn-demo-login', $js);
        $this->assertStringContainsString('@license', $js);
    }

    #[Test]
    public function theLoginTemplateHasNoInlineScriptOrRawEchoAndEscapesEveryValue(): void
    {
        $path = self::moduleDir() . '/templates/login/demo_picker.html.twig';
        $this->assertFileExists($path);
        $twig = (string) file_get_contents($path);
        $this->assertStringContainsString('@license', $twig);
        $this->assertMatchesRegularExpression('/\{%\s*extends\s+omnisynBaseLayout\s*%\}/', $twig);
        $this->assertMatchesRegularExpression('/\{%\s*block\s+post_content\s*%\}/', $twig);
        $this->assertStringContainsString('parent()', $twig);
        $this->assertSame(1, preg_match_all('/<script\b/i', $twig));
        $this->assertSame(1, preg_match('/<script\b[^>]*\bsrc=/i', $twig));
        $this->assertSame(1, preg_match('/<script\b[^>]*><\/script>/i', $twig), 'the script element has no body');
        $this->assertSame(0, preg_match('/\|\s*raw\b/', $twig), 'no raw filter');
        // Every {{ ... }} other than parent() goes through an escaping filter (autoescape is off in core).
        preg_match_all('/\{\{(.*?)\}\}/s', $twig, $outputs);
        foreach ($outputs[1] as $expression) {
            $expression = trim($expression);
            if ($expression === 'parent()') {
                continue;
            }
            $this->assertMatchesRegularExpression('/\|\s*(attr|text|xlt|xla|attr_url|js_escape|xlj|e|escape)\b/', $expression, 'unescaped output: ' . $expression);
        }
        $this->assertMatchesRegularExpression('/<select\b(?![^>]*\bname=)[^>]*>/i', $twig);
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function composeFileProvider(): array
    {
        return ['single file compose' => ['docker/docker-compose.yml']];
    }

    #[Test]
    #[DataProvider('composeFileProvider')]
    public function theOpenemrServicePassesThePickerVariablesByBareNameOnly(string $relative): void
    {
        $path = self::moduleDir() . '/' . $relative;
        $parsed = Yaml::parseFile($path);
        $this->assertIsArray($parsed);
        $services = $parsed['services'] ?? null;
        $this->assertIsArray($services);
        $openemr = $services['openemr'] ?? null;
        $this->assertIsArray($openemr);
        $environment = $openemr['environment'] ?? null;
        $this->assertIsArray($environment);
        foreach (self::PICKER_VARS as $name) {
            $bare = false;
            foreach ($environment as $key => $value) {
                if (is_int($key) && $value === $name) {
                    $bare = true;
                }
                if ($key === $name) {
                    $this->assertNull($value, $name . ': a value is written into the file');
                    $bare = true;
                }
                if (is_int($key) && is_string($value)) {
                    $this->assertDoesNotMatchRegularExpression('/^' . preg_quote($name, '/') . '\s*=/', $value, $name . ' passes a value');
                }
            }
            $this->assertTrue($bare, 'the openemr service lists the bare name ' . $name);
        }
        foreach (explode("\n", (string) file_get_contents($path)) as $line) {
            if (preg_match('/^\s*#/', $line) === 1) {
                continue;
            }
            $this->assertDoesNotMatchRegularExpression('/OMNISYN_(DEMO_LOGIN_PICKER|SEED_DEMO|DEMO_PASSWORD)\s*[=:]\s*["\']?[^\s"\'#]/', $line, 'a value is assigned: ' . $line);
        }
    }

    #[Test]
    public function theSingleFileComposeHeaderNamesTheFlag(): void
    {
        $header = '';
        foreach (explode("\n", (string) file_get_contents(self::moduleDir() . '/docker/docker-compose.yml')) as $line) {
            if (str_starts_with($line, '#')) {
                $header .= ' ' . $line;
            } elseif (trim($line) !== '') {
                break;
            }
        }
        $this->assertStringContainsString('OMNISYN_DEMO_LOGIN_PICKER', $header);
        $this->assertMatchesRegularExpression('/login (page|picker)/i', $header);
    }

    #[Test]
    public function theProvisionExampleFileIsUnchangedAndHasNoPickerVariable(): void
    {
        $path = self::moduleDir() . '/docker/compose.provision.example.yml';
        $this->assertSame(self::OVERRIDE_FILE_SHA256, hash_file('sha256', $path));
        $this->assertStringNotContainsString('OMNISYN_DEMO_LOGIN_PICKER', (string) file_get_contents($path));
    }

    #[Test]
    public function readmeDocumentsThePickerWithAWarning(): void
    {
        $readme = (string) file_get_contents(self::moduleDir() . '/README.md');
        $lines = explode("\n", $readme);
        $this->assertGreaterThanOrEqual(2, substr_count($readme, 'OMNISYN_DEMO_LOGIN_PICKER'), 'env table row plus the section');
        $start = null;
        $level = 0;
        foreach ($lines as $i => $line) {
            if (preg_match('/^(#+)\s.*(demo login picker|login picker)/i', $line, $m) === 1) {
                $start = $i;
                $level = strlen($m[1]);
                break;
            }
        }
        $this->assertNotNull($start, 'a "Demo login picker" section');
        $section = $lines[$start] . "\n";
        for ($i = $start + 1; $i < count($lines); $i++) {
            if (preg_match('/^(#+)\s/', $lines[$i], $m) === 1 && strlen($m[1]) <= $level) {
                break;
            }
            $section .= $lines[$i] . "\n";
        }
        $this->assertMatchesRegularExpression('/WARNING/', $section);
        $this->assertMatchesRegularExpression('/OMNISYN_DEMO_LOGIN_PICKER/', $section);
        $this->assertMatchesRegularExpression('/`prefill`|\bprefill\b/', $section);
        $this->assertMatchesRegularExpression('/(=|\s)`?1`?/', $section);
        $this->assertMatchesRegularExpression('/OMNISYN_SEED_DEMO\s*=\s*1|OMNISYN_SEED_DEMO[^.]*\b(also )?required/i', $section, 'the second flag is required');
        $this->assertMatchesRegularExpression('/prefill.*publishes the demo password to anyone who can open the login page/is', $section, 'prefill publishes the password');
        $this->assertMatchesRegularExpression('/anyone|any ?one|everyone|whoever/i', $section);
        $this->assertMatchesRegularExpression('/login page/i', $section);
        $this->assertMatchesRegularExpression('/demo (stack|environment|system)s?|demo[- ]only/i', $section);
        $this->assertMatchesRegularExpression('/not enabled|until (the )?module is enabled|before (the )?module is enabled|enabled/i', $section);
        $this->assertMatchesRegularExpression('/OMNISYN_DEMO_PASSWORD/', $section);
    }

    #[Test]
    public function coreFilesOutsideTheModuleAreUntouchedByThePickerSeam(): void
    {
        // The seam is module-only: the stock login template and page keep naming no module class.
        $root = dirname(__DIR__, 6);
        foreach (['interface/login/login.php', 'templates/login/base.html.twig', 'src/Events/Core/TemplatePageEvent.php'] as $relative) {
            $text = (string) file_get_contents($root . '/' . $relative);
            $this->assertStringNotContainsStringIgnoringCase('omnisyn', $text, $relative);
        }
    }
}
