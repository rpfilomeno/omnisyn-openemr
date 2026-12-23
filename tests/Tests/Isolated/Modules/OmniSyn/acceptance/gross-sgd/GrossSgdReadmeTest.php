<?php

/**
 * Plan omnisyn-send-gross-sgd, criterion 15: the module README no longer says the gross is never computed, and says what
 * is sent when Gross is blank and which claims are exempt.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance\GrossSgd;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class GrossSgdReadmeTest extends TestCase
{
    private function readme(): string
    {
        $text = file_get_contents(dirname(__DIR__, 7) . '/interface/modules/custom_modules/oe-module-omnisyn/README.md');
        $this->assertIsString($text);
        return $text;
    }

    #[Test]
    public function theReadmeNoLongerSaysTheGrossIsNeverComputed(): void
    {
        $this->assertStringNotContainsStringIgnoringCase('never computed', $this->readme());
    }

    #[Test]
    public function theReadmeSaysTheSumOfNonDiagnosisLineFeesIsSentWhenGrossIsBlankAndOncologyAndCdlAreExempt(): void
    {
        $matching = array_filter(
            explode("\n", $this->readme()),
            static fn (string $line): bool => stripos($line, 'gross_sgd') !== false
                && stripos($line, 'blank') !== false
                && stripos($line, 'sum') !== false
                && stripos($line, 'diagnosis') !== false
                && stripos($line, 'ONCOLOGY') !== false
                && stripos($line, 'CDL') !== false
                && stripos($line, 'exempt') !== false,
        );

        $this->assertNotSame([], $matching, 'one README paragraph names gross_sgd, blank, sum, diagnosis, ONCOLOGY, CDL and exempt');
    }
}
