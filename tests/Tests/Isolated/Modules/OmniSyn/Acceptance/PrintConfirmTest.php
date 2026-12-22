<?php

/**
 * Plan omnisyn-print-unsaved-confirm, criteria 1 to 7 and 9: the print endpoint withholds the document (no audit
 * event, no patient data) when the caller sends require_items=1 and the saved fee sheet lines would not be listed,
 * answers as before otherwise, never skips a guard; the print button carries the confirm text.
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
final class PrintConfirmTest extends TestCase
{
    private const TOTAL = 3500;

    /**
     * The saved lines of the case: none, a sum that differs, or a line without a fee.
     *
     * @return iterable<string, array{list<array{string, string, ?string}>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function totalOnlyProvider(): iterable
    {
        yield 'no saved lines' => [[]];
        yield 'sum 3400 vs 3500' => [[['1A', 'One', '2000.00'], ['2B', 'Two', '800.00'], ['3C', 'Three', '600.00']]];
        yield 'one cent short' => [[['1A', 'One', '3499.99']]];
        yield 'null fee' => [[['1A', 'One', '3500.00'], ['2B', 'Two', null]]];
    }

    /**
     * @param list<array{string, string, ?string}> $lines
     */
    private function rigWith(array $lines): PrintRig
    {
        $print = new PrintRig($this);
        foreach ($lines as [$code, $text, $fee]) {
            $print->saved($code, $text, $fee);
        }
        return $print;
    }

    /**
     * @param array<string, string> $fields
     */
    private function post(PrintRig $print, array $fields): \Symfony\Component\HttpFoundation\JsonResponse
    {
        return $print->print('CLEARED', ['settlement' => PrintRig::settlement(self::TOTAL, 0, corp: self::TOTAL)], $fields);
    }

    private function noteText(PrintRig $print): string
    {
        return trim($print->rig->twig->render('omnisyn/print_note.html.twig'));
    }

    // ---- criterion 1

    #[Test]
    public function matchingLinesWithRequireItemsPrintAndAuditOnce(): void
    {
        $print = $this->rigWith([['1A', 'Matching line', '3500.00']]);
        $response = $this->post($print, ['require_items' => '1']);
        $body = $print->body($response);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNotSame('', $print->html($response));
        $this->assertTrue($body['items_listed']);
        $this->assertSame('', $body['note']);
        $this->assertArrayNotHasKey('withheld', $body);
        $this->assertSame([['actor' => 'clinic_user', 'pid' => ControllerRig::PID, 'claimRef' => ControllerRig::CLAIM_REF]], $print->auditor->events);
    }

    // ---- criteria 2 and 3, 7

    /**
     * @param list<array{string, string, ?string}> $lines
     */
    #[Test]
    #[DataProvider('totalOnlyProvider')]
    public function totalOnlyDataWithRequireItemsIsWithheldWithoutAuditOrPatientData(array $lines): void
    {
        $print = $this->rigWith($lines);
        $response = $this->post($print, ['require_items' => '1']);
        $body = $print->body($response);
        $content = (string) $response->getContent();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertArrayHasKey('withheld', $body);
        $this->assertTrue($body['withheld']);
        $this->assertFalse($body['items_listed']);
        $this->assertSame($this->noteText($print), $body['note']);
        $this->assertNotSame('', $body['note']);
        $this->assertArrayNotHasKey('html', $body);
        $this->assertSame([], $print->auditor->events, 'a withheld print is not audited as a print');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        foreach ([PrintRig::NAME, 'Raffles', 'Tan', 'Siew'] as $leak) {
            $this->assertStringNotContainsString($leak, $content, $leak);
        }
        foreach ($lines as [$code, $text]) {
            $this->assertStringNotContainsString($text, $content);
            $this->assertStringNotContainsString('"' . $code . '"', $content);
        }
    }

    #[Test]
    public function theWithheldBodyHasExactlyTheThreeKeys(): void
    {
        $print = $this->rigWith([]);
        $body = $print->body($this->post($print, ['require_items' => '1']));
        $keys = array_keys($body);
        sort($keys);

        $this->assertSame(['items_listed', 'note', 'withheld'], $keys);
    }

    // ---- criteria 4 and 5

    /**
     * @return iterable<string, array{array<string, string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function notExactlyOneProvider(): iterable
    {
        yield 'absent' => [[]];
        yield '0' => [['require_items' => '0']];
        yield 'empty' => [['require_items' => '']];
        yield 'true' => [['require_items' => 'true']];
        yield 'yes' => [['require_items' => 'yes']];
        yield '11' => [['require_items' => '11']];
        yield 'padded' => [['require_items' => ' 1']];
    }

    /**
     * @param array<string, string> $fields
     */
    #[Test]
    #[DataProvider('notExactlyOneProvider')]
    public function withoutTheExactValueOneTotalOnlyDataPrintsAsToday(array $fields): void
    {
        $print = $this->rigWith([['1A', 'One', '3000.00']]);
        $response = $this->post($print, $fields);
        $body = $print->body($response);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('3500', $print->html($response));
        $this->assertFalse($body['items_listed']);
        $this->assertSame($this->noteText($print), $body['note']);
        $this->assertNotSame('', $body['note']);
        $this->assertArrayNotHasKey('withheld', $body);
        $this->assertCount(1, $print->auditor->events);
    }

    // ---- criterion 6

    /**
     * @return iterable<string, array{string, int, string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function guardProvider(): iterable
    {
        yield 'bad csrf' => ['csrf', 403, 'denied', 'forbidden'];
        yield 'get request' => ['get', 403, 'denied', 'forbidden'];
        yield 'no encounter' => ['no-encounter', 403, 'no-encounter', 'invalid'];
        yield 'foreign claim' => ['foreign', 403, 'foreign-claim', 'invalid'];
        yield 'blocked claim' => ['blocked', 409, 'not-printable', 'invalid'];
    }

    #[Test]
    #[DataProvider('guardProvider')]
    public function requireItemsNeverBypassesAGuardAndTheRefusalIsTheSameAsWithoutIt(string $case, int $status, string $reason, string $state): void
    {
        $answers = [];
        foreach ([['require_items' => '1'], []] as $extra) {
            $print = $this->rigWith([]);
            $rig = $print->rig;
            $fields = ['action' => 'print', 'claim_ref' => ControllerRig::CLAIM_REF] + $extra;
            $settlement = ['settlement' => PrintRig::settlement(self::TOTAL, 0, corp: self::TOTAL)];
            $csrf = true;
            switch ($case) {
                case 'csrf':
                    $csrf = false;
                    break;
                case 'get':
                    break;
                case 'no-encounter':
                    $rig->gate->encounter = 0;
                    break;
                case 'foreign':
                    $rig->h->http->enqueue(FakeHttpClient::json(200, Fixtures::claim('CLEARED', $settlement)));
                    break;
                case 'blocked':
                    $rig->h->http->enqueue(FakeHttpClient::json(200, $rig->claim('BLOCKED', $settlement)));
                    break;
                default:
                    throw new \UnexpectedValueException($case);
            }
            $request = $case === 'get' ? $rig->get($fields) : $rig->post($fields, $csrf);
            $response = $print->controller()->handle($request);

            $this->assertSame($status, $response->getStatusCode(), $case);
            $this->assertSame(['state' => $state], ControllerRig::decode($response), $case);
            $this->assertSame([], $print->auditor->events, $case);
            $this->assertSame([['actor' => 'clinic_user', 'pid' => ControllerRig::PID, 'reason' => $reason]], $print->refusals->events, $case);
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            $answers[] = $response->getContent();
        }
        $this->assertSame($answers[1], $answers[0], 'the same body with and without require_items');
    }

    // ---- criterion 9

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function printableStatusProvider(): iterable
    {
        yield 'REFERRED' => ['REFERRED'];
        yield 'ADVISORY' => ['ADVISORY'];
        yield 'CLEARED' => ['CLEARED'];
        yield 'STATUTORY_OVERRIDE' => ['STATUTORY_OVERRIDE'];
    }

    #[Test]
    #[DataProvider('printableStatusProvider')]
    public function thePrintButtonCarriesTheEscapedConfirmText(string $status): void
    {
        $html = PresenterRig::claim($this, $status, ['claim_ref' => 'CLM-CONF-1'])['html'];
        $xp = PanelDom::xpath($html);
        $buttons = PanelDom::find($xp, '//button[' . PanelDom::cls('omnisyn-print-estimate') . ']');

        $this->assertCount(1, $buttons, $status);
        $confirm = $buttons[0]->getAttribute('data-omnisyn-print-confirm');
        $this->assertNotSame('', $confirm);
        $this->assertStringContainsString('not saved', $confirm);
        $this->assertStringContainsString('Print anyway', $confirm);
        $this->assertSame('The estimate could not be printed.', $buttons[0]->getAttribute('data-omnisyn-print-error'));
        $this->assertSame('CLM-CONF-1', $buttons[0]->getAttribute('data-claim-ref'));
        $this->assertSame(1, preg_match('/data-omnisyn-print-confirm="([^"]*)"/', $html, $m), 'the attribute value is quoted and holds no raw double quote');
        $this->assertStringNotContainsString('<', $m[1]);
        $this->assertStringNotContainsString('>', $m[1]);
    }

    #[Test]
    public function theStatusesWithoutAPrintButtonCarryNoConfirmText(): void
    {
        $html = PresenterRig::claim($this, 'BLOCKED', [])['html'];

        $this->assertStringNotContainsString('data-omnisyn-print-confirm', $html);
    }
}
