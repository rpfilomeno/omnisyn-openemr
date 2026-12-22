<?php

/**
 * The result panel lists advisories, their checklists and corrections in the API's order.
 *
 * Nothing is re-sorted or reversed, whatever order or count the API returns.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';

use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Fixtures;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\PresenterRig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class AdvisoryOrderPermutationTest extends TestCase
{
    /**
     * @return iterable<string, array{list<int>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function ordersProvider(): iterable
    {
        $perms = [[0, 1, 2], [0, 2, 1], [1, 0, 2], [1, 2, 0], [2, 0, 1], [2, 1, 0]];
        foreach ($perms as $perm) {
            yield 'order ' . implode(',', $perm) => [$perm];
        }
        yield 'five items shuffled' => [[3, 0, 4, 1, 2]];
        yield 'reverse alphabetical of five' => [[4, 3, 2, 1, 0]];
    }

    /**
     * @param list<int> $order
     */
    #[Test]
    #[DataProvider('ordersProvider')]
    public function advisoriesAppearInResponseOrder(array $order): void
    {
        $advisories = [];
        $tags = [];
        foreach ($order as $position => $rank) {
            $tag = 'ADV' . chr(65 + $rank) . 'Z' . $position;
            $tags[] = $tag;
            $advisories[] = [
                'code' => 'ERR-33',
                'message' => 'Message ' . $tag,
                'checklist' => [],
                'recommendation' => 'Recommendation ' . $tag,
                'resolution' => 'ADVISORY',
            ];
        }
        $view = PresenterRig::claim($this, 'ADVISORY', ['advisories' => $advisories]);

        $this->assertTrue($view['needs_confirm']);
        $last = -1;
        foreach ($tags as $tag) {
            $message = strpos($view['html'], 'Message ' . $tag);
            $this->assertNotFalse($message, $tag);
            $this->assertNotFalse(strpos($view['html'], 'Recommendation ' . $tag), $tag);
            $this->assertGreaterThan($last, $message, 'advisory ' . $tag . ' is out of response order');
            $last = $message;
        }
    }

    /**
     * @param list<int> $order
     */
    #[Test]
    #[DataProvider('ordersProvider')]
    public function checklistEntriesAppearInResponseOrder(array $order): void
    {
        $entries = [];
        foreach ($order as $position => $rank) {
            $entries[] = 'Entry ' . chr(65 + $rank) . 'K' . $position;
        }
        $view = PresenterRig::claim($this, 'ADVISORY', [
            'advisories' => [[
                'code' => 'ERR-33',
                'message' => 'Checklist carrier',
                'checklist' => $entries,
                'recommendation' => 'Do it',
                'resolution' => 'ADVISORY',
            ]],
        ]);

        $last = -1;
        foreach ($entries as $entry) {
            $at = strpos($view['html'], $entry);
            $this->assertNotFalse($at, $entry);
            $this->assertGreaterThan($last, $at, 'checklist entry ' . $entry . ' is out of response order');
            $last = $at;
        }
    }

    /**
     * @param list<int> $order
     */
    #[Test]
    #[DataProvider('ordersProvider')]
    public function correctionsAppearInResponseOrder(array $order): void
    {
        $items = [];
        $tags = [];
        foreach ($order as $position => $rank) {
            $tag = 'COR' . chr(65 + $rank) . 'Y' . $position;
            $tags[] = $tag;
            $items[] = Fixtures::clerkItem('ERR-03', 'Reason ' . $tag, 'Recommendation ' . $tag, 'AUTO_CORRECTED', $rank + 1);
        }
        $view = PresenterRig::claim($this, 'CLEARED', ['corrections' => $items]);

        $last = -1;
        foreach ($tags as $tag) {
            $reason = strpos($view['html'], 'Reason ' . $tag);
            $this->assertNotFalse($reason, $tag);
            $this->assertNotFalse(strpos($view['html'], 'Recommendation ' . $tag), $tag);
            $this->assertGreaterThan($last, $reason, 'correction ' . $tag . ' is out of response order');
            $last = $reason;
        }
    }

    #[Test]
    public function aLaterAdvisoryKeepsItsOwnChecklistAfterAnEarlierOne(): void
    {
        $view = PresenterRig::claim($this, 'ADVISORY', [
            'advisories' => [
                ['code' => 'ERR-33', 'message' => 'Second alphabetically', 'checklist' => ['Zulu item', 'Alpha item'], 'recommendation' => null, 'resolution' => 'ADVISORY'],
                ['code' => 'ERR-34', 'message' => 'First alphabetically', 'checklist' => ['Bravo item'], 'recommendation' => null, 'resolution' => 'ADVISORY'],
            ],
        ]);
        // The redesigned panel lists the advisories, then one flat counter checklist (plan omnisyn-result-panel-design).
        $positions = array_map(
            static fn (string $needle): int|false => strpos($view['html'], $needle),
            ['Second alphabetically', 'First alphabetically']
        );
        $this->assertNotContains(false, $positions);
        $this->assertLessThan($positions[1], $positions[0], 'advisories stay in response order');
        $checklist = array_map(
            static fn (string $needle): int|false => strrpos($view['html'], $needle),
            ['Zulu item', 'Alpha item', 'Bravo item']
        );
        $this->assertNotContains(false, $checklist);
        $sorted = $checklist;
        sort($sorted);
        $this->assertSame($sorted, $checklist, 'the checklist entries stay in response order, each advisory in turn');
    }
}
