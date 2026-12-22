<?php

/**
 * The cent comparison that decides whether the printout lists the saved fee-sheet items.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Print\BillItem;
use OpenEMR\Modules\OmniSyn\Print\FeeTotalMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class FeeTotalMatcherUnitTest extends TestCase
{
    /**
     * @param list<?string> $fees
     */
    #[Test]
    #[DataProvider('cases')]
    public function itMatchesOnlyWhenTheCentsAreEqual(array $fees, int|float|null $total, bool $expected): void
    {
        $items = array_map(static fn (?string $fee): BillItem => new BillItem('CPT4', 'X', '', 'Text', $fee), $fees);
        $this->assertSame($expected, (new FeeTotalMatcher())->matches($items, $total));
    }

    /**
     * @return array<string, array{list<?string>, int|float|null, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function cases(): array
    {
        return [
            'equal' => [['2000.00', '800.00', '700.00'], 3500, true],
            'equal float total' => [['2000.00', '1500.50'], 3500.5, true],
            'short by 100' => [['2000.00', '800.00', '600.00'], 3500, false],
            'one cent off' => [['3499.99'], 3500, false],
            'no lines' => [[], 3500, false],
            'null total' => [['3500.00'], null, false],
            'null fee' => [['3500.00', null], 3500, false],
            'negative fee' => [['3600.00', '-100.00'], 3500, false],
            'fraction of a cent' => [['3500.004'], 3500, false],
        ];
    }
}
