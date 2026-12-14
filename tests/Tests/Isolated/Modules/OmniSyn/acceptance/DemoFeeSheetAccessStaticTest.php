<?php

/**
 * Plan omnisyn-deploy-fixes, criterion 15: placement and hygiene rules for the new fee-sheet access files.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance;

require_once dirname(__DIR__) . '/Support/autoload.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class DemoFeeSheetAccessStaticTest extends TestCase
{
    private const NEW_FILES = [
        'AccessGrantingGroupStore',
        'AclDemoAccessGroupStore',
        'DemoAccessGrant',
        'DemoAccessGroupStore',
        'DemoUserGroupAdder',
    ];

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function newFileProvider(): array
    {
        $cases = [];
        foreach (self::NEW_FILES as $name) {
            $cases[$name] = [$name];
        }
        return $cases;
    }

    private static function srcDir(): string
    {
        return dirname(__DIR__, 6) . '/interface/modules/custom_modules/oe-module-omnisyn/src';
    }

    private static function provisionFile(string $name): string
    {
        return self::srcDir() . '/Provision/' . $name . '.php';
    }

    /**
     * @return list<string> absolute paths of every PHP file under the module's src
     */
    private static function allSource(): array
    {
        $found = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::srcDir(), RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                $found[] = $file->getPathname();
            }
        }
        sort($found);
        return $found;
    }

    /**
     * @return list<array{int, string}> code tokens of a file with comments and whitespace removed
     */
    private static function code(string $path): array
    {
        $out = [];
        foreach (token_get_all((string) file_get_contents($path)) as $token) {
            if (!is_array($token)) {
                $out[] = [-1, $token];
                continue;
            }
            if (in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE], true)) {
                continue;
            }
            $out[] = [$token[0], $token[1]];
        }
        return $out;
    }

    /**
     * @return list<string> the unquoted value of every string literal in the code
     */
    private static function stringLiterals(string $path): array
    {
        $out = [];
        foreach (self::code($path) as [$id, $text]) {
            if ($id === T_CONSTANT_ENCAPSED_STRING) {
                $out[] = substr($text, 1, -1);
            }
        }
        return $out;
    }

    #[Test]
    #[DataProvider('newFileProvider')]
    public function eachNewFileDeclaresStrictTypesAndCarriesTheLicenseHeader(string $name): void
    {
        $this->assertFileExists(self::provisionFile($name));
        $source = (string) file_get_contents(self::provisionFile($name));

        $this->assertMatchesRegularExpression('/\A<\?php\s+\/\*\*.*?@license\s+https:\/\/github\.com\/openemr\/openemr\/blob\/master\/LICENSE GNU General Public License 3.*?\*\/\s+declare\(strict_types=1\);/s', $source);
        $this->assertSame('OpenEMR\Modules\OmniSyn\Provision', $this->namespaceOf($source));
    }

    private function namespaceOf(string $source): string
    {
        $this->assertSame(1, preg_match('/^namespace\s+([^;]+);/m', $source, $m));
        return $m[1];
    }

    #[Test]
    #[DataProvider('newFileProvider')]
    public function noNewFilePrintsAnything(string $name): void
    {
        $forbiddenTokens = [T_ECHO, T_PRINT, T_INLINE_HTML, T_EXIT];
        foreach (self::code(self::provisionFile($name)) as [$id, $text]) {
            if (in_array($id, $forbiddenTokens, true)) {
                $this->fail($name . ' contains direct output or exit: ' . $text);
            }
            if ($id === T_STRING && in_array(strtolower($text), ['var_dump', 'print_r', 'var_export', 'printf', 'vprintf', 'readfile', 'fpassthru'], true)) {
                $this->fail($name . ' calls ' . $text);
            }
        }
        $this->addToAssertionCount(1);
    }

    #[Test]
    public function setUserAroAppearsInCodeOnlyInTheQueryUtilsDemoUserStore(): void
    {
        $holders = [];
        foreach (self::allSource() as $path) {
            foreach (self::code($path) as [, $text]) {
                if ($text === 'setUserAro') {
                    $holders[] = basename($path);
                    break;
                }
            }
        }

        $this->assertSame(['QueryUtilsDemoUserStore.php'], $holders);
    }

    #[Test]
    public function theAdapterGrantsOnlyTheAcctBillAcoAndNoOtherStockRight(): void
    {
        $literals = self::stringLiterals(self::provisionFile('AclDemoAccessGroupStore'));

        $this->assertContains('acct', $literals, 'the ACO section');
        $this->assertContains('bill', $literals, 'the ACO value');
        foreach (['eob', 'rep', 'rep_a', 'disc', 'super', 'Accounting', 'Administrators'] as $wider) {
            $this->assertNotContains($wider, $literals, 'the adapter must not name ' . $wider);
        }
    }

    #[Test]
    public function environmentNamesLiveOnlyInEnvVarAndGetenvOnlyInTheProcessReader(): void
    {
        foreach (self::allSource() as $path) {
            $base = basename($path);
            foreach (self::code($path) as [$id, $text]) {
                if ($id === T_CONSTANT_ENCAPSED_STRING && str_contains($text, 'OMNISYN_')) {
                    $this->assertSame('EnvVar.php', $base, $base . ' names an environment variable: ' . $text);
                }
                if ($id === T_STRING && strtolower($text) === 'getenv') {
                    $this->assertSame('ProcessEnvReader.php', $base, $base . ' reads the environment directly');
                }
            }
        }
    }
}
