<?php

/**
 * Plan omnisyn-result-panel-design, criteria 1 to 14: the on-screen panel (mock-up A). The panel is rendered with the
 * real ResultPresenter and Twig from fixture claims and the HTML is parsed and queried.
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
use OpenEMR\Modules\OmniSyn\Client\Dto\CheckOutcome;
use OpenEMR\Modules\OmniSyn\Web\PanelContext;
use OpenEMR\Modules\OmniSyn\Web\ResultPresenter;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Fixtures;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\PanelDom;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\PresenterRig;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\TwigFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class ResultPanelDesignTest extends TestCase
{
    private const STATUSES = ['CLEARED', 'ADVISORY', 'BLOCKED', 'REFERRED', 'STATUTORY_OVERRIDE', 'UNPRICED'];

    private const SCRIPT = '<script>x</script>"';

    /**
     * @param array<string, mixed> $claim
     * @return array{html: string, blocks: bool, needs_confirm: bool|null, outcome: object}
     */
    private function view(string $status, array $claim = []): array
    {
        return PresenterRig::claim($this, $status, $claim);
    }

    /**
     * Presents the same outcome again with display facts, the way CheckController does.
     *
     * @param array<string, mixed> $claim
     */
    private function withContext(string $status, array $claim, PanelContext $context): string
    {
        $outcome = $this->view($status, $claim)['outcome'];
        $this->assertInstanceOf(CheckOutcome::class, $outcome);
        return (new ResultPresenter(TwigFactory::create()))->present($outcome, [], $context)->html;
    }

    /**
     * @param array<string, int|float|null> $settlement
     * @return array<string, mixed>
     */
    private static function settlement(array $settlement): array
    {
        return ['settlement' => $settlement + [
            'corp' => null, 'subsidy' => null, 'ip' => null, 'medisave' => null, 'cash' => null, 'total' => null,
            'known_total_sgd' => 0, 'prevented_leakage_sgd' => 0,
        ]];
    }

    /**
     * @param list<string> $checklist
     * @return array<string, mixed>
     */
    private static function advisory(string $code, string $message, array $checklist = []): array
    {
        return ['code' => $code, 'message' => $message, 'checklist' => $checklist, 'recommendation' => null, 'resolution' => 'ADVISORY'];
    }

    // ---- criterion 1

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function statusProvider(): iterable
    {
        foreach (self::STATUSES as $status) {
            yield $status => [$status];
        }
    }

    #[Test]
    #[DataProvider('statusProvider')]
    public function oneCheckedPanelCarriesTheStatus(string $status): void
    {
        $html = $this->view($status)['html'];
        $panels = PanelDom::byClass($html, 'omnisyn-panel');

        $this->assertCount(1, $panels);
        $this->assertSame('checked', $panels[0]->getAttribute('data-omnisyn-state'));
        $this->assertSame($status, $panels[0]->getAttribute('data-omnisyn-status'));
    }

    // ---- criterion 2

    /**
     * @return iterable<string, array{string, string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function pillProvider(): iterable
    {
        yield 'CLEARED' => ['CLEARED', 'CLEARED', '#0487a0'];
        yield 'ADVISORY' => ['ADVISORY', 'ADVISORY', '#b26a00'];
        yield 'BLOCKED' => ['BLOCKED', 'BLOCKED', '#dc181c'];
        yield 'REFERRED' => ['REFERRED', 'REFERRED', '#5b5f97'];
        yield 'STATUTORY_OVERRIDE' => ['STATUTORY_OVERRIDE', 'STATUTORY OVERRIDE', '#2d5c8a'];
    }

    #[Test]
    #[DataProvider('pillProvider')]
    public function theStatusPillShowsTheLabelAndTheStylesheetGivesItTheBrandColourWithWhiteText(string $status, string $label, string $colour): void
    {
        $html = $this->view($status, $status === 'ADVISORY' ? ['advisories' => [self::advisory('ERR-33', 'Check the form')]] : [])['html'];
        $pills = PanelDom::find(PanelDom::xpath($html), '//*[contains(@class, "omnisyn-pill--")]');

        $this->assertCount(1, $pills, 'one status pill');
        $this->assertSame($label, PanelDom::nodeText($pills[0]));
        $token = null;
        foreach (preg_split('/\s+/', $pills[0]->getAttribute('class')) ?: [] as $candidate) {
            if (str_starts_with($candidate, 'omnisyn-pill--')) {
                $token = $candidate;
            }
        }
        $this->assertNotNull($token);
        $this->assertSame(strtolower(str_replace('_', '-', $status)), strtolower(str_replace('_', '-', substr($token, strlen('omnisyn-pill--')))), 'the modifier names the status');

        $rules = PanelDom::cssRules((string) file_get_contents(PanelDom::moduleDir() . '/public/css/omnisyn.css'));
        $background = PanelDom::declaration($rules, '.' . $token, 'background') ?? PanelDom::declaration($rules, '.' . $token, 'background-color');
        $this->assertNotNull($background, 'omnisyn.css sets a background for .' . $token);
        $this->assertSame($colour, PanelDom::hex(PanelDom::resolve($rules, $background)));
        $text = PanelDom::declaration($rules, '.' . $token, 'color') ?? PanelDom::declaration($rules, '.omnisyn-pill', 'color');
        $this->assertNotNull($text, 'the pill sets a text colour');
        $this->assertSame('#ffffff', PanelDom::hex(PanelDom::resolve($rules, $text)));
    }

    #[Test]
    public function unpricedShowsNotPricedInANeutralPill(): void
    {
        $html = $this->view('UNPRICED', ['unpriced' => ['scheme' => 'S', 'reason' => 'No tariff', 'missing_codes' => ['9Z'], 'fill_with' => 'gross_sgd']])['html'];
        $pills = PanelDom::find(PanelDom::xpath($html), '//*[contains(@class, "omnisyn-pill--")]');

        $this->assertCount(1, $pills);
        $this->assertSame('NOT PRICED', PanelDom::nodeText($pills[0]));
        $colours = ['#0487a0', '#b26a00', '#dc181c', '#5b5f97', '#2d5c8a'];
        $rules = PanelDom::cssRules((string) file_get_contents(PanelDom::moduleDir() . '/public/css/omnisyn.css'));
        foreach (preg_split('/\s+/', $pills[0]->getAttribute('class')) ?: [] as $token) {
            $background = PanelDom::declaration($rules, '.' . $token, 'background') ?? PanelDom::declaration($rules, '.' . $token, 'background-color');
            if ($background !== null) {
                $this->assertNotContains(PanelDom::hex(PanelDom::resolve($rules, $background)), $colours, 'neutral, not a status colour');
            }
        }
    }

    // ---- criterion 3

    #[Test]
    public function theCardShowsTheSiIdAndTheBillAndPatientPaysDigitsFromTheSettlement(): void
    {
        $html = $this->view('CLEARED', ['si_template' => 'SI-09'] + self::settlement([
            'corp' => 2000, 'subsidy' => 1120, 'ip' => 361, 'medisave' => 19, 'cash' => 0, 'total' => 3500,
        ]))['html'];
        $text = PanelDom::text($html);

        // Plan omnisyn-panel-design-match, criteria 1 and 4: the title is "Settlement instruction <si_template>" and the
        // figures group the thousands (Q7).
        $this->assertStringContainsString('Settlement instruction SI-09', $text);
        $this->assertMatchesRegularExpression('/Bill\s*S\$\s*3,500(?![.\d])/', $text);
        $this->assertMatchesRegularExpression('/Patient pays\s*S\$\s*0(?![.\d])/', $text);
        $this->assertStringNotContainsString('S$3500', $text);
    }

    #[Test]
    public function theCardShowsTheFixtureCashNotTheTotalInPatientPays(): void
    {
        $html = $this->view('ADVISORY', ['advisories' => [self::advisory('ERR-33', 'Ask')]] + self::settlement([
            'corp' => 100, 'cash' => 12.5, 'total' => 112.5,
        ]))['html'];
        $text = PanelDom::text($html);

        $this->assertMatchesRegularExpression('/Bill\s*S\$\s*112\.5(?!\d)/', $text);
        $this->assertMatchesRegularExpression('/Patient pays\s*S\$\s*12\.5(?!\d)/', $text);
        $this->assertStringNotContainsString('12.50', $text);
    }

    // ---- criterion 4

    #[Test]
    public function theMessageIsTheFirstAdvisoryMessage(): void
    {
        $html = $this->view('ADVISORY', ['advisories' => [
            self::advisory('ERR-33', 'First advisory message'),
            self::advisory('ERR-34', 'Second advisory message'),
        ]])['html'];

        $messages = PanelDom::byClass($html, 'omnisyn-message');
        $this->assertCount(1, $messages);
        $this->assertSame('First advisory message', PanelDom::nodeText($messages[0]));
    }

    #[Test]
    public function withoutAdvisoriesTheMessageIsTheFirstBlockingReason(): void
    {
        $html = $this->view('BLOCKED', ['blocking' => [
            Fixtures::clerkItem('ERR-03', 'First blocking reason', 'Rec one', 'BLOCK', 1),
            Fixtures::clerkItem('ERR-04', 'Second blocking reason', 'Rec two', 'BLOCK', 2),
        ]])['html'];

        $messages = PanelDom::byClass($html, 'omnisyn-message');
        $this->assertCount(1, $messages);
        $this->assertSame('First blocking reason', PanelDom::nodeText($messages[0]));
    }

    #[Test]
    public function withNeitherAdvisoryNorBlockingItemThereIsNoMessageElement(): void
    {
        foreach (['CLEARED', 'REFERRED', 'STATUTORY_OVERRIDE', 'ADVISORY', 'BLOCKED'] as $status) {
            $html = $this->view($status)['html'];
            $this->assertSame([], PanelDom::byClass($html, 'omnisyn-message'), $status);
        }
    }

    // ---- criterion 5

    #[Test]
    public function theAppBarShowsEveryPartThatWasSupplied(): void
    {
        $html = $this->withContext('CLEARED', [], new PanelContext('2026-12-15', 'SYN-P77', 'ONCOLOGY', 1900));
        $bar = PanelDom::byClass($html, 'omnisyn-appbar');

        $this->assertCount(1, $bar);
        $text = PanelDom::nodeText($bar[0]);
        foreach (['2026-12-15', 'SYN-P77', 'ONCOLOGY', '1.9', 'OMNISYN', 'SG'] as $part) {
            $this->assertStringContainsString($part, $text);
        }
        $this->assertCount(1, PanelDom::byClass($html, 'omnisyn-brand-sg'));
        $this->assertSame('SG', PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-brand-sg')[0]));
    }

    #[Test]
    public function aNullPartAndItsSeparatorAreAbsent(): void
    {
        $html = $this->withContext('CLEARED', [], new PanelContext('2026-12-15', null, null, null));
        $bar = PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-appbar')[0]);

        $this->assertStringContainsString('2026-12-15', $bar);
        $this->assertStringNotContainsString('SYN-P', $bar);
        $this->assertStringNotContainsString('ONCOLOGY', $bar);
        $this->assertDoesNotMatchRegularExpression('/\s[·|•\/]\s*$|^[·|•\/]\s|[·|•]\s*[·|•]/u', $bar, 'no dangling separator');
        $this->assertSame([], array_filter(PanelDom::byClass($html, 'omnisyn-appbar-time'), static fn (DOMElement $e): bool => PanelDom::nodeText($e) !== ''));
        $this->assertSame([], PanelDom::byClass($html, 'omnisyn-appbar-token'));
        $this->assertSame([], PanelDom::byClass($html, 'omnisyn-appbar-claim-type'));
    }

    #[Test]
    public function withNoContextAtAllTheBarHasOnlyTheBrand(): void
    {
        $html = $this->view('CLEARED')['html'];
        $bar = PanelDom::byClass($html, 'omnisyn-appbar');

        $this->assertCount(1, $bar);
        $this->assertSame('OMNISYN SG', PanelDom::nodeText($bar[0]));
    }

    #[Test]
    public function theTokenIsShownButAPatientNameAppearsNowhereInThePanel(): void
    {
        $name = 'Zxqvbn Wrtlpk';
        $html = $this->withContext('ADVISORY', ['advisories' => [self::advisory('ERR-33', 'Ask', ['Check card'])]], new PanelContext('2026-12-15', 'SYN-P77', 'ONCOLOGY', 1900));

        $this->assertStringContainsString('SYN-P77', $html);
        $this->assertStringNotContainsStringIgnoringCase('Zxqvbn', $html);
        $this->assertStringNotContainsStringIgnoringCase($name, $html);
        $this->assertStringNotContainsString('Patient name', $html);
        $this->assertStringNotContainsString('data-omnisyn-name', $html);
    }

    // ---- criterion 6

    /**
     * @return array<string, int|float|null>
     */
    private static function oncologySettlement(): array
    {
        return ['corp' => 2000, 'subsidy' => 1120, 'ip' => 361, 'medisave' => 19, 'cash' => 0, 'total' => 3500];
    }

    /**
     * @return list<array{key: string, width: string}>
     */
    private static function segments(string $html): array
    {
        $out = [];
        foreach (PanelDom::find(PanelDom::xpath($html), '//*[@data-omnisyn-segment]') as $node) {
            $width = $node->getAttribute('data-omnisyn-width');
            if ($width === '' && preg_match('/width:\s*([\d.]+)%/', $node->getAttribute('style'), $m) === 1) {
                $width = $m[1];
            }
            $out[] = ['key' => $node->getAttribute('data-omnisyn-segment'), 'width' => $width];
        }
        return $out;
    }

    #[Test]
    public function theSplitBarHasOneSegmentPerAssessedBucketAboveZeroAndTheWidthsSumToExactly100(): void
    {
        $html = $this->view('CLEARED', self::settlement(self::oncologySettlement()))['html'];
        $segments = self::segments($html);

        $this->assertSame(['corp', 'subsidy', 'ip', 'medisave'], array_column($segments, 'key'), 'fixed bucket order, cash is zero and absent');
        $values = ['corp' => 2000, 'subsidy' => 1120, 'ip' => 361, 'medisave' => 19];
        $hundredths = 0;
        foreach ($segments as $segment) {
            $this->assertMatchesRegularExpression('/^\d{1,3}\.\d{2}$/', $segment['width'], 'two decimals');
            $exact = $values[$segment['key']] / 3500 * 100;
            $this->assertEqualsWithDelta($exact, (float) $segment['width'], 0.0100001, $segment['key']);
            $hundredths += (int) round((float) $segment['width'] * 100);
        }
        $this->assertSame(10000, $hundredths, 'widths sum to exactly 100.00');
    }

    #[Test]
    public function theSplitBarIsAnImageWithAnAccessibleLabel(): void
    {
        $html = $this->view('CLEARED', self::settlement(self::oncologySettlement()))['html'];
        $bars = PanelDom::find(PanelDom::xpath($html), '//*[@role="img"][.//*[@data-omnisyn-segment]]');

        $this->assertCount(1, $bars);
        $this->assertNotSame('', trim($bars[0]->getAttribute('aria-label')));
    }

    #[Test]
    public function nullAndZeroBucketsHaveNoSegmentAndASingleBucketTakesTheWholeBar(): void
    {
        $html = $this->view('CLEARED', self::settlement(['corp' => null, 'subsidy' => 0, 'ip' => 50, 'medisave' => null, 'cash' => 0, 'total' => 50]))['html'];

        $this->assertSame([['key' => 'ip', 'width' => '100.00']], self::segments($html));
    }

    #[Test]
    public function widthsStillSumTo100WhenTheShareIsRepeating(): void
    {
        $html = $this->view('CLEARED', self::settlement(['corp' => 1, 'subsidy' => 1, 'ip' => 1, 'total' => 3]))['html'];
        $segments = self::segments($html);

        $this->assertCount(3, $segments);
        $sum = array_sum(array_map(static fn (array $s): int => (int) round((float) $s['width'] * 100), $segments));
        $this->assertSame(10000, $sum);
    }

    #[Test]
    public function allBucketsZeroOrNullMeansNoBar(): void
    {
        foreach ([self::settlement([]), self::settlement(['corp' => 0, 'subsidy' => 0, 'ip' => 0, 'medisave' => 0, 'cash' => 0, 'total' => 0])] as $claim) {
            $html = $this->view('CLEARED', $claim)['html'];
            $this->assertSame([], self::segments($html));
            $this->assertSame([], PanelDom::find(PanelDom::xpath($html), '//*[@role="img"]'));
        }
    }

    // ---- criterion 7

    #[Test]
    public function thePayerTableHasOneRowPerBucketAndATotalRowEqualToTheCardBill(): void
    {
        $html = $this->view('CLEARED', self::settlement(['corp' => 2000, 'subsidy' => null, 'ip' => 361, 'medisave' => 19, 'cash' => 0, 'total' => 2380]))['html'];
        $xp = PanelDom::xpath($html);
        $rows = PanelDom::find($xp, '//table[' . PanelDom::cls('omnisyn-settlement') . ']//tr[' . PanelDom::cls('omnisyn-payer-row') . ']');
        $names = [];
        $amounts = [];
        foreach ($rows as $row) {
            $cells = PanelDom::find($xp, './th|./td', $row);
            $this->assertCount(4, $cells, 'step, payer, what the counter does, amount');
            $names[] = PanelDom::nodeText($cells[1]);
            $amounts[] = PanelDom::nodeText($cells[3]);
        }

        // No MAF row without detail; API order. The payer cell is the name followed by an optional description line.
        $this->assertCount(5, $names);
        foreach (['Employer plan', 'Government subsidy', 'Shield plan', 'MediSave', 'Patient cash'] as $i => $name) {
            $this->assertStringStartsWith($name, $names[$i]);
        }
        $this->assertStringContainsString('Nothing left to pay', $names[4], 'cash 0 carries its description');
        $this->assertSame(['S$2,000', 'Not assessed', 'S$361', 'S$19', 'S$0'], $amounts);
        $total = PanelDom::find($xp, '//table[' . PanelDom::cls('omnisyn-settlement') . ']//tr[' . PanelDom::cls('omnisyn-total-row') . ']');
        $this->assertCount(1, $total);
        $this->assertStringContainsString('Total accounted for', PanelDom::nodeText($total[0]));
        $this->assertStringEndsWith('S$2,380', PanelDom::nodeText($total[0]));
        $this->assertMatchesRegularExpression('/Bill\s*S\$\s*2,380(?![.\d])/', PanelDom::text($html));
    }

    #[Test]
    public function thePayerTableHasTheFourDesignColumns(): void
    {
        $html = $this->view('CLEARED', self::settlement(self::oncologySettlement()))['html'];
        $heads = array_map(
            static fn (DOMElement $e): string => strtolower(PanelDom::nodeText($e)),
            PanelDom::find(PanelDom::xpath($html), '//table[' . PanelDom::cls('omnisyn-settlement') . ']//th[@scope="col"]'),
        );

        $this->assertSame(['step', 'payer', 'what the counter does', 'amount'], $heads);
    }

    // ---- criterion 8

    #[Test]
    public function numbersAreExactAndNullIsNotAssessedOncePerNullAmount(): void
    {
        $html = $this->view('CLEARED', self::settlement(['corp' => 3500, 'subsidy' => 12.5, 'ip' => null, 'medisave' => 0, 'cash' => 0.1, 'total' => 3512.6]))['html'];
        $text = PanelDom::text($html);

        // Grouping of the integer part only (plan omnisyn-panel-design-match, Q7): digits are never rounded or padded.
        foreach (['S$3,500', 'S$12.5', 'S$0.1', 'S$3,512.6'] as $number) {
            $this->assertStringContainsString($number, $text);
        }
        $this->assertStringNotContainsString('S$3500', $text);
        $this->assertStringNotContainsString('12.50', $text);
        $this->assertStringNotContainsString('3,512.60', $text);
        // ip is the only null bucket: one row. Zero is never "Not assessed".
        $this->assertSame(1, substr_count($text, 'Not assessed'));
    }

    #[Test]
    public function aNullTotalIsNotAssessedInTheTotalRowAndNeverZero(): void
    {
        $html = $this->view('CLEARED', self::settlement(['corp' => 1, 'total' => null]))['html'];
        $xp = PanelDom::xpath($html);
        $total = PanelDom::find($xp, '//tr[' . PanelDom::cls('omnisyn-total-row') . ']');

        $this->assertCount(1, $total);
        $this->assertStringContainsString('Total accounted for', PanelDom::nodeText($total[0]));
        $this->assertStringEndsWith('Not assessed', PanelDom::nodeText($total[0]));
        $this->assertStringNotContainsString('S$0', PanelDom::nodeText($total[0]));
    }

    // ---- criterion 9

    #[Test]
    public function oneChipPerAdvisoryCodeInApiOrder(): void
    {
        $html = $this->view('ADVISORY', ['advisories' => [
            self::advisory('MAF-APPLIED', 'Applied'),
            self::advisory('CAP-EXCEEDED', 'Cap'),
        ]])['html'];

        $this->assertSame(['MAF-APPLIED', 'CAP-EXCEEDED'], array_map(PanelDom::nodeText(...), PanelDom::byClass($html, 'omnisyn-chip')));
    }

    #[Test]
    public function withoutAdvisoriesThereIsNoChipsContainer(): void
    {
        $html = $this->view('CLEARED')['html'];

        $this->assertSame([], PanelDom::byClass($html, 'omnisyn-chips'));
        $this->assertSame([], PanelDom::byClass($html, 'omnisyn-chip'));
    }

    // ---- criterion 10 (server side; the tick behaviour is in tests/js/omnisyn-result-panel.test.js)

    /**
     * @return list<DOMElement>
     */
    private static function checklistBoxes(string $html): array
    {
        return PanelDom::find(PanelDom::xpath($html), '//*[' . PanelDom::cls('omnisyn-checklist-card') . ' or ' . PanelDom::cls('omnisyn-checklist') . ']//input[@type="checkbox"]');
    }

    #[Test]
    public function checklistEntriesRenderAsUntickedCheckboxesInApiOrderWithDuplicatesCollapsed(): void
    {
        $html = $this->view('ADVISORY', ['advisories' => [
            self::advisory('ERR-33', 'One', ['Check passport', 'Collect deposit']),
            self::advisory('ERR-34', 'Two', ['Collect deposit', 'Photocopy card']),
        ]])['html'];
        $boxes = self::checklistBoxes($html);
        $labels = [];
        foreach ($boxes as $box) {
            $this->assertFalse($box->hasAttribute('checked'));
            $this->assertNotNull($box->parentNode);
            $labels[] = PanelDom::nodeText($box->parentNode);
        }

        $this->assertSame(['Check passport', 'Collect deposit', 'Photocopy card'], $labels);
    }

    #[Test]
    public function noChecklistMeansNoChecklistCardAndNoMarkCompleteButton(): void
    {
        foreach (['CLEARED', 'ADVISORY', 'REFERRED'] as $status) {
            $html = $this->view($status, $status === 'ADVISORY' ? ['advisories' => [self::advisory('ERR-33', 'Only message')]] : [])['html'];
            $text = PanelDom::text($html);
            $this->assertSame([], PanelDom::byClass($html, 'omnisyn-checklist-card'), $status);
            $this->assertStringNotContainsString('Mark checklist complete', $text, $status);
            $this->assertSame([], self::checklistBoxes($html), $status);
        }
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function printableStatusProvider(): iterable
    {
        yield 'CLEARED' => ['CLEARED'];
        yield 'ADVISORY' => ['ADVISORY'];
        yield 'REFERRED' => ['REFERRED'];
        yield 'STATUTORY_OVERRIDE' => ['STATUTORY_OVERRIDE'];
    }

    #[Test]
    #[DataProvider('printableStatusProvider')]
    public function theClearedStyleResultWithoutAChecklistStillHasThePrintButtonAndItsStatusArea(string $status): void
    {
        $html = $this->view($status, ['claim_ref' => 'CLM-555'])['html'];
        $xp = PanelDom::xpath($html);
        $print = PanelDom::find($xp, '//button[normalize-space(.)="Print patient cost estimate"]');

        $this->assertSame([], PanelDom::byClass($html, 'omnisyn-checklist-card'), 'no checklist entries, no checklist card');
        $this->assertCount(1, $print);
        $this->assertSame('CLM-555', $print[0]->getAttribute('data-claim-ref'));
        $this->assertFalse($print[0]->hasAttribute('disabled'));
        $this->assertCount(1, PanelDom::byClass($html, 'omnisyn-print-status'));
        $this->assertSame([], PanelDom::find($xp, '//*[' . PanelDom::cls('omnisyn-checklist-card') . ']//button[' . PanelDom::cls('omnisyn-print-estimate') . ']'));
        $this->assertSame([], PanelDom::find($xp, '//button[normalize-space(.)="Mark checklist complete"]'));
    }

    #[Test]
    public function withAChecklistThePrintButtonLivesOutsideTheChecklistCard(): void
    {
        $html = $this->view('ADVISORY', ['advisories' => [self::advisory('ERR-33', 'One', ['Check passport'])]])['html'];
        $xp = PanelDom::xpath($html);

        $this->assertCount(1, PanelDom::byClass($html, 'omnisyn-checklist-card'));
        $this->assertCount(1, PanelDom::byClass($html, 'omnisyn-print-estimate'));
        $this->assertSame([], PanelDom::find($xp, '//*[' . PanelDom::cls('omnisyn-checklist-card') . ']//*[' . PanelDom::cls('omnisyn-print-estimate') . ' or ' . PanelDom::cls('omnisyn-print-status') . ']'));
    }

    #[Test]
    public function blockedAndUnpricedHaveNoPrintArea(): void
    {
        foreach (['BLOCKED', 'UNPRICED'] as $status) {
            $html = $this->view($status, $status === 'UNPRICED' ? ['unpriced' => ['scheme' => 'S', 'reason' => 'r', 'missing_codes' => ['9Z'], 'fill_with' => 'gross_sgd']] : [])['html'];

            $this->assertSame([], PanelDom::byClass($html, 'omnisyn-print-estimate'), $status);
            $this->assertSame([], PanelDom::byClass($html, 'omnisyn-print-status'), $status);
            $this->assertStringNotContainsString('Print patient cost estimate', PanelDom::text($html), $status);
        }
    }

    #[Test]
    public function theMarkCompleteButtonStartsDisabledAndThePrintButtonCarriesTheClaimRef(): void
    {
        $html = $this->view('ADVISORY', ['claim_ref' => 'CLM-777', 'advisories' => [self::advisory('ERR-33', 'One', ['Check passport'])]])['html'];
        $xp = PanelDom::xpath($html);
        $complete = PanelDom::find($xp, '//button[normalize-space(.)="Mark checklist complete"]');
        $print = PanelDom::find($xp, '//button[normalize-space(.)="Print patient cost estimate"]');

        $this->assertCount(1, $complete);
        $this->assertTrue($complete[0]->hasAttribute('disabled'));
        $this->assertCount(1, $print);
        $this->assertSame('CLM-777', $print[0]->getAttribute('data-claim-ref'));
        $this->assertFalse($print[0]->hasAttribute('disabled'));
        $this->assertSame('', $complete[0]->getAttribute('data-omnisyn-checklist-complete'));
    }

    /**
     * @return iterable<string, array{string, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function printVisibilityProvider(): iterable
    {
        yield 'CLEARED' => ['CLEARED', true];
        yield 'ADVISORY' => ['ADVISORY', true];
        yield 'REFERRED' => ['REFERRED', true];
        yield 'STATUTORY_OVERRIDE' => ['STATUTORY_OVERRIDE', true];
        yield 'BLOCKED' => ['BLOCKED', false];
        yield 'UNPRICED' => ['UNPRICED', false];
    }

    #[Test]
    #[DataProvider('printVisibilityProvider')]
    public function thePrintButtonIsShownOnlyWhenCheckedAndNotBlockedOrUnpriced(string $status, bool $shown): void
    {
        $claim = ['advisories' => [self::advisory('ERR-33', 'One', ['Check passport'])]];
        if ($status === 'UNPRICED') {
            $claim['unpriced'] = ['scheme' => 'S', 'reason' => 'r', 'missing_codes' => ['9Z'], 'fill_with' => 'gross_sgd'];
        }
        $text = PanelDom::text($this->view($status, $claim)['html']);

        $this->assertSame($shown, str_contains($text, 'Print patient cost estimate'));
    }

    // ---- criterion 11

    #[Test]
    public function advisoryKeepsTheUntickedConfirmBoxAndADisabledContinueButton(): void
    {
        $html = $this->view('ADVISORY', ['advisories' => [self::advisory('ERR-33', 'One', ['Check passport'])]])['html'];
        $confirm = PanelDom::byClass($html, 'omnisyn-confirm');
        $continue = PanelDom::byClass($html, 'omnisyn-continue');

        $this->assertCount(1, $confirm);
        $this->assertFalse($confirm[0]->hasAttribute('checked'));
        $this->assertCount(1, $continue);
        $this->assertTrue($continue[0]->hasAttribute('disabled'));
    }

    #[Test]
    public function blockedKeepsTheAlertDialogWithGoBackAndReferredDoesNotBlock(): void
    {
        $blocked = $this->view('BLOCKED', ['blocking' => [Fixtures::clerkItem('ERR-03', 'R', 'C', 'BLOCK', 1)]]);
        $dialog = PanelDom::byClass($blocked['html'], 'omnisyn-blocking-dialog');

        $this->assertTrue($blocked['blocks']);
        $this->assertCount(1, $dialog);
        $this->assertSame('alertdialog', $dialog[0]->getAttribute('role'));
        $this->assertCount(1, PanelDom::byClass($blocked['html'], 'omnisyn-go-back'));

        $referred = $this->view('REFERRED', ['blocking' => [Fixtures::clerkItem('ERR-27', 'R', 'C', 'BLOCK', 1)]]);
        $this->assertFalse($referred['blocks']);
        $this->assertSame([], PanelDom::byClass($referred['html'], 'omnisyn-blocking-dialog'));
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function blockingFlagProvider(): iterable
    {
        foreach (self::STATUSES as $status) {
            yield $status => [$status];
        }
    }

    #[Test]
    #[DataProvider('blockingFlagProvider')]
    public function blocksAndNeedsConfirmFollowTheStatusWithAndWithoutTheContext(string $status): void
    {
        $outcome = $this->view($status)['outcome'];
        $this->assertInstanceOf(CheckOutcome::class, $outcome);
        $presenter = new ResultPresenter(TwigFactory::create());

        foreach ([$presenter->present($outcome, ['n']), $presenter->present($outcome, ['n'], new PanelContext('2026-12-15', 'SYN-P1', 'COB', 10))] as $presented) {
            $this->assertSame($status === 'BLOCKED', $presented->blocks, $status);
            $this->assertSame($status === 'ADVISORY', $presented->needsConfirm, $status);
        }
    }

    #[Test]
    public function aTwoArgumentCallRendersTheSamePanelAsAnEmptyContext(): void
    {
        $outcome = $this->view('ADVISORY', ['advisories' => [self::advisory('ERR-33', 'Ask', ['Tick me'])]])['outcome'];
        $this->assertInstanceOf(CheckOutcome::class, $outcome);
        $presenter = new ResultPresenter(TwigFactory::create());

        $this->assertSame($presenter->present($outcome, ['A note'])->html, $presenter->present($outcome, ['A note'], new PanelContext())->html);
        $this->assertStringContainsString('A note', $presenter->present($outcome, ['A note'])->html);
    }

    // ---- criterion 12

    #[Test]
    public function dataBornMarkupIsEscapedEverywhere(): void
    {
        $evil = self::SCRIPT;
        $html = $this->withContext('BLOCKED', [
            'si_template' => $evil,
            'advisories' => [self::advisory($evil, $evil . 'm', [$evil . 'l'])],
            'blocking' => [Fixtures::clerkItem($evil, $evil . 'r', $evil . 'c', 'BLOCK', 1)],
            'claim_ref' => $evil . 'ref',
        ], new PanelContext($evil, $evil, $evil, 5));
        $xp = PanelDom::xpath($html);

        $this->assertSame([], PanelDom::find($xp, '//script'), 'no script element was born from data');
        $this->assertStringNotContainsString('<script>x</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;x&lt;/script&gt;', $html);
        $this->assertStringContainsString('Settlement instruction ' . self::SCRIPT, PanelDom::text($html));
        $this->assertSame(self::SCRIPT, PanelDom::byClass($html, 'omnisyn-chip')[0]->textContent);
        $this->assertStringContainsString(self::SCRIPT, PanelDom::byClass($html, 'omnisyn-appbar-token')[0]->textContent);
        $this->assertStringContainsString(self::SCRIPT, PanelDom::byClass($html, 'omnisyn-appbar-claim-type')[0]->textContent);
        foreach (PanelDom::find($xp, '//*[@data-omnisyn-item-code]') as $node) {
            $this->assertSame(self::SCRIPT, $node->getAttribute('data-omnisyn-item-code'));
        }
        $this->assertDoesNotMatchRegularExpression('/="[^"]*<script/i', $html, 'no raw markup inside an attribute');
    }

    #[Test]
    public function aChecklistEntryWithMarkupIsEscapedText(): void
    {
        $html = $this->view('ADVISORY', ['advisories' => [self::advisory('ERR-33', 'One', [self::SCRIPT])]])['html'];
        $boxes = self::checklistBoxes($html);

        $this->assertCount(1, $boxes);
        $this->assertNotNull($boxes[0]->parentNode);
        $this->assertSame(self::SCRIPT, trim($boxes[0]->parentNode->textContent));
        $this->assertSame([], PanelDom::find(PanelDom::xpath($html), '//script'));
    }

    // ---- criterion 13 (panel stylesheet)

    /**
     * @return list<string>
     */
    private static function selectors(string $file): array
    {
        $selectors = [];
        foreach (PanelDom::cssRules((string) file_get_contents(PanelDom::moduleDir() . '/public/css/' . $file)) as $rule) {
            if ($rule['at'] === '@page') {
                continue;
            }
            foreach (explode(',', $rule['selector']) as $selector) {
                $selectors[] = trim($selector);
            }
        }
        return $selectors;
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function stylesheetProvider(): iterable
    {
        yield 'omnisyn.css' => ['omnisyn.css'];
        yield 'omnisyn-print.css' => ['omnisyn-print.css'];
    }

    #[Test]
    #[DataProvider('stylesheetProvider')]
    public function everySelectorStartsWithAnOmnisynClassAndNoGlobalElementIsStyled(string $file): void
    {
        $this->assertFileExists(PanelDom::moduleDir() . '/public/css/' . $file);
        $selectors = self::selectors($file);
        $this->assertNotSame([], $selectors);
        foreach ($selectors as $selector) {
            $this->assertMatchesRegularExpression('/^\.omnisyn-[\w-]+/', $selector, $file . ': ' . $selector);
            $this->assertDoesNotMatchRegularExpression('/(^|[\s>+~,])(body|html|table|\.btn|\.alert)(?![\w-])\s*$/', $selector, $file . ' styles a global element: ' . $selector);
        }
    }

    #[Test]
    #[DataProvider('stylesheetProvider')]
    public function theStylesheetsHaveNoImportAndNoRemoteUrlAndFontListsAreStacks(string $file): void
    {
        $css = (string) file_get_contents(PanelDom::moduleDir() . '/public/css/' . $file);
        $this->assertDoesNotMatchRegularExpression('/@import/i', $css);
        $this->assertDoesNotMatchRegularExpression('#url\(\s*[\'"]?\s*(https?:)?//#i', $css);
        $this->assertDoesNotMatchRegularExpression('/@font-face/i', $css, 'no font is bundled or fetched');
        $fonts = 0;
        foreach (PanelDom::cssRules($css) as $rule) {
            if (preg_match_all('/(?:^|;)\s*font-family\s*:\s*([^;]+)/i', $rule['body'], $m) < 1) {
                continue;
            }
            foreach ($m[1] as $list) {
                $fonts++;
                $items = array_map(static fn (string $f): string => trim($f, " \t\"'"), explode(',', trim($list)));
                $this->assertContains(end($items), ['sans-serif', 'serif', 'monospace', 'system-ui', 'inherit'], $file . ': ends in a generic family: ' . $list);
                if (count($items) > 1) {
                    $this->assertContains($items[0], ['Montserrat', 'Inter'], $file . ': starts with Montserrat or Inter: ' . $list);
                }
            }
        }
        if ($file === 'omnisyn.css') {
            $this->assertGreaterThanOrEqual(2, $fonts, 'heading and body stacks are declared');
        }
    }

    #[Test]
    public function theStylesheetUsesTheBrandColoursAsCustomPropertiesOnThePanel(): void
    {
        $css = strtolower((string) file_get_contents(PanelDom::moduleDir() . '/public/css/omnisyn.css'));
        foreach (['#02254a', '#0487a0', '#dc181c', '#eaf4f7', '#f6fafb', '#d5e3e9', '#0f2238', '#4a6274'] as $brand) {
            $this->assertStringContainsString($brand, $css, 'brand colour ' . $brand);
        }
        $rules = PanelDom::cssRules($css);
        $this->assertNotNull(PanelDom::declaration($rules, '.omnisyn-panel', '--omnisyn-navy') ?? $this->anyCustomProperty($rules), 'custom properties on .omnisyn-panel');
    }

    /**
     * @param list<array{at: string, selector: string, body: string}> $rules
     */
    private function anyCustomProperty(array $rules): ?string
    {
        foreach ($rules as $rule) {
            if (in_array('.omnisyn-panel', array_map(trim(...), explode(',', $rule['selector'])), true) && preg_match('/--[\w-]+\s*:\s*#/', $rule['body']) === 1) {
                return 'found';
            }
        }
        return null;
    }

    // ---- criterion 14

    #[Test]
    public function noRemoteUrlInAnySrcHrefOrStyleOfThePanel(): void
    {
        $html = $this->withContext('ADVISORY', ['advisories' => [self::advisory('ERR-33', 'One', ['Check passport'])]] + self::settlement(self::oncologySettlement()), new PanelContext('2026-12-15', 'SYN-P77', 'ONCOLOGY', 1900));

        foreach (PanelDom::find(PanelDom::xpath($html), '//*[@src or @href or @style or @srcset or @action]') as $node) {
            foreach (['src', 'href', 'style', 'srcset', 'action'] as $attribute) {
                $this->assertDoesNotMatchRegularExpression('#https?://#i', $node->getAttribute($attribute), $attribute . ' of <' . $node->tagName . '>');
            }
        }
        $this->assertDoesNotMatchRegularExpression('#<(link|img|iframe|script)\b[^>]*https?://#i', $html);
    }
}
