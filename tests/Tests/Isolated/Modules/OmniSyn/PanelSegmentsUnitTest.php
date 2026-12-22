<?php

/**
 * The split bar widths: proportional, two decimals, always adding up to 100.00.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Client\Dto\ClaimResult;
use OpenEMR\Modules\OmniSyn\Client\Dto\Settlement;
use OpenEMR\Modules\OmniSyn\Web\PanelViewModel;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class PanelSegmentsUnitTest extends TestCase
{
    private static function claim(Settlement $settlement): ClaimResult
    {
        return new ClaimResult('ADVISORY', [], 'SI-09', $settlement, '2026-12-15', 'p', 'CLM-1', 'validate', null, null, null, [], [], []);
    }

    #[Test]
    public function widthsAreProportionalAndAddUpToOneHundred(): void
    {
        $view = PanelViewModel::from(self::claim(new Settlement(2000, 1120, 361, 19, 0, 3500, 3500, 0)));
        $this->assertSame(['corp', 'subsidy', 'ip', 'medisave'], array_column($view->segments, 'key'));
        $total = 0;
        $expected = ['corp' => 2000, 'subsidy' => 1120, 'ip' => 361, 'medisave' => 19];
        foreach ($view->segments as $segment) {
            $total += (int) round((float) $segment['width'] * 100);
            $this->assertEqualsWithDelta($expected[$segment['key']] / 3500 * 100, (float) $segment['width'], 0.0100001);
            $this->assertMatchesRegularExpression('/^\d{1,3}\.\d{2}$/D', $segment['width']);
        }
        $this->assertSame(10000, $total);
    }

    #[Test]
    public function noAssessedAmountAboveZeroMeansNoBar(): void
    {
        $view = PanelViewModel::from(self::claim(new Settlement(null, 0, 0, null, 0, null, 0, 0)));
        $this->assertSame([], $view->segments);
    }
}
