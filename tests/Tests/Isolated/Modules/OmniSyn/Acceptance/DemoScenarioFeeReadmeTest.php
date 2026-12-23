<?php

/**
 * Plan demo-gross-fee-desync, criterion 9: the module README documents the two prices, the exception, the S28 split
 * assumption and the stale walkthrough screenshots; the walkthrough README carries the stale-screenshot note.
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

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class DemoScenarioFeeReadmeTest extends TestCase
{
    private static function read(string $relative): string
    {
        return (string) file_get_contents(dirname(__DIR__, 6) . '/' . $relative);
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function wordProvider(): array
    {
        return [
            'exception' => ['UNPRICED'],
            'desync' => ['desync'],
            'recapture' => ['recapture'],
            'split scenario' => ['S28'],
        ];
    }

    #[Test]
    #[DataProvider('wordProvider')]
    public function theModuleReadmeMentions(string $word): void
    {
        $readme = self::read('interface/modules/custom_modules/oe-module-omnisyn/README.md');
        $this->assertStringContainsString($word, $readme);
    }

    #[Test]
    public function theModuleReadmeCallsTheS28SplitAnAssumption(): void
    {
        $readme = self::read('interface/modules/custom_modules/oe-module-omnisyn/README.md');
        $this->assertMatchesRegularExpression('/S28[^\n]*assum|assum[^\n]*S28/i', $readme);
        $this->assertStringContainsString('4200', $readme);
    }

    #[Test]
    public function theWalkthroughReadmeIsHonestAboutTheStateOfItsScreenshots(): void
    {
        // Since the walkthrough was recaptured (2026-12-22 to 2026-12-23, or in one day) the pictures are no longer stale: the README
        // dates the capture, says the pictures show the current panel, and carries no leftover "recapture" or
        // "stale" warning. Were the pictures to go stale again, the README must say so and this test must change.
        $readme = self::read('docs/omnisyn/walkthrough/README.md');
        $this->assertMatchesRegularExpression('/Screenshots were captured (on \d{4}-\d{2}-\d{2}|between \d{4}-\d{2}-\d{2} and \d{4}-\d{2}-\d{2})\b/', $readme);
        $this->assertStringContainsString('shows the current panel', $readme);
        $this->assertDoesNotMatchRegularExpression('/recapture/i', $readme);
        $this->assertDoesNotMatchRegularExpression('/\bstale\b|still show\b/i', str_replace('--prune-stale', '', $readme), 'no stale-screenshot warning (the --prune-stale flag of the capture script is not one)');
    }
}
