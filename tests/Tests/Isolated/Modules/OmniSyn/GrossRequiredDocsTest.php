<?php

/**
 * Plan omnisyn-require-gross, criterion 22: the module documents `gross_sgd` as required (not optional) for every claim
 * type except ONCOLOGY and scheme CDL, with 0 valid and no call to OmniSyn when it is blank.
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

#[Group('isolated')]
#[Group('omnisyn')]
final class GrossRequiredDocsTest extends TestCase
{
    private static function doc(string $relative): string
    {
        $path = dirname(__DIR__, 5) . '/interface/modules/custom_modules/oe-module-omnisyn/' . $relative;
        $text = file_get_contents($path);
        self::assertIsString($text, $relative);
        return $text;
    }

    private static function grossRow(): string
    {
        foreach (explode("\n", self::doc('docs/MAPPING.md')) as $line) {
            if (str_starts_with($line, '| `gross_sgd`')) {
                return $line;
            }
        }
        self::fail('docs/MAPPING.md has no gross_sgd row');
    }

    #[Test]
    public function theMappingRowIsNoLongerOptional(): void
    {
        $this->assertStringNotContainsStringIgnoringCase('optional', self::grossRow());
    }

    #[Test]
    public function theMappingRowNamesTheExemptionsTheZeroRuleAndTheHold(): void
    {
        $row = self::grossRow();

        $this->assertStringContainsStringIgnoringCase('required', $row);
        $this->assertStringContainsString('ONCOLOGY', $row);
        $this->assertStringContainsString('CDL', $row);
        $this->assertMatchesRegularExpression('/`0`[^|]*(valid|sent)/i', $row, '0 is valid');
        $this->assertMatchesRegularExpression('/does not call OmniSyn|no call to OmniSyn|not call OmniSyn/i', $row);
        $this->assertStringContainsStringIgnoringCase('never', $row, 'the module never computes the gross');
    }

    #[Test]
    public function theReadmeNoLongerCallsTheGrossOptionalAndStatesTheRule(): void
    {
        $readme = self::doc('README.md');

        $this->assertStringNotContainsString('the toolbar offers optional inputs', $readme);
        $this->assertStringNotContainsString('a check without it may come back `UNPRICED` or weak', $readme);
        $this->assertSame(1, preg_match('/`gross_sgd` is required for every claim type except `ONCOLOGY`/', $readme));
    }

    #[Test]
    public function theClerkParityNoteDoesNotCallTheGrossOptional(): void
    {
        $text = self::doc('docs/CLERK_PARITY.md');

        foreach (explode("\n", $text) as $line) {
            if (str_contains($line, '`gross_sgd`') && str_contains($line, 'ONCOLOGY')) {
                $this->assertStringNotContainsStringIgnoringCase('gross is optional', $line);
                return;
            }
        }
        $this->fail('docs/CLERK_PARITY.md does not state the gross rule');
    }
}
