<?php

/**
 * Plan omnisyn-deploy-fixes, criteria 1 to 4: the background service handler is a global function that both the
 * function_exists() and the is_callable() runner can resolve, and table.sql repairs an already installed row.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance;

require_once dirname(__DIR__) . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\OutboxTask;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class OutboxHandlerTest extends TestCase
{
    private static function moduleDir(): string
    {
        return dirname(__DIR__, 6) . '/interface/modules/custom_modules/oe-module-omnisyn';
    }

    private static function tableSql(): string
    {
        return (string) file_get_contents(self::moduleDir() . '/table.sql');
    }

    private static function script(): string
    {
        return (string) file_get_contents(self::moduleDir() . '/scripts/outbox_task.php');
    }

    /**
     * @return array{function: string, require_once: string}
     */
    private function insertedService(): array
    {
        $sql = self::tableSql();
        $this->assertSame(
            1,
            preg_match("/INSERT INTO `background_services`[^;]*?VALUES\\s*\\([^;]*?'((?:[^'\\\\]|\\\\.)*)',\\s*'(\\/interface\\/[^']*outbox_task\\.php)',\\s*'\\d+'\\)\\s*;/s", $sql, $m),
            'the OmniSynOutbox INSERT was not found'
        );
        return ['function' => str_replace('\\\\', '\\', $m[1]), 'require_once' => $m[2]];
    }

    /**
     * Runs PHP code in a fresh process.
     *
     * @return array{output: string, exit: int}
     */
    private static function subprocess(string $code): array
    {
        $process = new Process([PHP_BINARY, '-d', 'display_errors=1', '-d', 'error_reporting=-1', '-r', $code]);
        $process->run();
        return ['output' => $process->getOutput() . $process->getErrorOutput(), 'exit' => (int) $process->getExitCode()];
    }

    private static function loaderStubs(): string
    {
        return <<<'PHP'
        namespace OpenEMR\Core {
            class ModulesClassLoader {
                public static array $registered = [];
                public function __construct(string $dir) {}
                public function registerNamespaceIfNotExists(string $prefix, string $path): void { self::$registered[$prefix] = $path; }
            }
            class OEGlobalsBag {
                public static function getInstance(): self { return new self(); }
                public function getProjectDir(): string { return '/nonexistent'; }
            }
        }
        PHP;
    }

    #[Test]
    public function theStoredHandlerNameIsAFullyQualifiedFunctionNameWithoutAClassReference(): void
    {
        $name = $this->insertedService()['function'];

        $this->assertSame('OpenEMR\\Modules\\OmniSyn\\run_outbox_task', $name);
        $this->assertStringNotContainsString('::', $name);
        $this->assertMatchesRegularExpression('/^(?:[A-Za-z_][A-Za-z0-9_]*\\\\)+[A-Za-z_][A-Za-z0-9_]*$/', $name);
        $this->assertStringContainsString("'OpenEMR\\\\Modules\\\\OmniSyn\\\\run_outbox_task'", self::tableSql(), 'backslashes are escaped inside the SQL string');
    }

    #[Test]
    public function includingTheScriptDefinesThatFunctionAndAnIncludeTwiceDoesNotFatal(): void
    {
        $name = $this->insertedService()['function'];
        $script = self::moduleDir() . '/scripts/outbox_task.php';
        $code = self::loaderStubs() . "\n"
            . 'namespace {'
            . 'require ' . var_export(dirname(__DIR__) . '/Support/autoload.php', true) . ';'
            . 'ob_start();'
            . 'require_once ' . var_export($script, true) . ';'
            . '$first = function_exists(' . var_export($name, true) . ');'
            . 'include ' . var_export($script, true) . ';'
            . '$noise = ob_get_clean();'
            . 'echo json_encode([$first, function_exists(' . var_export($name, true) . '), is_callable(' . var_export($name, true) . '), $noise]);'
            . '}';

        $result = self::subprocess($code);

        $this->assertSame(0, $result['exit'], $result['output']);
        $this->assertSame('[true,true,true,""]', $result['output']);
    }

    #[Test]
    public function includingTheScriptWithoutOpenEmrLoadedPrintsNothingAndSucceeds(): void
    {
        $script = self::moduleDir() . '/scripts/outbox_task.php';

        $result = self::subprocess('require_once ' . var_export($script, true) . ';');

        $this->assertSame(0, $result['exit']);
        $this->assertSame('', $result['output']);
    }

    #[Test]
    public function theScriptDefinesTheStoredFunctionBodyAsOneOutboxTaskRunCall(): void
    {
        $name = $this->insertedService()['function'];
        $short = substr($name, (int) strrpos($name, '\\') + 1);
        $namespace = substr($name, 0, (int) strrpos($name, '\\'));
        $source = self::script();

        $this->assertSame(1, preg_match('/^namespace\s+' . preg_quote($namespace, '/') . '\s*;/m', $source), 'the script is in the namespace of the stored name');
        $this->assertSame(1, preg_match('/function\s+' . preg_quote($short, '/') . '\s*\(\s*\)\s*:\s*void\s*\{(.*?)\n\s*\}/s', $source, $m), 'the function is declared with no parameters and a void return');
        $body = trim((string) preg_replace('~(//[^\n]*|/\*.*?\*/)~s', '', $m[1]));
        $this->assertMatchesRegularExpression('/^\\\\?(?:OpenEMR\\\\Modules\\\\OmniSyn\\\\)?OutboxTask::run\(\);$/', $body, 'the body is exactly the OutboxTask::run call');
        $this->assertMatchesRegularExpression('/function_exists\(/', $source, 'declared behind a function_exists guard');
    }

    #[Test]
    public function outboxTaskRunStaysAPublicStaticMethod(): void
    {
        $method = new \ReflectionMethod(OutboxTask::class, 'run');

        $this->assertTrue($method->isPublic());
        $this->assertTrue($method->isStatic());
    }

    #[Test]
    public function theInsertStaysBehindTheIfNotRowGuardWithTheUnchangedScriptPath(): void
    {
        $sql = self::tableSql();

        $this->assertMatchesRegularExpression('/^#IfNotRow\s+background_services\s+name\s+OmniSynOutbox\s*\n\s*INSERT INTO `background_services`/m', $sql);
        $this->assertSame('/interface/modules/custom_modules/oe-module-omnisyn/scripts/outbox_task.php', $this->insertedService()['require_once']);
    }

    #[Test]
    public function tableSqlHoldsExactlyOneUnconditionalIdempotentRepairOfTheFunctionAndScriptPath(): void
    {
        $sql = self::tableSql();
        $inserted = $this->insertedService();
        $inserted['function'] = str_replace('\\', '\\\\', $inserted['function']);

        $this->assertSame(1, preg_match_all('/\bUPDATE\s+`?background_services`?\b/i', $sql), 'exactly one UPDATE of background_services');
        $this->assertSame(1, preg_match('/\bUPDATE\s+`?background_services`?\s+SET\s+(.*?)\s+WHERE\s+(.*?);/is', $sql, $m, PREG_OFFSET_CAPTURE));
        $set = $m[1][0];
        $where = $m[2][0];

        preg_match_all('/`?(\w+)`?\s*=\s*\'/', $set, $columns);
        $assigned = $columns[1];
        sort($assigned);
        $this->assertSame(['function', 'require_once'], $assigned, 'only function and require_once are set');
        $this->assertStringContainsString("'" . $inserted['function'] . "'", $set);
        $this->assertStringContainsString("'" . $inserted['require_once'] . "'", $set);
        foreach (['active', 'running', 'next_run', 'execute_interval', 'title', 'sort_order'] as $untouched) {
            $this->assertDoesNotMatchRegularExpression('/`?\b' . $untouched . '\b`?\s*=/', $set, $untouched . ' must not be set');
        }

        $this->assertMatchesRegularExpression('/`?name`?\s*=\s*\'OmniSynOutbox\'/', $where);
        $this->assertMatchesRegularExpression('/`?function`?\s*(?:<>|!=)\s*\'' . preg_quote($inserted['function'], '/') . '\'/', $where, 'rows already on the new value are excluded');

        $before = substr($sql, 0, (int) $m[0][1]);
        $open = preg_match_all('/^#If\w*/m', $before) - preg_match_all('/^#EndIf\b/m', $before);
        $this->assertSame(0, $open, 'the repair sits outside every #If block so it reaches installs that hold the old row');
    }
}
