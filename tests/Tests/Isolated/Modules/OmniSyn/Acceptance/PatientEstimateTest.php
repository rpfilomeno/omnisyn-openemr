<?php

/**
 * Plan omnisyn-result-panel-design, criteria 16 to 22: the patient printout (mock-up B), rendered by the real
 * PrintController and Twig on fake client, name, facility and billing readers.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance;

require_once dirname(__DIR__) . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Print\BillItem;
use OpenEMR\Modules\OmniSyn\Print\Facility;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ControllerRig;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeHttpClient;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\PanelDom;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\PrintRig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class PatientEstimateTest extends TestCase
{
    private const SCRIPT = '<script>x</script>"';

    /**
     * The visible text of the printout body, whitespace collapsed (the document title is not part of it).
     */
    private static function text(string $html): string
    {
        $body = (string) preg_replace('#<head\b.*?</head>#is', '', $html);
        return PanelDom::plainText($body);
    }

    /**
     * @return array<string, int|float|null>
     */
    private static function oncology(): array
    {
        return PrintRig::settlement(3500, 0, 2000, 1120, 361, 19);
    }

    // ---- criterion 16

    #[Test]
    public function theSectionsArePresentInOrder(): void
    {
        $print = new PrintRig($this);
        $response = $print->print('CLEARED', ['settlement' => self::oncology(), 'claim_ref' => 'CLM-EST-42']);
        $this->assertSame(200, $response->getStatusCode());
        $text = self::text($print->html($response));

        $markers = [
            'WHOSE VIEW: PATIENT',
            'Printed at the counter by the clinic and handed to the patient. Not an app.',
            'Raffles Oncology Clinic',
            'Estimate no. CLM-EST-42',
            '15 December 2026',
            'Your bill, before treatment',
            'For Tan Siew Lan',
            'You pay today',
            'What the bill is for',
            'Total bill',
            'Who pays what',
            'Patient signature: I have read this estimate',
            'Date',
            'Checked by OmniSyn SG. Health in sync. Live in balance.',
        ];
        $last = -1;
        foreach ($markers as $marker) {
            $at = strpos($text, $marker, $last + 1);
            $this->assertNotFalse($at, $marker . ' is missing or out of order in: ' . $text);
            $last = $at;
        }
    }

    #[Test]
    public function thePayersTableEndsWithAYouRowAndTheDocumentIsCompleteAndStandalone(): void
    {
        $print = new PrintRig($this);
        $html = $print->html($print->print('CLEARED', ['settlement' => self::oncology()]));
        $xp = PanelDom::xpath($html);
        $rows = PanelDom::find($xp, '//table[' . PanelDom::cls('omnisyn-est-payers') . ']//tbody/tr');

        $this->assertNotSame([], $rows);
        $this->assertStringContainsString('<!DOCTYPE html>', $html);
        $this->assertStringContainsString('</html>', $html);
        $last = $rows[count($rows) - 1];
        $this->assertTrue(str_starts_with(PanelDom::nodeText($last), 'You'), 'the final row is the You row: ' . PanelDom::nodeText($last));
        $this->assertSame([], PanelDom::find($xp, '//script'), 'the printout runs no script');
    }

    #[Test]
    public function theDateIsTheEncounterDateInWordsOrTodayFromTheClockWhenTheEncounterHasNone(): void
    {
        $dated = new PrintRig($this, serviceDate: '2026-12-05');
        $this->assertStringContainsString('5 December 2026', self::text($dated->html($dated->print('CLEARED', ['settlement' => self::oncology()]))));

        $undated = new PrintRig($this, serviceDate: null);
        $html = $undated->html($undated->print('CLEARED', ['settlement' => self::oncology()]));
        $today = $undated->rig->h->clock->now();
        $this->assertStringContainsString($today->format('j F Y'), self::text($html));
    }

    // ---- criterion 17

    #[Test]
    public function youPayTodayEqualsSettlementCashAndTheYouRowAndTheTotalEqualsTheBill(): void
    {
        $print = new PrintRig($this);
        $html = $print->html($print->print('CLEARED', ['settlement' => self::oncology()]));
        $xp = PanelDom::xpath($html);

        $pay = PanelDom::byClass($html, 'omnisyn-est-pay-amount');
        $this->assertCount(1, $pay);
        $this->assertSame('S$0', PanelDom::nodeText($pay[0]));
        $you = PanelDom::byClass($html, 'omnisyn-est-you');
        $this->assertCount(1, $you);
        $this->assertSame('You S$0', PanelDom::nodeText($you[0]));
        $total = PanelDom::byClass($html, 'omnisyn-est-total');
        $this->assertCount(1, $total);
        $this->assertSame('Total bill S$3500', PanelDom::nodeText($total[0]));
        $note = PanelDom::byClass($html, 'omnisyn-est-pay-note');
        $this->assertCount(1, $note);
        $this->assertSame('Your plans and government assistance cover the full bill of S$3500. Nothing is billed to you later for this visit.', PanelDom::nodeText($note[0]));

        $payers = [];
        foreach (PanelDom::find($xp, '//tr[' . PanelDom::cls('omnisyn-est-payer') . ']') as $row) {
            $payers[] = PanelDom::nodeText($row);
        }
        $this->assertCount(4, $payers);
        $this->assertMatchesRegularExpression('/^Your employer’s plan/u', $payers[0]);
        $this->assertStringEndsWith('S$2000', $payers[0]);
        $this->assertStringContainsString('Employer benefit', $payers[0]);
        $this->assertStringStartsWith('Government assistance', $payers[1]);
        $this->assertStringEndsWith('S$1120', $payers[1]);
        $this->assertStringStartsWith('Your insurance plan', $payers[2]);
        $this->assertStringEndsWith('S$361', $payers[2]);
        $this->assertStringStartsWith('Your MediSave', $payers[3]);
        $this->assertStringEndsWith('S$19', $payers[3]);
    }

    #[Test]
    public function aPositiveCashIsShownAsReturnedWithTheOwingSentence(): void
    {
        $print = new PrintRig($this);
        $html = $print->html($print->print('ADVISORY', ['settlement' => PrintRig::settlement(112.5, 12.5, corp: 100)]));

        $this->assertSame('S$12.50', PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-est-pay-amount')[0]));
        $this->assertSame('You S$12.50', PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-est-you')[0]));
        $this->assertSame('Total bill S$112.50', PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-est-total')[0]));
        $this->assertSame('Your bill is S$112.50. The table below shows who pays what, and what you pay today.', PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-est-pay-note')[0]));
        $this->assertStringNotContainsString('cover the full bill', self::text($html));
        $this->assertStringNotContainsString('12.500', $html);
        $this->assertStringNotContainsString('S$12.5<', $html);
    }

    #[Test]
    public function nullAndZeroBucketsHaveNoPayerRow(): void
    {
        $print = new PrintRig($this);
        $html = $print->html($print->print('CLEARED', ['settlement' => PrintRig::settlement(2400, 0, corp: 2400, subsidy: 0, ip: null, medisave: 0)]));
        $rows = array_map(PanelDom::nodeText(...), PanelDom::byClass($html, 'omnisyn-est-payer'));

        $this->assertCount(1, $rows);
        $this->assertMatchesRegularExpression('/^Your employer’s plan/u', $rows[0]);
        $text = self::text($html);
        foreach (['Government assistance', 'Your insurance plan', 'Your MediSave'] as $absent) {
            $this->assertStringNotContainsString($absent, $text);
        }
    }

    #[Test]
    public function noFigureAppearsThatIsNotInTheFixtureOrTheDate(): void
    {
        $print = new PrintRig($this, facility: new Facility(null, null, null));
        $print->saved('1B', 'Consult', '3500.00');
        $html = $print->html($print->print('CLEARED', ['settlement' => self::oncology(), 'claim_ref' => 'CLM-X']));
        $text = self::text($html);
        $withoutToken = str_replace($print->rig->tokens->forPid(ControllerRig::PID), '', $text);

        preg_match_all('/S\$\s*([\d.]+)/', $withoutToken, $m);
        $amounts = array_unique($m[1]);
        sort($amounts);
        $expected = ['0', '1120', '19', '2000', '361', '3500'];
        sort($expected);
        $this->assertSame($expected, $amounts);
    }

    #[Test]
    public function aNullCashShowsNotAssessedAndNoSentence(): void
    {
        $print = new PrintRig($this);
        $html = $print->html($print->print('CLEARED', ['settlement' => PrintRig::settlement(3500, null, corp: 3500)]));

        $this->assertSame('Not assessed', PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-est-pay-amount')[0]));
        $this->assertSame([], PanelDom::byClass($html, 'omnisyn-est-pay-note'));
        $text = self::text($html);
        $this->assertStringNotContainsString('Your bill is', $text);
        $this->assertStringNotContainsString('cover the full bill', $text);
        $this->assertStringNotContainsString('S$0', $text);
        $this->assertStringContainsString('You Not assessed', $text);
    }

    // ---- criterion 18

    #[Test]
    public function missingFacilityAddressPhoneAndClaimRefGiveTheVisiblePlaceholders(): void
    {
        $print = new PrintRig($this, facility: new Facility('Clinic Only Name', null, null));
        $html = $print->html($print->print('CLEARED', ['settlement' => self::oncology(), 'claim_ref' => '']));
        $text = self::text($html);

        $this->assertStringContainsString('[Clinic address] · [Phone]', $text);
        $this->assertStringContainsString('[Estimate no.]', $text);
        $this->assertStringContainsString('Clinic Only Name', $text);
    }

    #[Test]
    public function noFacilityNameMeansNoClinicNameElement(): void
    {
        foreach ([null, new Facility(null, '1 Road', '123'), new Facility('', '1 Road', '123')] as $facility) {
            $print = new PrintRig($this, facility: $facility);
            $html = $print->html($print->print('CLEARED', ['settlement' => self::oncology()]));

            $this->assertSame([], PanelDom::byClass($html, 'omnisyn-est-clinic-name'));
        }
    }

    #[Test]
    public function aFacilityWithAnAddressAndPhoneShowsThemInsteadOfThePlaceholders(): void
    {
        $print = new PrintRig($this);
        $text = self::text($print->html($print->print('CLEARED', ['settlement' => self::oncology()])));

        $this->assertStringContainsString('1 Orchard Road, Singapore · +65 6000 0000', $text);
        $this->assertStringNotContainsString('[Clinic address]', $text);
        $this->assertStringNotContainsString('[Phone]', $text);
        $this->assertStringNotContainsString('[Estimate no.]', $text);
    }

    #[Test]
    public function theForLineEndsAfterTheNameWithoutAClaimTypeAndNamesItWhenOneIsGiven(): void
    {
        $print = new PrintRig($this);
        $plain = $print->html($print->print('CLEARED', ['settlement' => self::oncology()]));
        $this->assertSame('For Tan Siew Lan', PanelDom::nodeText(PanelDom::byClass($plain, 'omnisyn-est-for')[0]));

        $typed = new PrintRig($this);
        $html = $typed->html($typed->print('CLEARED', ['settlement' => self::oncology()], ['claim_type' => 'ONCOLOGY']));
        $line = PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-est-for')[0]);
        $this->assertStringStartsWith('For Tan Siew Lan', $line);
        $this->assertStringContainsStringIgnoringCase('oncology', $line);
        $this->assertGreaterThan(strlen('For Tan Siew Lan'), strlen($line));
    }

    // ---- criterion 19

    #[Test]
    public function theReaderNameIsInTheForLine(): void
    {
        $print = new PrintRig($this, name: 'Tan Siew Lan');
        $html = $print->html($print->print('CLEARED', ['settlement' => self::oncology()]));

        $this->assertSame('For Tan Siew Lan', PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-est-for')[0]));
        $this->assertSame([ControllerRig::PID], $print->names->reads, 'the name is read for the session patient only');
        $this->assertSame([], PanelDom::byClass($html, 'omnisyn-est-name-blank'));
    }

    /**
     * @return iterable<string, array{string|null}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function noNameProvider(): iterable
    {
        yield 'null' => [null];
        yield 'empty' => [''];
        yield 'blanks' => ['   '];
    }

    #[Test]
    #[DataProvider('noNameProvider')]
    public function noNameGivesABlankNameLineAndTheTokenInItsOwnElementAndNoOtherName(?string $name): void
    {
        $print = new PrintRig($this, name: $name);
        $html = $print->html($print->print('CLEARED', ['settlement' => self::oncology()]));
        $token = $print->rig->tokens->forPid(ControllerRig::PID);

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
    public function theNameFeesAndCodeTextNeverReachOmniSynTheCheckResponseOrTheOutbox(): void
    {
        $codeText = 'Pembrolizumab secret infusion';
        $print = new PrintRig($this);
        $print->saved('1B', $codeText, '1234.56');
        $print->saved('2C', 'Second', '1.44');
        $rig = $print->rig;

        // A check first (validate succeeds), then one that is skipped so the outbox holds a row, then the print.
        $rig->h->http->enqueue($rig->putOk(), FakeHttpClient::json(200, $rig->claim('CLEARED', ['settlement' => PrintRig::settlement(1236, 0, corp: 1236)])));
        $checkBody = ControllerRig::decode($rig->check()->handle($rig->checkPost(['source' => 'saved', 'action' => 'check'])));
        $rig->h->http->enqueue(FakeHttpClient::json(503, ['error' => 'down']), ControllerRig::eventOk());
        $skipBody = ControllerRig::decode($rig->check()->handle($rig->checkPost(['source' => 'saved', 'action' => 'check'])));
        $response = $print->print('CLEARED', ['settlement' => PrintRig::settlement(1236, 0, corp: 1236)]);

        $this->assertSame(200, $response->getStatusCode());
        $printed = $print->html($response);
        $this->assertStringContainsString('Tan Siew Lan', $printed);
        $this->assertStringContainsString($codeText, $printed);
        $this->assertStringContainsString('1234.56', $printed);

        $outbox = json_encode(array_map(static fn (array $row): array => $row['event']->body(), $rig->outboxRepo->rows), JSON_THROW_ON_ERROR);
        $bodies = implode("\n", array_map(static fn ($request): string => $request->body . ' ' . $request->path . ' ' . $request->query, $rig->h->http->requests()));
        $checks = json_encode([$checkBody, $skipBody], JSON_THROW_ON_ERROR);
        $this->assertJson($outbox);
        $this->assertStringContainsString('CHECK_SKIPPED', $outbox, 'the outbox holds the skipped-check event this test inspects');
        foreach (['Tan Siew Lan', 'Siew', $codeText, 'Pembrolizumab', '1234.56'] as $secret) {
            $this->assertStringNotContainsString($secret, $bodies, 'request to OmniSyn: ' . $secret);
            $this->assertStringNotContainsString($secret, $outbox, 'outbox: ' . $secret);
            $this->assertStringNotContainsString($secret, $checks, 'check response: ' . $secret);
        }
        foreach ($rig->h->http->requests() as $request) {
            $this->assertNotSame('', $request->path);
        }
    }

    #[Test]
    public function theLoggerNeverSeesTheNameOrTheItems(): void
    {
        $print = new PrintRig($this);
        $print->saved('1B', 'Secret item text', '3500.00');
        $print->print('CLEARED', ['settlement' => PrintRig::settlement(3500, 0, corp: 3500)]);

        $logged = $print->rig->h->logger->dump();
        foreach (['Tan Siew Lan', 'Secret item text', '3500.00', 'Raffles Oncology Clinic'] as $secret) {
            $this->assertStringNotContainsString($secret, $logged);
        }
    }

    #[Test]
    public function theResponseIsNoStoreAndExactlyOneAuditEventIsWrittenWithoutTheName(): void
    {
        $print = new PrintRig($this);
        $response = $print->print('CLEARED', ['settlement' => self::oncology()]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertCount(1, $print->auditor->events);
        $event = $print->auditor->events[0];
        $this->assertSame(ControllerRig::PID, $event['pid']);
        $this->assertSame('clinic_user', $event['actor']);
        $this->assertStringNotContainsString('Siew', json_encode($event, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('Tan', json_encode($event, JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function theAuditorSourceHandlesNoNameOrItems(): void
    {
        $source = (string) file_get_contents(PanelDom::moduleDir() . '/src/Print/EventAuditPrintAuditor.php');
        $this->assertDoesNotMatchRegularExpression('/fname|lname|patient_data|PatientNameReader|BillingLineReader|code_text/i', $source);
        $this->assertStringContainsString('EventAuditLogger', $source);
    }

    // ---- criterion 20

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function refusalProvider(): iterable
    {
        yield 'blocked claim' => ['blocked'];
        yield 'unpriced claim' => ['unpriced'];
        yield 'skipped (OmniSyn down)' => ['skipped'];
        yield 'no patient open' => ['no-pid'];
        yield 'no encounter open' => ['no-encounter'];
        yield 'no claim ref' => ['no-claim-ref'];
        yield 'claim of another encounter' => ['foreign-encounter'];
        yield 'claim without encounter ref' => ['no-encounter-ref'];
    }

    #[Test]
    #[DataProvider('refusalProvider')]
    public function aRefusalIsGenericAndReadsNothingFromOpenEmr(string $case): void
    {
        $print = new PrintRig($this);
        $print->saved('1B', 'Secret item text', '3500.00');
        $rig = $print->rig;
        $fields = ['action' => 'print', 'claim_ref' => ControllerRig::CLAIM_REF];
        $settlement = ['settlement' => self::oncology()];
        match ($case) {
            'blocked' => $rig->h->http->enqueue(FakeHttpClient::json(200, $rig->claim('BLOCKED', $settlement))),
            'unpriced' => $rig->h->http->enqueue(FakeHttpClient::json(200, $rig->claim('UNPRICED', $settlement + ['unpriced' => ['scheme' => 'S', 'reason' => 'r', 'missing_codes' => ['9Z'], 'fill_with' => 'gross_sgd']]))),
            'skipped' => $rig->h->http->enqueue(FakeHttpClient::json(500, ['error' => 'boom'])),
            'no-pid' => $rig->gate->pid = 0,
            'no-encounter' => $rig->gate->encounter = 0,
            'no-claim-ref' => $fields['claim_ref'] = '',
            'foreign-encounter' => $rig->h->http->enqueue(FakeHttpClient::json(200, \OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Fixtures::claim('CLEARED', $settlement))),
            'no-encounter-ref' => $rig->h->http->enqueue(FakeHttpClient::json(200, ['encounter_ref' => null] + $rig->claim('CLEARED', $settlement))),
            default => throw new \UnexpectedValueException($case),
        };

        $response = $print->controller()->handle($rig->post($fields));
        $content = (string) $response->getContent();
        $body = ControllerRig::decode($response);

        $this->assertGreaterThanOrEqual(400, $response->getStatusCode(), $case);
        $this->assertLessThan(600, $response->getStatusCode(), $case);
        $this->assertArrayNotHasKey('html', $body);
        foreach (['Tan Siew Lan', 'Secret item text', '3500', 'Raffles', 'Exception', 'Stack trace', '#0', '.php', 'Error'] as $leak) {
            $this->assertStringNotContainsString($leak, $content, $case . ': ' . $leak);
        }
        $this->assertSame([], $print->auditor->events, 'a refused print is not audited as a print');
        $this->assertSame([], $print->names->reads, 'nothing of the patient is read on a refusal');
        $this->assertSame([], $print->billing->reads);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    #[Test]
    public function theClaimRefAndPidComeFromTheSessionNeverFromTheRequest(): void
    {
        $print = new PrintRig($this);
        $print->saved('1B', 'Mine', '100.00');
        $print->billing->add(99, 77, new BillItem('TOSP', '9Z', '', 'Someone else', '100.00'));
        $response = $print->print('CLEARED', ['settlement' => PrintRig::settlement(100, 0, corp: 100)], ['pid' => '99', 'encounter' => '77', 'facility_id' => '1']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([[ControllerRig::PID, ControllerRig::ENCOUNTER]], $print->billing->reads);
        $this->assertSame([ControllerRig::PID], $print->names->reads);
        $this->assertSame([ControllerRig::FACILITY], $print->facilities->reads);
        $this->assertStringNotContainsString('Someone else', $print->html($response));
    }

    #[Test]
    public function aRequestWithoutTheCsrfTokenOrWithoutTheAclGetsTheSameDenialAsCheck(): void
    {
        $print = new PrintRig($this);
        $rig = $print->rig;
        $check = $rig->check()->handle($rig->post(['source' => 'saved'], csrf: false));
        $printed = $print->controller()->handle($rig->post(['action' => 'print', 'claim_ref' => ControllerRig::CLAIM_REF], csrf: false));

        $this->assertGreaterThanOrEqual(400, $check->getStatusCode());
        $this->assertSame($check->getStatusCode(), $printed->getStatusCode());
        $this->assertSame($check->getContent(), $printed->getContent());

        $rig->gate->mayCheck = false;
        $check = $rig->check()->handle($rig->post(['source' => 'saved']));
        $printed = $print->controller()->handle($rig->post(['action' => 'print', 'claim_ref' => ControllerRig::CLAIM_REF]));
        $this->assertGreaterThanOrEqual(400, $check->getStatusCode());
        $this->assertSame($check->getStatusCode(), $printed->getStatusCode());
        $this->assertSame($check->getContent(), $printed->getContent());
        $this->assertSame([], $print->names->reads);
        $this->assertSame([], $rig->h->http->requests(), 'a denied request reaches no one');
    }

    // ---- criterion 21

    #[Test]
    public function thePrintStylesheetSetsThePageColourFidelityAndBreaks(): void
    {
        $file = PanelDom::moduleDir() . '/public/css/omnisyn-print.css';
        $this->assertFileExists($file);
        $rules = PanelDom::cssRules((string) file_get_contents($file));

        $page = array_values(array_filter($rules, static fn (array $r): bool => $r['at'] === '@page'));
        $this->assertCount(1, $page);
        $this->assertMatchesRegularExpression('/size\s*:\s*A4\b/i', $page[0]['body']);
        $this->assertMatchesRegularExpression('/margin\s*:\s*\S+/i', $page[0]['body']);

        $this->assertSame('exact', PanelDom::declaration($rules, '.omnisyn-est', 'print-color-adjust', '@media print'));
        $this->assertSame('exact', PanelDom::declaration($rules, '.omnisyn-est', '-webkit-print-color-adjust', '@media print'));
        $tables = 0;
        foreach ($rules as $rule) {
            if ($rule['at'] === '@media print' && preg_match('/\.omnisyn-est-(table|items|payers)\b/', $rule['selector']) === 1 && preg_match('/break-inside\s*:\s*avoid/', $rule['body']) === 1) {
                $tables++;
            }
        }
        $this->assertGreaterThanOrEqual(1, $tables, 'break-inside: avoid on the tables in @media print');
        $hidden = false;
        foreach ($rules as $rule) {
            if ($rule['at'] === '@media print' && str_contains($rule['selector'], '.omnisyn-est-banner') && preg_match('/display\s*:\s*none/', $rule['body']) === 1) {
                $hidden = true;
            }
        }
        $this->assertTrue($hidden, 'the banner is display:none in @media print');
    }

    #[Test]
    public function theBannerIsHiddenOnPaperButNotOnScreen(): void
    {
        $rules = PanelDom::cssRules((string) file_get_contents(PanelDom::moduleDir() . '/public/css/omnisyn-print.css'));

        foreach ($rules as $rule) {
            if ($rule['at'] === '' && in_array('.omnisyn-est-banner', array_map(trim(...), explode(',', $rule['selector'])), true)) {
                $this->assertDoesNotMatchRegularExpression('/display\s*:\s*none/', $rule['body'], 'visible in the screen preview');
            }
        }
        $this->assertNotNull(PanelDom::declaration($rules, '.omnisyn-est-banner', 'display', '@media print'));
    }

    #[Test]
    public function theDocumentLoadsTheStylesheetByARootRelativeUrlOnly(): void
    {
        $print = new PrintRig($this);
        $html = $print->html($print->print('CLEARED', ['settlement' => self::oncology()]));
        $links = PanelDom::find(PanelDom::xpath($html), '//link');

        $this->assertCount(1, $links);
        $this->assertSame('stylesheet', $links[0]->getAttribute('rel'));
        $this->assertSame('/css/omnisyn-print.css', $links[0]->getAttribute('href'));
    }

    // ---- criterion 14 (printout) and 22

    #[Test]
    public function noRemoteUrlInAnySrcHrefOrStyleOfThePrintout(): void
    {
        $print = new PrintRig($this);
        $print->saved('1B', 'Item', '3500.00');
        $html = $print->html($print->print('CLEARED', ['settlement' => self::oncology()]));

        foreach (PanelDom::find(PanelDom::xpath($html), '//*[@src or @href or @style or @srcset or @action]') as $node) {
            foreach (['src', 'href', 'style', 'srcset', 'action'] as $attribute) {
                $this->assertDoesNotMatchRegularExpression('#https?://#i', $node->getAttribute($attribute), $attribute);
            }
        }
        $this->assertDoesNotMatchRegularExpression('#<(img|iframe|script)\b#i', $html);
    }

    #[Test]
    public function dataBornMarkupIsEscapedEverywhereInThePrintout(): void
    {
        $evil = self::SCRIPT;
        $print = new PrintRig($this, name: $evil . 'n', facility: new Facility($evil . 'f', $evil . 'a', $evil . 'p'));
        $print->billing->add(ControllerRig::PID, ControllerRig::ENCOUNTER, new BillItem('TOSP', $evil . 'code', $evil . 'mod', $evil . 'text', '100.00'));
        $print->billing->add(ControllerRig::PID, ControllerRig::ENCOUNTER, new BillItem('TOSP', $evil . 'code2', $evil . 'mod2', '', null));
        $html = $print->html($print->print('CLEARED', ['claim_ref' => $evil . 'ref', 'settlement' => PrintRig::settlement(100, 0, corp: 100)], ['claim_type' => 'ONCOLOGY']));
        $xp = PanelDom::xpath($html);

        $this->assertSame([], PanelDom::find($xp, '//script'));
        $this->assertStringNotContainsString('<script>x</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;x&lt;/script&gt;', $html);
        $this->assertDoesNotMatchRegularExpression('/="[^"]*<script/i', $html);
        $text = self::text($html);
        foreach (['n', 'f', 'a', 'p', 'ref'] as $tail) {
            $this->assertStringContainsString(self::SCRIPT . $tail, PanelDom::collapse(html_entity_decode(strip_tags($html))), 'raw text of ' . $tail . ' is shown as text');
        }
        $this->assertNotSame('', $text);
    }

    #[Test]
    public function theItemDescriptionFallbackIsEscapedToo(): void
    {
        $evil = self::SCRIPT;
        $print = new PrintRig($this);
        $print->billing->add(ControllerRig::PID, ControllerRig::ENCOUNTER, new BillItem('TOSP', $evil . 'code', $evil . 'mod', '', '100.00'));
        $html = $print->html($print->print('CLEARED', ['settlement' => PrintRig::settlement(100, 0, corp: 100)]));

        $this->assertSame([], PanelDom::find(PanelDom::xpath($html), '//script'));
        $this->assertStringContainsString('&lt;script&gt;x&lt;/script&gt;', $html);
    }
}
