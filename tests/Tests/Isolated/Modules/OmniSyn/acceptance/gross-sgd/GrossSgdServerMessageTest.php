<?php

/**
 * Plan omnisyn-send-gross-sgd, criteria 10 to 13: a 400 from OmniSyn shows OmniSyn's own message (escaped, cleaned,
 * shortened) under the contract-fault line, only for 400, and the message goes nowhere else.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance\GrossSgd;

require_once dirname(__DIR__, 2) . '/Support/autoload.php';

use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ControllerRig;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeHttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class GrossSgdServerMessageTest extends TestCase
{
    private const CLASS_NAME = 'omnisyn-server-message';
    private const MESSAGE = 'invalid body: gross_sgd: Required';
    /** Upper bound on any sensible cap; the exact cap is the engineer's class constant. */
    private const CAP_CEILING = 1000;

    /**
     * @return array{state: mixed, blocks: mixed, html: string, rig: ControllerRig}
     */
    private function post400(int $status, string $body): array
    {
        $rig = new ControllerRig($this);
        $rig->h->http->enqueue($rig->putOk(), FakeHttpClient::json($status, $body));
        $rig->h->http->setDefault(ControllerRig::eventOk());
        $response = ControllerRig::decode($rig->check()->handle($rig->post([
            'source' => 'post',
            'omnisyn_claim_type' => 'COB',
            'omnisyn_gross_sgd' => '10.00',
            'bill' => [['code_type' => 'CPT4', 'code' => '99213', 'price' => '10.00', 'units' => '1']],
        ])));
        $html = $response['html'] ?? null;
        $this->assertIsString($html);
        return ['state' => $response['state'] ?? null, 'blocks' => $response['blocks'] ?? null, 'html' => $html, 'rig' => $rig];
    }

    /**
     * The inner HTML of the first element carrying the server message class, or null.
     */
    private static function messageElement(string $html): ?string
    {
        if (preg_match('/<([a-z0-9]+)\b[^>]*class="[^"]*' . self::CLASS_NAME . '[^"]*"[^>]*>(.*?)<\/\1>/s', $html, $m) !== 1) {
            return null;
        }
        return $m[2];
    }

    #[Test]
    public function aValidationErrorShowsOmniSynsMessageInItsOwnElementUnderTheContractFaultLine(): void
    {
        $result = $this->post400(400, '{"error":"' . self::MESSAGE . '","code":"VALIDATION"}');

        $this->assertSame('skipped', $result['state']);
        $this->assertFalse($result['blocks']);
        $element = self::messageElement($result['html']);
        $this->assertNotNull($element, 'the omnisyn-server-message element is rendered');
        $this->assertSame(self::MESSAGE, trim($element));
        $this->assertStringContainsString('omnisyn-contract-fault', $result['html']);
        $this->assertStringContainsString('Contract fault, contact an administrator', $result['html']);
        $this->assertStringContainsString('OmniSyn: not checked', $result['html']);
    }

    #[Test]
    public function aValidationErrorWithAMessageShowsTheCorrectionHintAndThatBillingCanContinue(): void
    {
        $result = $this->post400(400, '{"error":"' . self::MESSAGE . '","code":"VALIDATION"}');
        $html = $result['html'];

        $this->assertSame(1, substr_count($html, 'omnisyn-skip-note'), 'exactly one skip-note element');
        $this->assertSame(1, preg_match('/<div class="omnisyn-skip-note small">(.*?)<\/div>/s', $html, $note));
        $this->assertSame('Correct the entry and check again. Billing can continue.', trim($note[1]));
        $this->assertStringNotContainsString('The check will be recorded when OmniSyn is reachable', $note[1]);
        $this->assertLessThan(strpos($html, 'omnisyn-skip-note'), strpos($html, self::CLASS_NAME), 'the message comes before the note');
    }

    #[Test]
    public function withoutAServerMessageTheBadgeShowsOnlyTheBillingCanContinueNote(): void
    {
        $result = $this->post400(400, '');
        $html = $result['html'];

        $this->assertSame(1, substr_count($html, 'omnisyn-skip-note'), 'exactly one skip-note element');
        $this->assertSame(1, preg_match('/<div class="omnisyn-skip-note small">(.*?)<\/div>/s', $html, $note));
        $this->assertSame('Billing can continue. The check will be recorded when OmniSyn is reachable.', trim($note[1]));
        $this->assertStringNotContainsString('Correct the entry', $html);
    }

    #[Test]
    public function anotherValidationErrorQueuesTheSkippedEventAndNeverResendsTheValidateRequest(): void
    {
        $result = $this->post400(400, '{"error":"' . self::MESSAGE . '","code":"VALIDATION"}');
        $rig = $result['rig'];

        $this->assertCount(1, $rig->outboxRepo->rows, 'the skipped event is queued');
        $this->assertCount(1, $rig->outboxRepo->events());
        $paths = array_map(static fn ($r): string => $r->method . ' ' . $r->path, $rig->h->http->requests());
        $this->assertCount(1, array_filter($paths, static fn (string $p): bool => str_contains($p, '/validate')), 'validate sent once: ' . implode(', ', $paths));
        $this->assertCount(1, array_filter($paths, static fn (string $p): bool => $p === 'POST /integration/v1/events'), 'the event is delivered: ' . implode(', ', $paths));
        $this->assertCount(3, $paths, implode(', ', $paths));
    }

    #[Test]
    public function theOutboxOnlyDeliversTheEventNeverTheValidateRequest(): void
    {
        $rig = new ControllerRig($this);
        $rig->h->http->enqueue($rig->putOk(), FakeHttpClient::json(400, '{"error":"bad","code":"VALIDATION"}'));
        $rig->h->http->setDefault(FakeHttpClient::json(503, '{"error":"down"}'));
        $rig->check()->handle($rig->post([
            'source' => 'post',
            'omnisyn_claim_type' => 'COB',
            'omnisyn_gross_sgd' => '10.00',
            'bill' => [['code_type' => 'CPT4', 'code' => '99213', 'price' => '10.00', 'units' => '1']],
        ]));
        $this->assertCount(1, $rig->outboxRepo->rows);
        $before = count($rig->h->http->requests());

        $rig->h->clock->advance(86400);
        $rig->runner->run();

        $later = array_slice($rig->h->http->requests(), $before);
        $this->assertNotSame([], $later, 'the retry did send the event');
        foreach ($later as $request) {
            $this->assertSame('/integration/v1/events', $request->path);
            $this->assertSame('CHECK_SKIPPED', $request->json()['kind'] ?? null);
        }
    }

    #[Test]
    public function aMissingGrossAnswerQueuesNothingAndSendsNoEvent(): void
    {
        $rig = new ControllerRig($this);
        $rig->h->http->enqueue($rig->putOk(), FakeHttpClient::json(400, '{"error":"gross_sgd is required","code":"VALIDATION","missing":["gross_sgd"]}'));
        $rig->h->http->setDefault(ControllerRig::eventOk());
        $rig->check()->handle($rig->post([
            'source' => 'post',
            'omnisyn_claim_type' => 'COB',
            'omnisyn_gross_sgd' => '10.00',
            'bill' => [['code_type' => 'CPT4', 'code' => '99213', 'price' => '10.00', 'units' => '1']],
        ]));

        $this->assertSame([], $rig->outboxRepo->rows);
        foreach ($rig->h->http->requests() as $request) {
            $this->assertNotSame('/integration/v1/events', $request->path);
        }
    }

    #[Test]
    public function aMessageNamingAnotherFieldShowsTheMessageAndTheNeutralHintWithoutMentioningGross(): void
    {
        $message = 'invalid body: claim_type: Invalid enum value';
        $result = $this->post400(400, '{"error":"' . $message . '","code":"VALIDATION"}');

        $this->assertSame($message, trim((string) self::messageElement($result['html'])));
        $this->assertStringContainsString('Correct the entry and check again', $result['html']);
        $this->assertStringNotContainsString('Gross', $result['html']);
        $this->assertStringNotContainsString('gross', $result['html']);
    }

    #[Test]
    public function otherSkippedReasonsKeepTheRecordedLaterSentence(): void
    {
        $result = $this->post400(500, '{"error":"boom","code":"INTERNAL"}');

        $this->assertSame('skipped', $result['state']);
        $this->assertStringContainsString('The check will be recorded when OmniSyn is reachable', $result['html']);
        $this->assertStringNotContainsString('Correct the entry and check again', $result['html']);
    }

    #[Test]
    public function aValidationErrorWithAMissingListForAnotherFieldShowsTheMessage(): void
    {
        $message = 'claim_type is required';
        $result = $this->post400(400, '{"error":"' . $message . '","code":"VALIDATION","missing":["claim_type"]}');

        $this->assertSame('skipped', $result['state']);
        $this->assertSame($message, trim((string) self::messageElement($result['html'])));
    }

    #[Test]
    public function aMissingGrossAnswerIsTheNeedsGrossPathAndShowsNoServerMessage(): void
    {
        $result = $this->post400(400, '{"error":"gross_sgd is required for this claim type","code":"VALIDATION","missing":["gross_sgd"]}');

        $this->assertSame('needs_gross', $result['state']);
        $this->assertNull(self::messageElement($result['html']));
        $this->assertStringNotContainsString(self::CLASS_NAME, $result['html']);
    }

    #[Test]
    public function theMessageIsEscapedSoNoScriptTagReachesThePage(): void
    {
        $result = $this->post400(400, '{"error":"bad <script>alert(1)</script> value","code":"VALIDATION"}');

        $this->assertStringNotContainsString('<script', $result['html']);
        $this->assertStringNotContainsString('</script', $result['html']);
        $element = self::messageElement($result['html']);
        $this->assertNotNull($element);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $element);
    }

    #[Test]
    public function aLongMessageIsCutToTheCap(): void
    {
        $long = str_repeat('a', 5000);
        $result = $this->post400(400, '{"error":"' . $long . '","code":"VALIDATION"}');

        $element = trim((string) self::messageElement($result['html']));
        $this->assertNotSame('', $element);
        $this->assertLessThan(5000, strlen($element));
        $this->assertLessThanOrEqual(self::CAP_CEILING, strlen($element), 'the cap is far below the posted length');
        $this->assertStringStartsWith('aaaa', $element);
        $this->assertStringNotContainsString($long, $result['html']);
    }

    #[Test]
    public function controlCharactersAndNewlinesAreRemoved(): void
    {
        $json = json_encode(['error' => "line1\nline2\r\nline3\x07\x1b[31mred\ttab\x00end\x7f", 'code' => 'VALIDATION'], JSON_THROW_ON_ERROR);
        $result = $this->post400(400, $json);

        $element = (string) self::messageElement($result['html']);
        $this->assertSame(0, preg_match('/[\x00-\x1f\x7f]/', $element), 'no control character inside the element');
        $this->assertSame(1, preg_match('/line1 ?line2 ?line3/', $element), 'newlines do not survive: ' . $element);
        $this->assertStringContainsString('red', $element);
        $this->assertStringContainsString('end', $element);
        $this->assertStringNotContainsString("\x1b", $result['html']);
        $this->assertStringNotContainsString("\x07", $result['html']);
    }

    #[Test]
    public function runsOfBlanksAreCollapsed(): void
    {
        $result = $this->post400(400, '{"error":"too     many      blanks","code":"VALIDATION"}');

        $this->assertSame('too many blanks', trim((string) self::messageElement($result['html'])));
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function noUsableMessageProvider(): iterable
    {
        yield 'not json' => ['oops <html>not json</html>'];
        yield 'empty body' => [''];
        yield 'a json list' => ['["gross_sgd"]'];
        yield 'no error key' => ['{"code":"VALIDATION","missing":["claim_type"]}'];
        yield 'a number as error' => ['{"error":123,"code":"VALIDATION"}'];
        yield 'a list as error' => ['{"error":["gross_sgd"],"code":"VALIDATION"}'];
        yield 'an object as error' => ['{"error":{"message":"gross_sgd"},"code":"VALIDATION"}'];
        yield 'an empty error' => ['{"error":"","code":"VALIDATION"}'];
        yield 'a blank error' => ['{"error":"  \n\t ","code":"VALIDATION"}'];
        yield 'only no-break spaces' => ['{"error":"\u00a0\u00a0\u00a0","code":"VALIDATION"}'];
        yield 'only zero-width spaces' => ['{"error":"\u200b\u200b","code":"VALIDATION"}'];
        yield 'only right-to-left overrides' => ['{"error":"\u202e\u202e","code":"VALIDATION"}'];
        yield 'null error' => ['{"error":null,"code":"VALIDATION"}'];
    }

    #[Test]
    #[DataProvider('noUsableMessageProvider')]
    public function aBodyWithoutAUsableErrorStringLooksExactlyLikeToday(string $body): void
    {
        $result = $this->post400(400, $body);
        $reference = $this->post400(400, '');

        $this->assertSame('skipped', $result['state']);
        $this->assertNull(self::messageElement($result['html']));
        $this->assertStringNotContainsString(self::CLASS_NAME, $result['html']);
        $this->assertStringContainsString('omnisyn-contract-fault', $result['html']);
        $this->assertSame($reference['html'], $result['html']);
    }

    /**
     * @return iterable<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function invisibleCharacterProvider(): iterable
    {
        yield 'right-to-left override' => ["bad \u{202e}evil\u{202c} value", 'bad evil value'];
        yield 'zero-width space becomes a blank (the cleaner replaces, it does not delete)' => ["gross\u{200b}_sgd missing", 'gross _sgd missing'];
        yield 'no-break space as separator' => ["too\u{00a0}\u{00a0}many", 'too many'];
        yield 'no-break space around the text' => ["\u{00a0}\u{00a0}trimmed\u{00a0}", 'trimmed'];
    }

    #[Test]
    #[DataProvider('invisibleCharacterProvider')]
    public function invisibleAndDirectionalCharactersAreRemovedFromTheMessage(string $sent, string $expected): void
    {
        $json = json_encode(['error' => $sent, 'code' => 'VALIDATION'], JSON_THROW_ON_ERROR);
        $result = $this->post400(400, $json);

        $element = trim((string) self::messageElement($result['html']));
        $this->assertSame($expected, $element);
        $this->assertSame(0, preg_match('/[\x{200b}\x{202e}\x{202c}\x{00a0}]/u', $result['html']), 'no invisible character in the page');
    }

    /**
     * @return iterable<string, array{int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function otherStatusProvider(): iterable
    {
        foreach ([401, 403, 404, 422, 429, 500, 502, 503] as $status) {
            yield 'status ' . $status => [$status];
        }
    }

    #[Test]
    #[DataProvider('otherStatusProvider')]
    public function onlyA400ShowsTheServerMessage(int $status): void
    {
        $rig = new ControllerRig($this);
        $rig->h->http->enqueue($rig->putOk());
        $rig->h->http->setDefault(FakeHttpClient::json($status, '{"error":"SERVER-TEXT-' . $status . '","code":"VALIDATION"}'));
        $response = ControllerRig::decode($rig->check()->handle($rig->post([
            'source' => 'post',
            'omnisyn_claim_type' => 'COB',
            'omnisyn_gross_sgd' => '10.00',
            'bill' => [['code_type' => 'CPT4', 'code' => '99213', 'price' => '10.00', 'units' => '1']],
        ])));
        $html = $response['html'] ?? null;
        $this->assertIsString($html);

        $this->assertNull(self::messageElement($html));
        $this->assertStringNotContainsString(self::CLASS_NAME, $html);
        $this->assertStringNotContainsString('SERVER-TEXT-' . $status, $html);
    }

    #[Test]
    public function theMessageIsNotLoggedStoredOrSentAnywhereElse(): void
    {
        $sentinel = 'SENTINEL-gross_sgd-9f3a1c';
        $result = $this->post400(400, '{"error":"' . $sentinel . '","code":"VALIDATION"}');
        $rig = $result['rig'];

        $this->assertStringContainsString($sentinel, $result['html'], 'it is shown to the clerk');
        $this->assertStringNotContainsString($sentinel, $rig->h->logger->dump(), 'never logged');
        $this->assertStringNotContainsString($sentinel, print_r($rig->outboxRepo->events(), true), 'never in the outbox event');
        $this->assertStringNotContainsString($sentinel, print_r($rig->outboxRepo->rows, true), 'never in the outbox rows');
        foreach ($rig->h->http->requests() as $request) {
            $this->assertStringNotContainsString($sentinel, $request->body, 'never in a later request body: ' . $request->path);
            $this->assertStringNotContainsString($sentinel, implode("\n", $request->headers), 'never in a request header: ' . $request->path);
            $this->assertStringNotContainsString($sentinel, $request->path . $request->query);
        }
    }
}
