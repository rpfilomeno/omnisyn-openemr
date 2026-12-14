<?php

/**
 * The CLI entry bin/provision.php as the Docker sidecar runs it: silent, exit code 0 on skips, never printing the
 * key, safe to run again.
 *
 * Covers plan acceptance criteria 12 (CLI part) and 14, and the CLI side of 2 and 30 (run twice, equal state).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\OmniSyn;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\OmniSyn\Provision\EnvVar;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;

#[Group('omnisyn')]
#[Group('omnisyn-db')]
#[Group('omnisyn-acceptance')]
final class ProvisionCliTest extends ProvisionDbTestCase
{
    /**
     * Runs the script in a child process with exactly the given OMNISYN_ variables (keys are EnvVar case names).
     * OpenEMR refuses CLI work as root, so a root test process drops to the web user the way the sidecar does.
     *
     * @param array<string, string> $byCase
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function runCli(array $byCase): array
    {
        $script = self::moduleDir() . '/bin/provision.php';
        $this->assertFileExists($script);
        $command = [PHP_BINARY, $script];
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $command = ['su-exec', 'apache', ...$command];
        }
        $env = [];
        foreach (EnvVar::cases() as $case) {
            $env[$case->value] = false;
        }
        foreach ($byCase as $case => $value) {
            $env[self::envName($case)] = $value;
        }
        $process = new Process($command, null, $env);
        $process->run();
        return ['exit' => (int) $process->getExitCode(), 'stdout' => $process->getOutput(), 'stderr' => $process->getErrorOutput()];
    }

    private function emptySettings(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM omnisyn_settings');
    }

    #[Test]
    public function withNoVariablesItExitsZeroAndPrintsNothing(): void
    {
        $this->emptySettings();

        $result = $this->runCli([]);

        $this->assertSame(0, $result['exit'], 'stderr: ' . $result['stderr']);
        $this->assertSame('', $result['stdout'], 'the CLI prints nothing to stdout');
        $this->assertNull(self::setting('base_url'));
        $this->assertNull(self::setting('integration_id'));
        $this->assertNull(self::setting('enabled'));
    }

    #[Test]
    public function aHalfSetEnvironmentExitsZeroAndStoresTheUrlOnly(): void
    {
        $this->emptySettings();

        $result = $this->runCli(['BASE_URL' => self::URL]);

        $this->assertSame(0, $result['exit'], 'stderr: ' . $result['stderr']);
        $this->assertSame('', $result['stdout']);
        $this->assertSame(self::URL, self::setting('base_url'));
        $this->assertNull(self::setting('integration_id'));
        $this->assertNull(self::setting('integration_key'));
        $this->assertNull(self::setting('enabled'), 'the trio is incomplete');
    }

    #[Test]
    public function theKeyIsStoredEncryptedAndNeverPrinted(): void
    {
        $this->emptySettings();

        $result = $this->runCli(self::trio());

        $this->assertSame(0, $result['exit'], 'stderr: ' . $result['stderr']);
        $this->assertSame('', $result['stdout']);
        $this->assertStringNotContainsString(self::KEY, $result['stdout']);
        $this->assertStringNotContainsString(self::KEY, $result['stderr']);
        $stored = self::setting('integration_key');
        $this->assertNotNull($stored);
        $this->assertNotSame(self::KEY, $stored, 'stored as ciphertext');
        $this->assertSame(1, self::asInt(QueryUtils::fetchSingleValue(
            "SELECT is_encrypted FROM omnisyn_settings WHERE setting_key = 'integration_key'",
            'is_encrypted'
        )));
        $this->assertSame('1', self::setting('enabled'));
        $moduleRow = self::moduleRow();
        $this->assertNotNull($moduleRow);
        $this->assertSame(1, self::asInt($moduleRow['mod_active']));
    }

    #[Test]
    public function runningItAgainChangesNoRow(): void
    {
        $this->stockLayout();
        $env = self::trio(['SEED_DEMO' => '1']);
        $first = $this->runCli($env);
        $this->assertSame(0, $first['exit'], 'stderr: ' . $first['stderr']);
        $tables = ['modules', 'module_acl_sections', 'background_services', 'omnisyn_settings', 'layout_options'];
        $before = self::dump($tables) + ['codes' => self::demoCodeRows(), 'patients' => self::fetchRows("SELECT pid, pubpid, DOB, fname, lname FROM patient_data WHERE pubpid LIKE 'SYN-P%' ORDER BY pubpid")];

        $second = $this->runCli($env);

        $this->assertSame(0, $second['exit'], 'stderr: ' . $second['stderr']);
        $this->assertSame('', $second['stdout']);
        $after = self::dump($tables) + ['codes' => self::demoCodeRows(), 'patients' => self::fetchRows("SELECT pid, pubpid, DOB, fname, lname FROM patient_data WHERE pubpid LIKE 'SYN-P%' ORDER BY pubpid")];
        $this->assertSame($before, $after);
        $this->assertCount(16, $after['patients']);
    }
}
