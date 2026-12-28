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
use PHPUnit\Framework\Attributes\DataProvider;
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

    private const FORBIDDEN_PATHS = '#^(interface/forms/fee_sheet/|library/|src/|sql/|version\.php$)#';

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
     * Criterion 17. Judges the changes of this branch only: the paths changed since the merge base with master (committed,
     * staged, unstaged) plus untracked files. None may be under interface/forms/fee_sheet/, library/, src/ or sql/, and
     * version.php must be untouched. Skipped, with the reason, when git cannot read the repository, when the merge base
     * with master and origin/master cannot be computed, or when nothing changed against the merge base (for example on master itself); it never passes
     * without having listed at least one changed path.
     */
    #[Test]
    public function diffAgainstMergeBaseTouchesNoCoreFeeSheetLibrarySrcSqlOrVersion(): void
    {
        $root = dirname(__DIR__, 6);
        $base = $this->mergeBase($root);
        $changed = [];
        foreach ([['diff', '--name-only', $base], ['ls-files', '--others', '--exclude-standard']] as $args) {
            $changed = [...$changed, ...array_filter(explode("\n", $this->git($root, $args)), static fn (string $l): bool => $l !== '')];
        }
        if ($changed === []) {
            $this->markTestSkipped('no changes against the merge base');
        }
        foreach ($changed as $path) {
            $this->assertDoesNotMatchRegularExpression(self::FORBIDDEN_PATHS, $path, $path . ' is a forbidden path');
        }
    }

    #[Test]
    #[DataProvider('forbiddenPathProvider')]
    public function forbiddenPathPatternMatchesCorePaths(string $path, bool $forbidden): void
    {
        $this->assertSame($forbidden ? 1 : 0, preg_match(self::FORBIDDEN_PATHS, $path));
    }

    /**
     * @return array<string, array{string, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function forbiddenPathProvider(): array
    {
        return [
            'fee sheet form' => ['interface/forms/fee_sheet/new.php', true],
            'library' => ['library/options.inc.php', true],
            'src' => ['src/Services/BaseService.php', true],
            'sql' => ['sql/database.sql', true],
            'version' => ['version.php', true],
            'module file' => ['interface/modules/custom_modules/oe-module-omnisyn/public/js/omnisyn-fee-sheet.js', false],
            'module data' => ['interface/modules/custom_modules/oe-module-omnisyn/data/demo_scenarios.json', false],
            'test' => ['tests/Tests/Isolated/Modules/OmniSyn/Acceptance/DemoScenarioSourceGuardTest.php', false],
            'docs' => ['docs/omnisyn/walkthrough/README.md', false],
            'nested version name' => ['docs/version.php', false],
            'library lookalike' => ['libraryfoo/x.php', false],
        ];
    }

    /**
     * Merge base of HEAD with master, trying the local master ref first and then origin/master (a shallow CI clone may
     * have only the latter). Skips the test only when neither ref gives a merge base.
     */
    private function mergeBase(string $root): string
    {
        $errors = [];
        foreach (['master', 'origin/master'] as $ref) {
            try {
                $process = new Process(['git', '-C', $root, 'merge-base', 'HEAD', $ref]);
                $process->run();
            } catch (\RuntimeException $e) {
                $this->markTestSkipped('git cannot be run here: ' . $e->getMessage());
            }
            $base = trim($process->getOutput());
            if ($process->isSuccessful() && $base !== '') {
                return $base;
            }
            $errors[] = $ref . ': ' . trim($process->getErrorOutput());
        }
        $this->markTestSkipped('the merge base with master cannot be computed here (' . implode('; ', $errors) . ')');
    }

    /**
     * @param list<string> $args
     */
    private function git(string $root, array $args): string
    {
        try {
            $process = new Process(['git', '-C', $root, ...$args]);
            $process->run();
        } catch (\RuntimeException $e) {
            $this->markTestSkipped('git cannot be run here: ' . $e->getMessage());
        }
        if (!$process->isSuccessful()) {
            $this->markTestSkipped('git cannot read the repository here: ' . trim($process->getErrorOutput()));
        }
        return $process->getOutput();
    }
}
