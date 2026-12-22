<?php

/**
 * Twig output: Continue starts disabled, NOT PRICED shows as a badge, and every API supplied value is escaped in every template branch.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';

use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ControllerRig;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeHttpClient;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\PanelDom;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\PresenterRig;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class ResultPresenterEscapingTest extends TestCase
{
    private const RAW = '<img src=y onerror=alert(1)>';
    private const ESCAPED = '&lt;img src=y onerror=alert(1)&gt;';

    private function assertEscaped(string $html, string $tag, string $where): void
    {
        $this->assertStringNotContainsString('<img src=y', $html, $where . ' is printed raw');
        $this->assertStringContainsString($tag . self::ESCAPED, $html, $where . ' is escaped');
    }

    #[Test]
    public function theContinueButtonIsRenderedDisabledAndTheConfirmBoxIsUnticked(): void
    {
        $view = PresenterRig::claim($this, 'ADVISORY', [
            'advisories' => [['code' => 'ERR-33', 'message' => 'Advisory text', 'checklist' => [], 'recommendation' => 'Do it', 'resolution' => 'ADVISORY']],
        ]);

        $this->assertSame(1, preg_match('/<button[^>]*class="[^"]*omnisyn-continue[^"]*"[^>]*>/', $view['html'], $button));
        $this->assertMatchesRegularExpression('/\sdisabled(\s|>|=)/', $button[0]);
        $this->assertSame(1, preg_match('/<input[^>]*class="(?:[^"]*\s)?omnisyn-confirm(?:\s[^"]*)?"[^>]*>/', $view['html'], $box));
        $this->assertStringNotContainsString('checked', $box[0]);
    }

    #[Test]
    public function aReferredClaimEscapesTheBlockingItemsAndTheReviewTask(): void
    {
        $view = PresenterRig::claim($this, 'REFERRED', [
            'blocking' => [[
                'code' => 'ERR-27',
                'category' => 'Rule',
                'reason' => 'RB:' . self::RAW,
                'recommendation' => 'RR:' . self::RAW,
                'resolution' => 'BLOCK',
                'priority' => 1,
            ]],
            'hitl_task' => [
                'task_id' => '9',
                'task_ref' => 'TASK-DEMO-0009',
                'task_type' => 'MEDICAL_OFFICER',
                'state' => 'PENDING',
                'reason' => 'TR:' . self::RAW,
                'recommendation' => 'TC:' . self::RAW,
            ],
        ]);

        $this->assertFalse($view['blocks']);
        $this->assertStringContainsString('class="omnisyn-referred-items', $view['html']);
        foreach (['RB:' => 'referred item reason', 'RR:' => 'referred item recommendation', 'TR:' => 'review task reason', 'TC:' => 'review task recommendation'] as $tag => $where) {
            $this->assertEscaped($view['html'], $tag, $where);
        }
    }

    #[Test]
    public function correctionsEscapeReasonAndRecommendation(): void
    {
        $view = PresenterRig::claim($this, 'CLEARED', [
            'corrections' => [[
                'code' => 'ERR-01',
                'category' => 'Rule',
                'reason' => 'CR:' . self::RAW,
                'recommendation' => 'CC:' . self::RAW,
                'resolution' => 'AUTOFIX',
                'priority' => 1,
            ]],
        ]);

        $this->assertStringContainsString('class="omnisyn-corrections', $view['html']);
        $this->assertEscaped($view['html'], 'CR:', 'correction reason');
        $this->assertEscaped($view['html'], 'CC:', 'correction recommendation');
    }

    #[Test]
    public function theBlockingDialogEscapesReasonRecommendationAndCode(): void
    {
        $view = PresenterRig::claim($this, 'BLOCKED', [
            'blocking' => [[
                'code' => 'CODE:' . self::RAW,
                'category' => 'CAT:' . self::RAW,
                'reason' => 'BR:' . self::RAW,
                'recommendation' => 'BC:' . self::RAW,
                'resolution' => 'BLOCK',
                'priority' => 1,
            ]],
        ]);

        $this->assertTrue($view['blocks']);
        foreach (['BR:', 'BC:', 'CODE:', 'CAT:'] as $tag) {
            $this->assertEscaped($view['html'], $tag, 'blocking item ' . $tag);
        }
    }

    #[Test]
    public function aClaimRefWithMarkupIsEscapedInBothDataAttributes(): void
    {
        $ref = 'x"><img src=y onerror=alert(1)>';
        $view = PresenterRig::claim($this, 'REFERRED', [
            'claim_ref' => $ref,
            'hitl_task' => ['task_id' => '1', 'task_ref' => 'T-1', 'task_type' => 'MOM_RULING', 'state' => 'PENDING', 'reason' => 'r', 'recommendation' => 'c'],
        ]);

        $this->assertStringNotContainsString('<img src=y', $view['html']);
        $escaped = 'data-claim-ref="x&quot;&gt;&lt;img src=y onerror=alert(1)&gt;"';
        $total = preg_match_all('/data-claim-ref="/', $view['html']);
        $this->assertSame(3, $total, 'the refresh-tasks, the refresh and the print buttons');
        $this->assertSame($total, substr_count($view['html'], $escaped), 'every occurrence is escaped');
        $this->assertSame([], PanelDom::find(PanelDom::xpath($view['html']), '//img'), 'no element born from the ref');
        foreach (PanelDom::find(PanelDom::xpath($view['html']), '//*[@data-claim-ref]') as $node) {
            $this->assertSame($ref, $node->getAttribute('data-claim-ref'), 'the attribute decodes to the raw ref');
        }
    }

    #[Test]
    public function anUnpricedClaimShowsTheNotPricedBadgeNotTheStatusBadge(): void
    {
        $view = PresenterRig::claim($this, 'UNPRICED', [
            'unpriced' => ['scheme' => 'S', 'reason' => 'No tariff', 'missing_codes' => ['9Z'], 'fill_with' => 'gross_sgd'],
        ]);

        $this->assertStringContainsString('<span class="omnisyn-pill omnisyn-pill--UNPRICED">NOT PRICED</span>', $view['html']);
        $this->assertStringNotContainsString('badge-info', $view['html']);
        $this->assertStringNotContainsString('OmniSyn: UNPRICED', $view['html']);
        $this->assertSame(2, substr_count($view['html'], 'NOT PRICED'), 'the badge and the unpriced block');
    }

    #[Test]
    public function anUnpricedStatusWithoutDetailsStillShowsTheBadgeOnce(): void
    {
        $view = PresenterRig::claim($this, 'UNPRICED');

        $this->assertSame(1, substr_count($view['html'], 'NOT PRICED'));
        $this->assertStringContainsString('<span class="omnisyn-pill omnisyn-pill--UNPRICED">NOT PRICED</span>', $view['html']);
    }

    #[Test]
    public function otherStatusesNeverSayNotPriced(): void
    {
        foreach (['CLEARED', 'REFERRED', 'STATUTORY_OVERRIDE'] as $status) {
            $view = PresenterRig::claim($this, $status);
            $this->assertStringNotContainsString('NOT PRICED', $view['html'], $status);
        }
    }

    #[Test]
    public function theTaskListEscapesEveryTaskText(): void
    {
        $rig = new ControllerRig($this);
        $rig->h->http->enqueue(
            FakeHttpClient::json(200, $rig->claim('REFERRED')),
            FakeHttpClient::json(200, [
                'claim_ref' => ControllerRig::CLAIM_REF,
                'tasks' => [[
                    'task_id' => '7',
                    'task_ref' => 'TASK-DEMO-0007',
                    'task_type' => 'TT:' . self::RAW,
                    'state' => 'ST:' . self::RAW,
                    'reason' => 'TR:' . self::RAW,
                    'recommendation' => 'TC:' . self::RAW,
                ]],
            ]),
        );

        $body = ControllerRig::decode($rig->tasks()->handle($rig->post(['claim_ref' => ControllerRig::CLAIM_REF])));

        $this->assertSame('tasks', $body['state']);
        $html = $body['html'];
        $this->assertIsString($html);
        foreach (['TT:', 'ST:', 'TR:', 'TC:'] as $tag) {
            $this->assertEscaped($html, $tag, 'task ' . $tag);
        }
    }
}
