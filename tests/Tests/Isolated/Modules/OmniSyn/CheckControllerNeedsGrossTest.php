<?php

/**
 * Plan omnisyn-require-gross: a check without a gross amount, on a claim type that prices from one, never reaches OmniSyn.
 * The clerk gets an inline "Enter the gross amount" message; an outage still fails open; a 400 that names the gross
 * is the same clerk message and never an outage.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Client\Dto\NeedsInput;
use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetMapper;
use OpenEMR\Modules\OmniSyn\Web\ResultPresenter;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ControllerRig;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeHttpClient;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\PanelRig;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\TwigFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class CheckControllerNeedsGrossTest extends TestCase
{
    private const MESSAGE = 'Enter the gross amount';
    private const MISSING_GROSS = ['error' => 'gross_sgd is required for this claim type', 'code' => 'VALIDATION', 'missing' => ['gross_sgd']];
    private const ONCOLOGY_LINES = [['type' => 'CDL_DRUG', 'amount' => '2000']];

    /**
     * @return array<string, mixed>
     */
    private static function base(): array
    {
        return ['source' => 'post', 'bill' => [['code_type' => 'TOSP', 'code' => '1B', 'units' => '1']]];
    }

    /**
     * Posts exactly the given fields (no default gross) and returns the decoded answer.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function posted(PanelRig $rig, array $fields): array
    {
        return ControllerRig::decode($rig->controller()->handle($rig->rig->post(self::base() + $fields)));
    }

    /**
     * @param array<string, mixed> $answer
     */
    private function assertNeedsGross(array $answer, string $message = ''): void
    {
        $this->assertSame('needs_gross', $answer['state'] ?? null, $message);
        $this->assertFalse($answer['blocks'] ?? null, $message);
        $this->assertFalse($answer['needs_confirm'] ?? null, $message);
        $this->assertTrue($answer['needs_input'] ?? null, $message);
        $html = $answer['html'] ?? null;
        $this->assertIsString($html);
        $this->assertStringContainsString(self::MESSAGE, $html, $message);
        $this->assertStringNotContainsString('omnisyn-contract-fault', $html, $message);
        $this->assertStringNotContainsString('not checked', $html, $message);
    }

    private function assertNothingHappened(PanelRig $rig, string $message = ''): void
    {
        $this->assertSame([], $rig->rig->sent(), 'no OmniSyn request of any kind: ' . $message);
        $this->assertCount(0, $rig->rig->h->http->requests(), $message);
        $this->assertSame([], $rig->rig->outboxRepo->rows, 'nothing queued: ' . $message);
        $this->assertSame(0, $rig->panels->rememberCalls, 'nothing remembered: ' . $message);
        $this->assertEquals(\OpenEMR\Modules\OmniSyn\Client\CircuitSnapshot::closed(), $rig->rig->h->store->get(), 'breaker untouched: ' . $message);
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function blankGrossProvider(): iterable
    {
        yield 'empty string' => [['omnisyn_gross_sgd' => '']];
        yield 'whitespace only' => [['omnisyn_gross_sgd' => '   ']];
        yield 'tab and newline' => [['omnisyn_gross_sgd' => "\t\n"]];
        yield 'key absent' => [[]];
    }

    /**
     * @param array<string, string> $gross
     */
    #[Test]
    #[DataProvider('blankGrossProvider')]
    public function aBlankGrossOnAGrossClaimTypeIsHeldBeforeAnyRequest(array $gross): void
    {
        $rig = new PanelRig($this);

        $answer = $this->posted($rig, ['omnisyn_claim_type' => 'ACUTE_GP'] + $gross);

        $this->assertNeedsGross($answer);
        $this->assertNothingHappened($rig);
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function grossClaimTypeProvider(): iterable
    {
        foreach (ResultPresenter::CLAIM_TYPES as $type) {
            if ($type !== 'ONCOLOGY') {
                yield $type => [$type];
            }
        }
    }

    #[Test]
    #[DataProvider('grossClaimTypeProvider')]
    public function everyClaimTypeExceptOncologyNeedsAGross(string $claimType): void
    {
        $rig = new PanelRig($this);

        $answer = $this->posted($rig, ['omnisyn_claim_type' => $claimType, 'omnisyn_gross_sgd' => '']);

        $this->assertNeedsGross($answer, $claimType);
        $this->assertNothingHappened($rig, $claimType);
    }

    #[Test]
    public function theGrossClaimTypeListIsEveryClaimTypeButOncology(): void
    {
        $types = [...self::grossClaimTypeProvider()];

        $this->assertCount(count(ResultPresenter::CLAIM_TYPES) - 1, $types);
        $this->assertArrayNotHasKey('ONCOLOGY', $types);
        $this->assertArrayHasKey('ACUTE_GP', $types);
    }

    #[Test]
    public function aBlankClaimTypeIsNotExempt(): void
    {
        $rig = new PanelRig($this);

        $answer = $this->posted($rig, ['omnisyn_claim_type' => '', 'omnisyn_gross_sgd' => '']);

        $this->assertNeedsGross($answer);
        $this->assertNothingHappened($rig);
    }

    #[Test]
    public function oncologyWithoutAGrossIsSentWithoutOne(): void
    {
        $rig = new PanelRig($this);
        $rig->rig->h->http->enqueue($rig->rig->putOk(), FakeHttpClient::json(200, $rig->rig->claim('CLEARED')));

        $answer = $this->posted($rig, ['omnisyn_claim_type' => 'ONCOLOGY', 'omnisyn_gross_sgd' => '', 'omnisyn_lines' => self::ONCOLOGY_LINES]);

        $this->assertSame('checked', $answer['state'] ?? null);
        $this->assertSame(['PUT /integration/v1/patients/' . $rig->rig->tokens->forPid(ControllerRig::PID), 'POST /integration/v1/claims/validate'], $rig->rig->sent());
        $body = $rig->rig->h->http->requests()[1]->json();
        $this->assertIsArray($body);
        $this->assertSame('ONCOLOGY', $body['claim_type'] ?? null);
        $this->assertArrayNotHasKey('gross_sgd', $body, 'the module never invents a gross');
    }

    #[Test]
    public function aBlankClaimTypeWithSchemeCdlIsSentWithoutAGross(): void
    {
        $rig = new PanelRig($this);
        $rig->rig->h->http->enqueue($rig->rig->putOk(), FakeHttpClient::json(200, $rig->rig->claim('CLEARED')));

        $answer = $this->posted($rig, [
            'omnisyn_claim_type' => '',
            'omnisyn_gross_sgd' => '',
            'omnisyn_extra' => ['scheme' => 'CDL'],
            'omnisyn_lines' => self::ONCOLOGY_LINES,
        ]);

        $this->assertSame('checked', $answer['state'] ?? null);
        $body = $rig->rig->h->http->requests()[1]->json();
        $this->assertIsArray($body);
        $this->assertSame('CDL', $body['scheme'] ?? null);
        $this->assertArrayNotHasKey('gross_sgd', $body);
    }

    #[Test]
    public function oncologyWithAWorkplaceAccidentStillNeedsAGross(): void
    {
        $rig = new PanelRig($this);

        $answer = $this->posted($rig, [
            'omnisyn_claim_type' => 'ONCOLOGY',
            'omnisyn_gross_sgd' => '',
            'omnisyn_extra' => ['accident_flag' => 'WORKPLACE'],
            'omnisyn_lines' => self::ONCOLOGY_LINES,
        ]);

        $this->assertNeedsGross($answer);
        $this->assertNothingHappened($rig);
    }

    #[Test]
    public function oncologyWithANonWorkplaceAccidentIsStillExempt(): void
    {
        $rig = new PanelRig($this);
        $rig->rig->h->http->enqueue($rig->rig->putOk(), FakeHttpClient::json(200, $rig->rig->claim('CLEARED')));

        $answer = $this->posted($rig, [
            'omnisyn_claim_type' => 'ONCOLOGY',
            'omnisyn_gross_sgd' => '',
            'omnisyn_extra' => ['accident_flag' => 'NON_WORKPLACE'],
            'omnisyn_lines' => self::ONCOLOGY_LINES,
        ]);

        $this->assertSame('checked', $answer['state'] ?? null);
        $this->assertCount(2, $rig->rig->h->http->requests());
    }

    #[Test]
    public function schemeCdmpWithAChronicityStillNeedsAGrossEvenOnOncology(): void
    {
        $rig = new PanelRig($this);

        $answer = $this->posted($rig, [
            'omnisyn_claim_type' => 'ONCOLOGY',
            'omnisyn_gross_sgd' => '',
            'omnisyn_extra' => ['scheme' => 'CDMP', 'cdmp_chronicity' => 'SINGLE'],
            'omnisyn_lines' => self::ONCOLOGY_LINES,
        ]);

        $this->assertNeedsGross($answer);
        $this->assertNothingHappened($rig);
    }

    /**
     * @return iterable<string, array{string, int|float, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function suppliedGrossProvider(): iterable
    {
        yield 'zero' => ['0', 0, '"gross_sgd":0'];
        yield 'zero with two decimals' => ['0.00', 0.0, '"gross_sgd":0.0'];
        yield 'an amount' => ['123.45', 123.45, '"gross_sgd":123.45'];
        yield 'a whole amount' => ['2200', 2200, '"gross_sgd":2200'];
    }

    #[Test]
    #[DataProvider('suppliedGrossProvider')]
    public function aSuppliedGrossIncludingZeroIsSentExactly(string $typed, int|float $expected, string $wire): void
    {
        $rig = new PanelRig($this);
        $rig->rig->h->http->enqueue($rig->rig->putOk(), FakeHttpClient::json(200, $rig->rig->claim('CLEARED')));

        $answer = $this->posted($rig, ['omnisyn_claim_type' => 'ACUTE_GP', 'omnisyn_gross_sgd' => $typed]);

        $this->assertSame('checked', $answer['state'] ?? null);
        $this->assertCount(2, $rig->rig->h->http->requests());
        $request = $rig->rig->h->http->requests()[1];
        $this->assertStringContainsString($wire, $request->body);
        $this->assertSame($expected, $request->json()['gross_sgd'] ?? 'omitted');
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function unusableGrossProvider(): iterable
    {
        yield 'letters' => ['abc'];
        yield 'negative' => ['-5'];
        yield 'exponent' => ['1e3'];
        yield 'decimal comma' => ['12,50'];
        yield 'just above the maximum' => ['100000001'];
        yield 'integer overflow' => ['999999999999999999999'];
        yield 'markup' => ['<b>5</b>'];
    }

    #[Test]
    #[DataProvider('unusableGrossProvider')]
    public function aTypedButUnusableGrossIsHeldWithTheDroppedNote(string $typed): void
    {
        $rig = new PanelRig($this);

        $answer = $this->posted($rig, ['omnisyn_claim_type' => 'ACUTE_GP', 'omnisyn_gross_sgd' => $typed]);

        $this->assertNeedsGross($answer, $typed);
        $html = $answer['html'];
        $this->assertIsString($html);
        $this->assertSame(1, substr_count($html, FeeSheetMapper::NOTE_PASSTHROUGH_DROPPED), 'the dropped-value note shows why');
        $this->assertStringNotContainsString($typed, $html, 'the typed text is not echoed');
        $this->assertNothingHappened($rig, $typed);
    }

    #[Test]
    #[DataProvider('unusableGrossProvider')]
    public function anUnusableGrossOnOncologyIsDroppedAndTheCheckStillRuns(string $typed): void
    {
        $rig = new PanelRig($this);
        $rig->rig->h->http->enqueue($rig->rig->putOk(), FakeHttpClient::json(200, $rig->rig->claim('CLEARED')));

        $answer = $this->posted($rig, ['omnisyn_claim_type' => 'ONCOLOGY', 'omnisyn_gross_sgd' => $typed, 'omnisyn_lines' => self::ONCOLOGY_LINES]);

        $this->assertSame('checked', $answer['state'] ?? null);
        $body = $rig->rig->h->http->requests()[1]->json();
        $this->assertIsArray($body);
        $this->assertArrayNotHasKey('gross_sgd', $body);
    }

    #[Test]
    public function theGuardsStillComeFirst(): void
    {
        $unconfigured = new PanelRig($this, true, false);
        $answer = $this->posted($unconfigured, ['omnisyn_claim_type' => 'ACUTE_GP', 'omnisyn_gross_sgd' => '']);
        $this->assertSame('setup', $answer['state'] ?? null);

        $denied = new PanelRig($this);
        $denied->rig->gate->mayCheck = false;
        $response = $denied->controller()->handle($denied->rig->post(self::base() + ['omnisyn_claim_type' => 'ACUTE_GP', 'omnisyn_gross_sgd' => '']));
        $this->assertSame(403, $response->getStatusCode());

        $killed = new PanelRig($this, false);
        $response = $killed->controller()->handle($killed->rig->post(self::base() + ['omnisyn_claim_type' => 'ACUTE_GP', 'omnisyn_gross_sgd' => '']));
        $this->assertSame(404, $response->getStatusCode());
    }

    /**
     * @return iterable<string, array{\Psr\Http\Message\ResponseInterface|\Throwable}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function outageProvider(): iterable
    {
        yield 'HTTP 500' => [FakeHttpClient::json(500, ['message' => 'boom'])];
        yield 'timeout' => [\OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeTransportException::timeout()];
    }

    #[Test]
    #[DataProvider('outageProvider')]
    public function anOutageWithAGrossStillFailsOpenAndQueuesOneCheckSkipped(\Psr\Http\Message\ResponseInterface|\Throwable $failure): void
    {
        $rig = new PanelRig($this);
        $rig->rig->h->http->enqueue($rig->rig->putOk(), $failure, ControllerRig::eventOk());

        $answer = $this->posted($rig, ['omnisyn_claim_type' => 'ACUTE_GP', 'omnisyn_gross_sgd' => '100']);

        $this->assertSame('skipped', $answer['state'] ?? null);
        $this->assertFalse($answer['blocks'] ?? null);
        $this->assertFalse($answer['needs_input'] ?? null, 'only needs_gross asks the clerk for input');
        $this->assertCount(1, $rig->rig->outboxRepo->rows);
        $this->assertSame(0, $rig->panels->rememberCalls);
    }

    #[Test]
    public function everyOtherStateReportsNoNeedForInput(): void
    {
        $rig = new PanelRig($this);
        $rig->rig->h->http->enqueue($rig->rig->putOk(), FakeHttpClient::json(200, $rig->rig->claim('CLEARED')));

        $answer = $this->posted($rig, ['omnisyn_claim_type' => 'ACUTE_GP', 'omnisyn_gross_sgd' => '100']);

        $this->assertSame('checked', $answer['state'] ?? null);
        $this->assertFalse($answer['needs_input'] ?? null);
    }

    #[Test]
    public function aMissingGrossAnswerFrom400IsTheClerkMessageAndNotAnOutage(): void
    {
        $rig = new PanelRig($this);
        $rig->rig->h->http->enqueue($rig->rig->putOk(), FakeHttpClient::json(400, self::MISSING_GROSS));
        $before = $rig->rig->h->store->get();

        $answer = $this->posted($rig, ['omnisyn_claim_type' => 'ACUTE_GP', 'omnisyn_gross_sgd' => '100']);

        $this->assertNeedsGross($answer);
        $html = $answer['html'];
        $this->assertIsString($html);
        $this->assertStringNotContainsString('data-omnisyn-state="checked"', $html, 'no priced result markup');
        $this->assertStringNotContainsString('omnisyn-result', $html);
        $this->assertSame([], $rig->rig->outboxRepo->rows, 'a clerk typing error is never queued');
        $this->assertSame(0, $rig->panels->rememberCalls);
        $this->assertEquals($before, $rig->rig->h->store->get(), 'the failure count did not move');
        $this->assertSame(0, $rig->rig->h->store->get()->consecutiveFailures);
        $this->assertCount(2, $rig->rig->h->http->requests(), 'one patient PUT and one validate, no retry');
    }

    #[Test]
    public function manyMissingGrossAnswersNeverOpenTheBreaker(): void
    {
        $rig = new PanelRig($this);

        for ($i = 0; $i < 12; ++$i) {
            $rig->rig->h->http->enqueue($rig->rig->putOk(), FakeHttpClient::json(400, self::MISSING_GROSS));
            $answer = $this->posted($rig, ['omnisyn_claim_type' => 'ACUTE_GP', 'omnisyn_gross_sgd' => '100']);
            $this->assertSame('needs_gross', $answer['state'] ?? null, 'round ' . $i);
        }

        $this->assertSame(0, $rig->rig->h->store->get()->consecutiveFailures);
        $this->assertSame([], $rig->rig->outboxRepo->rows);
    }

    /**
     * @return iterable<string, array{\Psr\Http\Message\ResponseInterface}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function otherBadRequestProvider(): iterable
    {
        yield 'another missing field' => [FakeHttpClient::json(400, ['error' => 'service_date is required', 'code' => 'VALIDATION', 'missing' => ['service_date']])];
        yield 'no code' => [FakeHttpClient::json(400, ['error' => 'bad', 'missing' => ['gross_sgd']])];
        yield 'another code' => [FakeHttpClient::json(400, ['error' => 'bad', 'code' => 'BAD_JSON', 'missing' => ['gross_sgd']])];
        yield 'missing is not a list' => [FakeHttpClient::json(400, ['error' => 'bad', 'code' => 'VALIDATION', 'missing' => 'gross_sgd'])];
        yield 'empty missing list' => [FakeHttpClient::json(400, ['error' => 'bad', 'code' => 'VALIDATION', 'missing' => []])];
        yield 'plain text' => [FakeHttpClient::json(400, 'gross_sgd is required')];
        yield 'html' => [FakeHttpClient::json(400, '<html>Bad Request</html>')];
        yield 'json list root' => [FakeHttpClient::json(400, '[]')];
    }

    #[Test]
    #[DataProvider('otherBadRequestProvider')]
    public function anyOther400KeepsTodaysHandling(\Psr\Http\Message\ResponseInterface $reply): void
    {
        $rig = new PanelRig($this);
        $rig->rig->h->http->enqueue($rig->rig->putOk(), $reply, ControllerRig::eventOk());

        $answer = $this->posted($rig, ['omnisyn_claim_type' => 'ACUTE_GP', 'omnisyn_gross_sgd' => '100']);

        $this->assertSame('skipped', $answer['state'] ?? null);
        $this->assertFalse($answer['blocks'] ?? null);
        $html = $answer['html'];
        $this->assertIsString($html);
        $this->assertStringContainsString('Contract fault', $html);
        $this->assertStringNotContainsString(self::MESSAGE, $html);
        $this->assertCount(1, $rig->rig->outboxRepo->rows, 'the event is queued');
        $this->assertSame('SCHEMA_MISMATCH', $rig->rig->outboxRepo->events()[0]->reason->value);
    }

    #[Test]
    public function serverTextIsNeverEchoedIntoTheMessage(): void
    {
        $rig = new PanelRig($this);
        $evil = '<script>alert(1)</script>';
        $rig->rig->h->http->enqueue($rig->rig->putOk(), FakeHttpClient::json(400, ['error' => $evil, 'code' => 'VALIDATION', 'missing' => ['gross_sgd']]));

        $answer = $this->posted($rig, ['omnisyn_claim_type' => 'ACUTE_GP', 'omnisyn_gross_sgd' => '100']);

        $this->assertNeedsGross($answer);
        $html = $answer['html'];
        $this->assertIsString($html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('alert(1)', $html);
        $this->assertStringNotContainsString('gross_sgd is required', $html);
    }

    #[Test]
    public function aSavedSheetWithoutAUsableFeeHasAnEditableGrossAndTheMessageApplies(): void
    {
        $rig = new PanelRig($this);
        $rig->saveLine(null);

        $init = ControllerRig::decode($rig->controller()->handle($rig->rig->post(['action' => 'init'])));
        $html = $init['html'] ?? null;
        $this->assertIsString($html);
        $this->assertSame(1, preg_match('/<input[^>]*id="omnisyn-gross"[^>]*>/', $html, $m), 'the gross input renders once');
        $this->assertStringNotContainsString('readonly', $m[0]);

        $answer = $this->posted($rig, ['omnisyn_claim_type' => 'ACUTE_GP', 'omnisyn_gross_sgd' => '']);
        $this->assertNeedsGross($answer);
        $this->assertNothingHappened($rig);
    }

    #[Test]
    public function aSavedSheetWithAFeeLocksTheGrossAndTheCheckSendsIt(): void
    {
        $rig = new PanelRig($this);
        $rig->saveLine('100.10')->saveLine('200.20', '2B');

        $init = ControllerRig::decode($rig->controller()->handle($rig->rig->post(['action' => 'init'])));
        $html = $init['html'] ?? null;
        $this->assertIsString($html);
        $this->assertSame(1, preg_match('/<input[^>]*id="omnisyn-gross"[^>]*>/', $html, $m));
        $this->assertStringContainsString('readonly', $m[0]);
        $this->assertStringContainsString('value="300.30"', $m[0]);

        $rig->rig->h->http->enqueue($rig->rig->putOk(), FakeHttpClient::json(200, $rig->rig->claim('CLEARED')));
        $answer = $this->posted($rig, ['omnisyn_claim_type' => 'ACUTE_GP', 'omnisyn_gross_sgd' => '300.30']);

        $this->assertSame('checked', $answer['state'] ?? null);
        $this->assertSame(300.3, $rig->rig->h->http->requests()[1]->json()['gross_sgd'] ?? null);
    }

    #[Test]
    public function theToolbarCarriesTheMessageAndTheExemptionsFromTheServer(): void
    {
        $rig = new PanelRig($this);

        $init = ControllerRig::decode($rig->controller()->handle($rig->rig->post(['action' => 'init'])));
        $html = $init['html'] ?? null;
        $this->assertIsString($html);

        $this->assertSame(1, preg_match('/data-msg-need-gross="([^"]*)"/', $html, $message));
        $this->assertSame(self::MESSAGE, $message[1]);
        $this->assertSame(1, preg_match('/data-gross-exempt-claim-types="([^"]*)"/', $html, $types));
        $this->assertSame('ONCOLOGY', $types[1]);
        $this->assertSame(1, preg_match('/data-gross-exempt-scheme="([^"]*)"/', $html, $scheme));
        $this->assertSame('CDL', $scheme[1]);
    }

    #[Test]
    public function aWorkInjuryClaimWithSchemeCdlAndAWorkplaceAccidentIsSentWithoutAGross(): void
    {
        $rig = new PanelRig($this);
        $rig->rig->h->http->enqueue($rig->rig->putOk(), FakeHttpClient::json(200, $rig->rig->claim('CLEARED')));

        $answer = $this->posted($rig, [
            'omnisyn_claim_type' => 'WORK_INJURY',
            'omnisyn_gross_sgd' => '',
            'omnisyn_extra' => ['scheme' => 'CDL', 'accident_flag' => 'WORKPLACE'],
            'omnisyn_lines' => self::ONCOLOGY_LINES,
        ]);

        $this->assertSame('checked', $answer['state'] ?? null);
        $this->assertCount(2, $rig->rig->h->http->requests(), 'no hold: the patient PUT and the validate went out');
        $body = $rig->rig->h->http->requests()[1]->json();
        $this->assertIsArray($body);
        $this->assertSame('WORK_INJURY', $body['claim_type'] ?? null);
        $this->assertSame('CDL', $body['scheme'] ?? null);
        $this->assertSame('WORKPLACE', $body['accident_flag'] ?? null);
        $this->assertArrayNotHasKey('gross_sgd', $body);
    }

    /**
     * @return iterable<string, array{string, array<string, string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function workplaceClaimsStillNeedingAGrossProvider(): iterable
    {
        yield 'work injury without CDL' => ['WORK_INJURY', ['accident_flag' => 'WORKPLACE']];
        yield 'acute gp' => ['ACUTE_GP', ['accident_flag' => 'WORKPLACE']];
        yield 'acute gp with CDL' => ['ACUTE_GP', ['scheme' => 'CDL', 'accident_flag' => 'WORKPLACE']];
        yield 'day surgery with CDL' => ['DAY_SURGERY', ['scheme' => 'CDL', 'accident_flag' => 'WORKPLACE']];
        yield 'oncology with CDL' => ['ONCOLOGY', ['scheme' => 'CDL', 'accident_flag' => 'WORKPLACE']];
        yield 'blank claim type with CDL' => ['', ['scheme' => 'CDL', 'accident_flag' => 'WORKPLACE']];
    }

    /**
     * @param array<string, string> $extra
     */
    #[Test]
    #[DataProvider('workplaceClaimsStillNeedingAGrossProvider')]
    public function everyOtherWorkplaceAccidentClaimIsHeldWithoutAGross(string $claimType, array $extra): void
    {
        $rig = new PanelRig($this);

        $answer = $this->posted($rig, [
            'omnisyn_claim_type' => $claimType,
            'omnisyn_gross_sgd' => '',
            'omnisyn_extra' => $extra,
            'omnisyn_lines' => self::ONCOLOGY_LINES,
        ]);

        $this->assertNeedsGross($answer, $claimType);
        $this->assertNothingHappened($rig, $claimType);
    }

    #[Test]
    public function aNeedsInputForAnotherFieldIsNotShownAsTheGrossMessage(): void
    {
        $presenter = new \OpenEMR\Modules\OmniSyn\Web\ResultPresenter(TwigFactory::create());

        $other = $presenter->present(new NeedsInput('service_date'))->toArray();
        $gross = $presenter->present(new NeedsInput('gross_sgd'))->toArray();

        $this->assertSame('needs_gross', $gross['state'], 'control: the gross field gives the gross message');
        $this->assertStringContainsString(self::MESSAGE, (string) $gross['html']);
        $this->assertNotSame('needs_gross', $other['state']);
        $this->assertStringNotContainsString(self::MESSAGE, (string) $other['html']);
        $this->assertFalse($other['blocks'], 'only BLOCKED blocks');
        $this->assertNotSame('checked', $other['state'], 'never a priced result');
    }
}
