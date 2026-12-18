<?php

/**
 * Plan fee-sheet-scenario-dropdown: source level guards for the markup and script (criteria 3, 4, 10 to 13, 17). The browser
 * behaviour itself is only covered by the Panther test in tests/Tests/E2e/OmniSynDemoScenarioTest.php.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance;

require_once dirname(__DIR__) . '/Support/autoload.php';

use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ToolbarTwig;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class DemoScenarioSourceGuardTest extends TestCase
{
    private const MODULE = '/interface/modules/custom_modules/oe-module-omnisyn';

    private static function read(string $relative): string
    {
        $path = dirname(__DIR__, 6) . self::MODULE . $relative;
        self::assertFileExists($path);
        return (string) file_get_contents($path);
    }

    /**
     * Criteria 3 and 4 (markup half): with no scenarios handed to the toolbar nothing of the dropdown renders. The call
     * is the existing no-argument toolbar(); the new parameter must be optional.
     */
    #[Test]
    public function toolbarWithoutScenariosHasNoDropdown(): void
    {
        $html = ToolbarTwig::render();
        $this->assertStringNotContainsString('omnisyn-demo-scenario', $html);
        $this->assertStringContainsString('id="omnisyn-toolbar"', $html);
        $this->assertStringContainsString('omnisyn-check-button', $html);
    }

    #[Test]
    public function templateDeclaresTheDropdownWithEscapedOutputOnly(): void
    {
        $twig = self::read('/templates/omnisyn/toolbar.html.twig');
        $this->assertStringContainsString('id="omnisyn-demo-scenario"', $twig);
        $this->assertStringContainsString('Demo scenario', $twig);
        $this->assertStringNotContainsString('|raw', $twig);
        $this->assertStringNotContainsString('autoescape', $twig);
        $this->assertDoesNotMatchRegularExpression('/<\?php|\becho\b/', $twig);
    }

    #[Test]
    public function scriptAsksForConfirmationAndNeverFillsOnLoad(): void
    {
        $js = self::read('/public/js/omnisyn-fee-sheet.js');
        $this->assertStringContainsString('omnisyn-demo-scenario', $js);
        $this->assertStringContainsString('confirm(', $js);
        $this->assertStringContainsString('sessionStorage', $js);
        $this->assertStringContainsString('newcodes', $js);
        $this->assertStringContainsString('restoreSession', $js);
        $this->assertMatchesRegularExpression('/[\'"]change[\'"]/', $js);
    }

    #[Test]
    public function scriptNeverDeletesBillingLines(): void
    {
        $js = self::read('/public/js/omnisyn-fee-sheet.js');
        $this->assertStringNotContainsString('del[', $js);
        $this->assertDoesNotMatchRegularExpression('/bill\[[^\]]*\]\[(del|billed)\]/', $js);
    }

    /**
     * Criterion 17. Skipped, with the reason, when git cannot read the repository (a worktree whose .git file points
     * outside the mount, no git binary, no master ref); it never passes without having listed the changed paths.
     */
    #[Test]
    public function diffAgainstMasterTouchesNoCoreFeeSheetLibrarySrcSqlOrVersion(): void
    {
        $root = dirname(__DIR__, 6);
        $changed = [];
        foreach ([['diff', '--name-only', 'master'], ['ls-files', '--others', '--exclude-standard']] as $args) {
            try {
                $process = new Process(['git', '-C', $root, ...$args]);
                $process->run();
            } catch (\RuntimeException $e) {
                $this->markTestSkipped('git cannot be run here: ' . $e->getMessage());
            }
            if (!$process->isSuccessful()) {
                $this->markTestSkipped('git cannot read the repository here: ' . trim($process->getErrorOutput()));
            }
            $changed = [...$changed, ...array_filter(explode("\n", $process->getOutput()), static fn (string $l): bool => $l !== '')];
        }
        $this->assertNotSame([], $changed, 'the feature changes something, so the diff cannot be empty');
        $this->assertContains('interface/modules/custom_modules/oe-module-omnisyn/data/demo_scenarios.json', $changed);
        foreach ($changed as $path) {
            $this->assertDoesNotMatchRegularExpression('#^(interface/forms/fee_sheet/|library/|src/|sql/)#', $path);
            $this->assertNotSame('version.php', $path);
        }
    }
}
