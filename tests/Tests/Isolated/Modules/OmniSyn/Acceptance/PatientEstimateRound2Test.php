<?php

/**
 * Plan omnisyn-result-panel-design, fix round: the printout shows the name only with the demographics permission,
 * refused and denied prints are audited by reason code only, an impossible encounter date falls back to today, every
 * printout amount uses one format, and the panel prints the advisory message once.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance;

require_once dirname(__DIR__) . '/Support/autoload.php';

use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ControllerRig;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeHttpClient;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Fixtures;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\PanelDom;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\PresenterRig;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\PrintRig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class PatientEstimateRound2Test extends TestCase
{
    private static function text(string $html): string
    {
        return PanelDom::plainText((string) preg_replace('#<head\b.*?</head>#is', '', $html));
    }

    // ---- (a) the name needs the demographics permission

    #[Test]
    public function withoutTheDemographicsPermissionTheNameIsNeverReadAndTheTokenIsPrinted(): void
    {
        $print = new PrintRig($this, mayReadName: false);
        $html = $print->html($print->print('CLEARED', ['settlement' => PrintRig::settlement(100, 0, corp: 100)]));
        $token = $print->rig->tokens->forPid(ControllerRig::PID);

        $this->assertSame([], $print->names->reads, 'the name reader is never called');
        $this->assertGreaterThanOrEqual(1, $print->nameAccess->asked);
        $this->assertSame([], PanelDom::byClass($html, 'omnisyn-est-for'), 'no name and no claim type: no For line');
        $tokenElements = PanelDom::byClass($html, 'omnisyn-est-token-value');
        $this->assertCount(1, $tokenElements);
        $this->assertSame($token, $tokenElements[0]->textContent);
        $this->assertSame(1, substr_count($html, $token));
        $blank = PanelDom::byClass($html, 'omnisyn-est-name-blank');
        $this->assertCount(1, $blank);
        $this->assertMatchesRegularExpression('/^Patient name:\s*_{5,}$/', PanelDom::nodeText($blank[0]));
        $this->assertStringNotContainsString('Tan Siew Lan', $html);
    }

    #[Test]
    public function withThePermissionTheNameIsReadOnceForTheSessionPatientAndPrinted(): void
    {
        $print = new PrintRig($this, mayReadName: true);
        $html = $print->html($print->print('CLEARED', ['settlement' => PrintRig::settlement(100, 0, corp: 100)]));

        $this->assertSame([ControllerRig::PID], $print->names->reads);
        $this->assertSame('For Tan Siew Lan', PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-est-for')[0]));
        $this->assertSame([], PanelDom::byClass($html, 'omnisyn-est-name-blank'));
        $token = $print->rig->tokens->forPid(ControllerRig::PID);
        $this->assertSame($token, PanelDom::byClass($html, 'omnisyn-est-token-value')[0]->textContent, 'the token is printed with the name too');
        $this->assertSame(1, substr_count($html, $token));
    }

    // ---- (b) panel layout and the single advisory message

    #[Test]
    public function thePrintActionsSitInsideTheSideAsideUnderTheChecklistCard(): void
    {
        $html = PresenterRig::claim($this, 'ADVISORY', ['advisories' => [['code' => 'ERR-33', 'message' => 'Ask', 'checklist' => ['Check passport'], 'recommendation' => null, 'resolution' => 'ADVISORY']]])['html'];
        $xp = PanelDom::xpath($html);

        $this->assertCount(1, PanelDom::find($xp, '//aside//*[' . PanelDom::cls('omnisyn-print-actions') . ']'), 'the print block is inside the aside');
        $this->assertCount(1, PanelDom::find($xp, '//aside//*[' . PanelDom::cls('omnisyn-checklist-card') . ']/following-sibling::*[' . PanelDom::cls('omnisyn-print-actions') . ']'), 'and under the checklist card');
        $this->assertCount(1, PanelDom::find($xp, '//*[' . PanelDom::cls('omnisyn-print-actions') . ']//button[' . PanelDom::cls('omnisyn-print-estimate') . ']'));
    }

    #[Test]
    public function withNoChecklistThePrintActionsAreStillRenderedInsideTheAside(): void
    {
        $html = PresenterRig::claim($this, 'CLEARED')['html'];
        $xp = PanelDom::xpath($html);

        $this->assertSame([], PanelDom::byClass($html, 'omnisyn-checklist-card'));
        $this->assertCount(1, PanelDom::find($xp, '//aside//*[' . PanelDom::cls('omnisyn-print-actions') . ']'));
        $this->assertCount(1, PanelDom::byClass($html, 'omnisyn-print-estimate'));
        $this->assertCount(1, PanelDom::byClass($html, 'omnisyn-print-status'));
    }

    #[Test]
    public function anAdvisoryMessageThatIsTheCardMessageIsPrintedOnce(): void
    {
        $html = PresenterRig::claim($this, 'ADVISORY', ['advisories' => [['code' => 'ERR-33', 'message' => 'Unique advisory sentence', 'checklist' => [], 'recommendation' => null, 'resolution' => 'ADVISORY']]])['html'];

        $this->assertSame(1, substr_count(PanelDom::text($html), 'Unique advisory sentence'));
        $this->assertSame('Unique advisory sentence', PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-message')[0]));
    }

    #[Test]
    public function aLaterAdvisoryWithItsOwnMessageIsStillShownAndNothingElseIsLost(): void
    {
        $html = PresenterRig::claim($this, 'ADVISORY', ['advisories' => [
            ['code' => 'ERR-33', 'message' => 'First sentence', 'checklist' => [], 'recommendation' => 'First rec', 'resolution' => 'ADVISORY'],
            ['code' => 'ERR-34', 'message' => 'Second sentence', 'checklist' => [], 'recommendation' => null, 'resolution' => 'ADVISORY'],
        ]])['html'];
        $text = PanelDom::text($html);

        $this->assertSame(1, substr_count($text, 'First sentence'));
        $this->assertSame(1, substr_count($text, 'Second sentence'));
        $this->assertSame(1, substr_count($text, 'First rec'));
        $this->assertSame(['ERR-33', 'ERR-34'], array_map(static fn (\DOMElement $e): string => $e->getAttribute('data-omnisyn-item-code'), PanelDom::byClass($html, 'omnisyn-item-code')), 'both advisory codes stay');
    }

    // ---- (c) impossible dates

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function impossibleDateProvider(): iterable
    {
        yield 'February 30' => ['2026-02-30'];
        yield 'month 13' => ['2026-13-01'];
        yield 'April 31' => ['2026-04-31'];
        yield 'day 00' => ['2026-12-00'];
        yield 'not a date' => ['soon'];
    }

    #[Test]
    #[DataProvider('impossibleDateProvider')]
    public function anImpossibleEncounterDateFallsBackToTodayFromTheClock(string $date): void
    {
        $print = new PrintRig($this, serviceDate: $date);
        $html = $print->html($print->print('CLEARED', ['settlement' => PrintRig::settlement(100, 0, corp: 100)]));
        $today = $print->rig->h->clock->now()->format('j F Y');
        $printed = PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-est-date')[0]);

        $this->assertSame($today, $printed);
    }

    #[Test]
    public function aRealDateIsStillPrintedInWordsWithADateTimeSuffix(): void
    {
        $print = new PrintRig($this, serviceDate: '2026-02-28 10:11:12');
        $html = $print->html($print->print('CLEARED', ['settlement' => PrintRig::settlement(100, 0, corp: 100)]));

        $this->assertSame('28 February 2026', PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-est-date')[0]));
    }

    // ---- (d) refusals are audited by reason code only

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function refusalCaseProvider(): iterable
    {
        yield 'blocked claim' => ['blocked'];
        yield 'unpriced claim' => ['unpriced'];
        yield 'skipped (OmniSyn down)' => ['skipped'];
        yield 'no patient open' => ['no-pid'];
        yield 'no encounter open' => ['no-encounter'];
        yield 'no claim ref' => ['no-claim-ref'];
        yield 'claim of another encounter' => ['foreign-encounter'];
        yield 'failed access guard' => ['denied'];
    }

    /**
     * @return array{PrintRig, \Symfony\Component\HttpFoundation\JsonResponse}
     */
    private function refuse(string $case): array
    {
        $print = new PrintRig($this);
        $print->saved('1B', 'Secret item text', '3500.00');
        $rig = $print->rig;
        $fields = ['action' => 'print', 'claim_ref' => ControllerRig::CLAIM_REF];
        $csrf = true;
        $settlement = ['settlement' => PrintRig::settlement(3500, 0, corp: 3500)];
        match ($case) {
            'blocked' => $rig->h->http->enqueue(FakeHttpClient::json(200, $rig->claim('BLOCKED', $settlement))),
            'unpriced' => $rig->h->http->enqueue(FakeHttpClient::json(200, $rig->claim('UNPRICED', $settlement + ['unpriced' => ['scheme' => 'S', 'reason' => 'r', 'missing_codes' => ['9Z'], 'fill_with' => 'gross_sgd']]))),
            'skipped' => $rig->h->http->enqueue(FakeHttpClient::json(500, ['error' => 'boom'])),
            'no-pid' => $rig->gate->pid = 0,
            'no-encounter' => $rig->gate->encounter = 0,
            'no-claim-ref' => $fields['claim_ref'] = '',
            'foreign-encounter' => $rig->h->http->enqueue(FakeHttpClient::json(200, Fixtures::claim('CLEARED', $settlement))),
            'denied' => $csrf = false,
            default => throw new \UnexpectedValueException($case),
        };
        return [$print, $print->controller()->handle($rig->post($fields, $csrf))];
    }

    #[Test]
    #[DataProvider('refusalCaseProvider')]
    public function eachRefusedOrDeniedAttemptIsAuditedOnceByReasonCodeAndTheResponseLeaksNothing(string $case): void
    {
        [$print, $response] = $this->refuse($case);
        $content = (string) $response->getContent();

        $this->assertGreaterThanOrEqual(400, $response->getStatusCode(), $case);
        $this->assertCount(1, $print->refusals->events, $case . ' is audited exactly once');
        $event = $print->refusals->events[0];
        $this->assertMatchesRegularExpression('/^[a-z][a-z0-9-]*$/', $event['reason'], 'a short reason code');
        $this->assertSame(1, preg_match('/^[a-z][a-z0-9-]*$/', $event['reason']), 'the reason is the only free-form part');
        $this->assertSame('clinic_user', $event['actor']);
        $this->assertSame([], $print->auditor->events, 'a refusal is not recorded as a print');
        $this->assertSame([], $print->names->reads, 'the name is not read');
        $this->assertSame([], $print->billing->reads, 'the fees are not read');
        foreach (['Tan Siew Lan', 'Secret item text', '3500', 'Raffles', 'CLM-DEMO', 'Exception', '.php'] as $leak) {
            $this->assertStringNotContainsString($leak, $content, $case . ': ' . $leak);
            $this->assertStringNotContainsString($leak, json_encode($event, JSON_THROW_ON_ERROR), $case . ' audit: ' . $leak);
        }
    }

    #[Test]
    public function differentCausesGetDifferentReasonCodesAndASuccessfulPrintIsNotARefusal(): void
    {
        $reasons = [];
        foreach (['blocked', 'skipped', 'no-claim-ref', 'foreign-encounter', 'denied'] as $case) {
            [$print] = $this->refuse($case);
            $reasons[$case] = $print->refusals->events[0]['reason'];
        }
        $this->assertSame(array_values($reasons), array_values(array_unique($reasons)), 'five causes, five codes: ' . implode(',', $reasons));

        $ok = new PrintRig($this);
        $this->assertSame(200, $ok->print('CLEARED', ['settlement' => PrintRig::settlement(100, 0, corp: 100)])->getStatusCode());
        $this->assertSame([], $ok->refusals->events);
        $this->assertCount(1, $ok->auditor->events);
    }

    // ---- (e) one money format on the printout

    #[Test]
    public function everyAmountIsWholeOrTwoDecimalsWithNoThousandsSeparator(): void
    {
        $print = new PrintRig($this);
        $print->saved('1A', 'Whole fee', '2000.00');
        $print->saved('2B', 'Half fee', '800.5');
        $print->saved('3C', 'Tenth fee', '0.10');
        $html = $print->html($print->print('CLEARED', ['settlement' => PrintRig::settlement(2800.6, 0.1, corp: 2800.5)]));
        $text = self::text($html);

        preg_match_all('/S\$\s*([\d.,]+)/', $text, $m);
        $this->assertNotSame([], $m[1]);
        foreach ($m[1] as $amount) {
            $this->assertMatchesRegularExpression('/^(\d+|\d+\.\d{2})$/', $amount, 'amount ' . $amount);
        }
        $rows = array_map(PanelDom::nodeText(...), PanelDom::byClass($html, 'omnisyn-est-item'));
        $this->assertSame(['Whole fee S$2000', 'Half fee S$800.50', 'Tenth fee S$0.10'], $rows);
        $this->assertSame('Total bill S$2800.60', PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-est-total')[0]));
        $this->assertSame('S$0.10', PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-est-pay-amount')[0]));
        $this->assertSame('You S$0.10', PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-est-you')[0]));
        $payer = PanelDom::byClass($html, 'omnisyn-est-payer');
        $this->assertCount(1, $payer);
        $this->assertStringEndsWith('S$2800.50', PanelDom::nodeText($payer[0]));
    }

    #[Test]
    public function wholeFloatsAndLargeAmountsAreNotDecoratedOrSeparated(): void
    {
        $print = new PrintRig($this);
        $html = $print->html($print->print('CLEARED', ['settlement' => PrintRig::settlement(1234567.0, 0, corp: 1234567.0)]));

        $this->assertSame('Total bill S$1234567', PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-est-total')[0]));
        $this->assertStringNotContainsString('1,234', $html);
        $this->assertStringNotContainsString('1234567.0', $html);
        $this->assertStringEndsWith('S$1234567', PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-est-payer')[0]));
        $this->assertSame('S$0', PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-est-pay-amount')[0]));
    }

    #[Test]
    public function aNullAmountIsStillNotAssessedAndNeverFormattedAsZero(): void
    {
        $print = new PrintRig($this);
        $html = $print->html($print->print('CLEARED', ['settlement' => PrintRig::settlement(null, null, corp: 5)]));

        $this->assertSame('Not assessed', PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-est-pay-amount')[0]));
        $this->assertSame('Total bill Not assessed', PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-est-total')[0]));
        $this->assertStringNotContainsString('S$0', self::text($html));
    }
}
