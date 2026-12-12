<?php

/**
 * Held-out acceptance test: the blocking dialog preserves the API's order for every permutation.
 *
 * The priority field is displayed, never used to sort. Covers plan acceptance criteria 32 and 33.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance;

require_once dirname(__DIR__) . '/Support/autoload.php';

use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Fixtures;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\PresenterRig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class BlockingOrderPermutationTest extends TestCase
{
    /**
     * @return iterable<string, array{list<int|float>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function priorityOrdersProvider(): iterable
    {
        $perms = [[1, 2, 3], [1, 3, 2], [2, 1, 3], [2, 3, 1], [3, 1, 2], [3, 2, 1]];
        foreach ($perms as $perm) {
            yield 'priorities ' . implode(',', $perm) => [$perm];
        }
        yield 'duplicate priorities' => [[2, 2, 1]];
        yield 'zero and negative' => [[0, -1, 5]];
        yield 'fractional priorities' => [[1.5, 0.5, 1.25]];
        yield 'five items shuffled' => [[4, 1, 5, 2, 3]];
    }

    /**
     * @param list<int|float> $priorities
     */
    #[Test]
    #[DataProvider('priorityOrdersProvider')]
    public function itemsAppearInResponseOrder(array $priorities): void
    {
        $items = [];
        $tags = [];
        foreach ($priorities as $i => $priority) {
            $tag = 'ITEM' . chr(65 + $i) . 'X' . $i;
            $tags[] = $tag;
            $items[] = Fixtures::clerkItem('ERR-03', 'Reason ' . $tag, 'Recommendation ' . $tag, 'BLOCK', $priority);
        }
        $view = PresenterRig::claim($this, 'BLOCKED', ['blocking' => $items]);

        $this->assertTrue($view['blocks']);
        $last = -1;
        foreach ($tags as $tag) {
            $reason = strpos($view['html'], 'Reason ' . $tag);
            $this->assertNotFalse($reason, $tag);
            $this->assertNotFalse(strpos($view['html'], 'Recommendation ' . $tag), $tag);
            $this->assertGreaterThan($last, $reason, 'item ' . $tag . ' is out of response order');
            $last = $reason;
        }
    }

    #[Test]
    public function aBlockedStatusWithAnEmptyBlockingListStillBlocks(): void
    {
        $view = PresenterRig::claim($this, 'BLOCKED', ['blocking' => []]);
        $this->assertTrue($view['blocks'], 'status decides, not the length of blocking[]');
    }

    #[Test]
    public function aReferredStatusNeverBlocksHoweverManyBlockingItemsItCarries(): void
    {
        $items = [];
        for ($i = 0; $i < 6; $i++) {
            $items[] = Fixtures::clerkItem('ERR-27', 'Referred reason ' . $i, 'Referred recommendation ' . $i, 'BLOCK', 6 - $i);
        }
        $view = PresenterRig::claim($this, 'REFERRED', ['blocking' => $items]);
        $this->assertFalse($view['blocks']);
        $this->assertStringNotContainsStringIgnoringCase('dialog', $view['html']);
        for ($i = 0; $i < 6; $i++) {
            $this->assertStringContainsString('Referred reason ' . $i, $view['html']);
        }
    }
}
