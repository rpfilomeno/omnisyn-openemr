<?php

/**
 * Plan omnisyn-result-panel-design, criterion 11 (depth): the classes, ids and data attributes that
 * omnisyn-fee-sheet.js and the blocking-dialog and confirm flow rely on are pinned for every status, with a claim that
 * carries every optional part. A markup regression that renames or drops one of them fails here.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance;

require_once dirname(__DIR__) . '/Support/autoload.php';

use DOMElement;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Fixtures;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\PanelDom;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\PresenterRig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class PanelDomHooksTest extends TestCase
{
    private const STATUSES = ['BLOCKED', 'REFERRED', 'ADVISORY', 'CLEARED', 'STATUTORY_OVERRIDE', 'UNPRICED'];

    /**
     * A claim with every optional part, so the hooks of each status are present or absent by status alone.
     *
     * @return array<string, mixed>
     */
    private static function richClaim(string $status): array
    {
        $claim = [
            'claim_ref' => 'CLM-HOOK-1',
            'err_codes' => ['ERR-03', 'ERR-33'],
            'blocking' => [Fixtures::clerkItem('ERR-03', 'Blocking reason', 'Blocking rec', 'BLOCK', 1)],
            'corrections' => [Fixtures::clerkItem('ERR-01', 'Correction reason', 'Correction rec', 'AUTOFIX', 1)],
            'advisories' => [['code' => 'ERR-33', 'message' => 'Advisory message', 'checklist' => ['Check passport', 'Collect deposit'], 'recommendation' => 'Advisory rec', 'resolution' => 'ADVISORY']],
            'hitl_task' => ['task_id' => '9', 'task_ref' => 'T-9', 'task_type' => 'MEDICAL_OFFICER', 'state' => 'PENDING', 'reason' => 'Task reason', 'recommendation' => 'Task rec'],
            'settlement' => ['corp' => 100, 'subsidy' => null, 'ip' => 20, 'medisave' => 0, 'cash' => 5.5, 'total' => 125.5, 'known_total_sgd' => 125.5, 'prevented_leakage_sgd' => 0],
        ];
        if ($status === 'UNPRICED') {
            $claim['unpriced'] = ['scheme' => 'S', 'reason' => 'No tariff', 'missing_codes' => ['9Z'], 'fill_with' => 'gross_sgd'];
        }
        return $claim;
    }

    /**
     * Number of elements with the class, per status: [BLOCKED, REFERRED, ADVISORY, CLEARED, STATUTORY_OVERRIDE, UNPRICED].
     *
     * @return iterable<string, array{string, list<int>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function classCountProvider(): iterable
    {
        yield 'omnisyn-panel' => ['omnisyn-panel', [1, 1, 1, 1, 1, 1]];
        yield 'omnisyn-blocking-dialog' => ['omnisyn-blocking-dialog', [1, 0, 0, 0, 0, 0]];
        yield 'omnisyn-go-back' => ['omnisyn-go-back', [1, 0, 0, 0, 0, 0]];
        yield 'omnisyn-confirm-block' => ['omnisyn-confirm-block', [0, 0, 1, 0, 0, 0]];
        yield 'omnisyn-confirm' => ['omnisyn-confirm', [0, 0, 1, 0, 0, 0]];
        yield 'omnisyn-continue' => ['omnisyn-continue', [0, 0, 1, 0, 0, 0]];
        yield 'omnisyn-referred-items' => ['omnisyn-referred-items', [0, 1, 1, 1, 1, 1]];
        yield 'omnisyn-blocking-item' => ['omnisyn-blocking-item', [1, 1, 1, 1, 1, 1]];
        yield 'omnisyn-correction' => ['omnisyn-correction', [1, 1, 1, 1, 1, 1]];
        yield 'omnisyn-advisory-banner' => ['omnisyn-advisory-banner', [1, 1, 1, 1, 1, 1]];
        yield 'omnisyn-advisory' => ['omnisyn-advisory', [1, 1, 1, 1, 1, 1]];
        yield 'omnisyn-unpriced' => ['omnisyn-unpriced', [0, 0, 0, 0, 0, 1]];
        yield 'omnisyn-missing-codes' => ['omnisyn-missing-codes', [0, 0, 0, 0, 0, 1]];
        yield 'omnisyn-hitl' => ['omnisyn-hitl', [1, 1, 1, 1, 1, 1]];
        yield 'omnisyn-refresh-tasks' => ['omnisyn-refresh-tasks', [1, 1, 1, 1, 1, 1]];
        yield 'omnisyn-tasks' => ['omnisyn-tasks', [1, 1, 1, 1, 1, 1]];
        yield 'omnisyn-refresh-claim' => ['omnisyn-refresh-claim', [1, 1, 1, 1, 1, 1]];
        yield 'omnisyn-err-codes' => ['omnisyn-err-codes', [1, 1, 1, 1, 1, 1]];
        yield 'omnisyn-err-code' => ['omnisyn-err-code', [2, 2, 2, 2, 2, 2]];
        yield 'omnisyn-settlement' => ['omnisyn-settlement', [1, 1, 1, 1, 1, 1]];
        yield 'omnisyn-not-assessed' => ['omnisyn-not-assessed', [1, 1, 1, 1, 1, 1]];
        yield 'omnisyn-checklist-card' => ['omnisyn-checklist-card', [1, 1, 1, 1, 1, 1]];
        yield 'omnisyn-checklist-box' => ['omnisyn-checklist-box', [2, 2, 2, 2, 2, 2]];
        yield 'omnisyn-checklist-complete' => ['omnisyn-checklist-complete', [1, 1, 1, 1, 1, 1]];
        yield 'omnisyn-print-estimate' => ['omnisyn-print-estimate', [0, 1, 1, 1, 1, 0]];
        yield 'omnisyn-print-status' => ['omnisyn-print-status', [0, 1, 1, 1, 1, 0]];
    }

    /**
     * @param list<int> $perStatus
     */
    #[Test]
    #[DataProvider('classCountProvider')]
    public function eachHookClassIsPresentExactlyWhereTheFlowNeedsIt(string $class, array $perStatus): void
    {
        foreach (self::STATUSES as $index => $status) {
            $html = PresenterRig::claim($this, $status, self::richClaim($status))['html'];

            $this->assertCount($perStatus[$index], PanelDom::byClass($html, $class), $class . ' in ' . $status);
        }
    }

    #[Test]
    public function thePanelRootCarriesTheStateAndStatusAttributesForEveryStatus(): void
    {
        foreach (self::STATUSES as $status) {
            $html = PresenterRig::claim($this, $status, self::richClaim($status))['html'];
            $root = PanelDom::byClass($html, 'omnisyn-panel')[0];

            $this->assertSame('checked', $root->getAttribute('data-omnisyn-state'), $status);
            $this->assertSame($status, $root->getAttribute('data-omnisyn-status'), $status);
            $this->assertContains('omnisyn-result', explode(' ', $root->getAttribute('class')), $status);
            $this->assertContains('omnisyn-status-' . $status, explode(' ', $root->getAttribute('class')), $status);
        }
    }

    #[Test]
    public function theBlockingDialogIsAnAlertDialogWithAGoBackButtonAndTheBlockingItemInsideIt(): void
    {
        $html = PresenterRig::claim($this, 'BLOCKED', self::richClaim('BLOCKED'))['html'];
        $xp = PanelDom::xpath($html);
        $dialog = PanelDom::find($xp, '//*[' . PanelDom::cls('omnisyn-blocking-dialog') . ']');

        $this->assertCount(1, $dialog);
        $this->assertSame('alertdialog', $dialog[0]->getAttribute('role'));
        $this->assertCount(1, PanelDom::find($xp, './/button[' . PanelDom::cls('omnisyn-go-back') . ']', $dialog[0]));
        $this->assertSame('button', PanelDom::find($xp, './/button[' . PanelDom::cls('omnisyn-go-back') . ']', $dialog[0])[0]->getAttribute('type'));
        $this->assertCount(1, PanelDom::find($xp, './/*[' . PanelDom::cls('omnisyn-blocking-item') . ']', $dialog[0]));
        $this->assertSame('ERR-03', PanelDom::find($xp, './/*[' . PanelDom::cls('omnisyn-item-code') . ']', $dialog[0])[0]->getAttribute('data-omnisyn-item-code'));
    }

    #[Test]
    public function theConfirmFlowIsAnUntickedCheckboxWithItsLabelAndADisabledContinueButton(): void
    {
        $html = PresenterRig::claim($this, 'ADVISORY', self::richClaim('ADVISORY'))['html'];
        $xp = PanelDom::xpath($html);
        $box = PanelDom::find($xp, '//input[@type="checkbox"][' . PanelDom::cls('omnisyn-confirm') . ']');
        $continue = PanelDom::find($xp, '//button[' . PanelDom::cls('omnisyn-continue') . ']');

        $this->assertCount(1, $box);
        $this->assertSame('omnisyn-confirm-box', $box[0]->getAttribute('id'));
        $this->assertFalse($box[0]->hasAttribute('checked'));
        $this->assertCount(1, PanelDom::find($xp, '//label[@for="omnisyn-confirm-box"]'));
        $this->assertCount(1, $continue);
        $this->assertSame('button', $continue[0]->getAttribute('type'));
        $this->assertTrue($continue[0]->hasAttribute('disabled'));
        $this->assertCount(1, PanelDom::find($xp, '//*[' . PanelDom::cls('omnisyn-confirm-block') . ']//input[@id="omnisyn-confirm-box"]'));
    }

    #[Test]
    public function theRefreshButtonsCarryTheClaimRefAndTheTasksContainerIsASiblingOfTheTasksButton(): void
    {
        foreach (self::STATUSES as $status) {
            $html = PresenterRig::claim($this, $status, self::richClaim($status))['html'];
            $xp = PanelDom::xpath($html);

            foreach (['omnisyn-refresh-claim', 'omnisyn-refresh-tasks'] as $class) {
                $button = PanelDom::find($xp, '//*[' . PanelDom::cls($class) . ']')[0];
                $this->assertSame('button', $button->tagName, $status . ' ' . $class);
                $this->assertSame('CLM-HOOK-1', $button->getAttribute('data-claim-ref'), $status . ' ' . $class);
            }
            $tasksButton = PanelDom::find($xp, '//*[' . PanelDom::cls('omnisyn-refresh-tasks') . ']')[0];
            $this->assertCount(1, PanelDom::find($xp, './parent::*/*[' . PanelDom::cls('omnisyn-tasks') . ']', $tasksButton), $status . ': the script reads parentNode.querySelector(".omnisyn-tasks")');
        }
    }

    #[Test]
    public function everyItemCodeAndErrCodeCarriesItsDataAttribute(): void
    {
        foreach (self::STATUSES as $status) {
            $html = PresenterRig::claim($this, $status, self::richClaim($status))['html'];

            $codes = array_map(static fn (DOMElement $e): string => $e->getAttribute('data-omnisyn-err-code'), PanelDom::byClass($html, 'omnisyn-err-code'));
            $this->assertSame(['ERR-03', 'ERR-33'], $codes, $status);
            $this->assertSame('2', PanelDom::byClass($html, 'omnisyn-err-codes')[0]->getAttribute('data-omnisyn-err-codes'), $status);
            $items = array_map(static fn (DOMElement $e): string => $e->getAttribute('data-omnisyn-item-code'), PanelDom::byClass($html, 'omnisyn-item-code'));
            $this->assertSame(['ERR-03', 'ERR-33', 'ERR-01'], array_values(array_unique($items)), $status);
            foreach (PanelDom::byClass($html, 'omnisyn-item-code') as $node) {
                $this->assertSame($node->textContent, $node->getAttribute('data-omnisyn-item-code'), $status);
            }
        }
    }

    #[Test]
    public function theChecklistAndPrintHooksAreTheOnesTheScriptSelects(): void
    {
        $html = PresenterRig::claim($this, 'ADVISORY', self::richClaim('ADVISORY'))['html'];
        $xp = PanelDom::xpath($html);
        $card = PanelDom::find($xp, '//*[' . PanelDom::cls('omnisyn-checklist-card') . ']');

        $this->assertCount(1, $card);
        $this->assertCount(2, PanelDom::find($xp, './/input[@type="checkbox"][' . PanelDom::cls('omnisyn-checklist-box') . ']', $card[0]));
        $complete = PanelDom::find($xp, './/button[' . PanelDom::cls('omnisyn-checklist-complete') . ']', $card[0]);
        $this->assertCount(1, $complete);
        $this->assertTrue($complete[0]->hasAttribute('disabled'));
        $print = PanelDom::find($xp, '//button[' . PanelDom::cls('omnisyn-print-estimate') . ']');
        $this->assertCount(1, $print);
        $this->assertSame('CLM-HOOK-1', $print[0]->getAttribute('data-claim-ref'));
        $this->assertNotSame('', $print[0]->getAttribute('data-omnisyn-print-error'));
        $this->assertCount(1, PanelDom::find($xp, '//*[' . PanelDom::cls('omnisyn-print-status') . '][@role="status"]'));
        $this->assertCount(2, PanelDom::find($xp, '//*[' . PanelDom::cls('omnisyn-panel') . ']//*[' . PanelDom::cls('omnisyn-checklist-box') . ']'), 'the checklist boxes are inside the panel the script scans');
    }

    #[Test]
    public function theSettlementTableKeepsItsAmountCellsAndTheNotAssessedMarker(): void
    {
        foreach (self::STATUSES as $status) {
            $html = PresenterRig::claim($this, $status, self::richClaim($status))['html'];
            $xp = PanelDom::xpath($html);

            $this->assertCount(1, PanelDom::find($xp, '//table[' . PanelDom::cls('omnisyn-settlement') . ']'), $status);
            $cells = PanelDom::find($xp, '//table[' . PanelDom::cls('omnisyn-settlement') . ']//td[' . PanelDom::cls('omnisyn-amount') . ']');
            // Plan omnisyn-panel-design-match, section 2.1 (D6): the footer reads "Total accounted for"; the five buckets and the
            // footer total keep an amount cell each. (Known total and Prevented leakage rows are not part of the target design.)
            $this->assertCount(6, $cells, $status . ': five buckets (no MAF in this claim) and the "Total accounted for" footer cell');
            $this->assertSame('Total accounted for', PanelDom::nodeText(PanelDom::find($xp, '//table[' . PanelDom::cls('omnisyn-settlement') . ']//tr[' . PanelDom::cls('omnisyn-total-row') . ']/*[1]')[0] ?? throw new \LogicException('footer label')), $status);
            $this->assertCount(1, PanelDom::find($xp, '//table[' . PanelDom::cls('omnisyn-settlement') . ']//*[' . PanelDom::cls('omnisyn-not-assessed') . ']'), $status);
            $this->assertSame('Not assessed', PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-not-assessed')[0]), $status);
        }
    }
}
