<?php

/**
 * Plan omnisyn-print-token, criteria 1 to 6, 8, 9 and 11: the patient token is printed once, in one defined element,
 * with and without the name, in the exact form OmniSyn knows it; an empty token refuses the printout; no log or audit
 * record holds the token together with the name. Rendered by the real PrintController and Twig.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\AcceptancePrintToken;

require_once dirname(__DIR__, 2) . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Mapping\PatientTokenFactory;
use OpenEMR\Modules\OmniSyn\Web\PrintController;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ControllerRig;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeHttpClient;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\PanelDom;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\PrintRig;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Wire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class PrintTokenControllerTest extends TestCase
{
    private const NAME = 'Tan Siew Lan';
    private const OVERRIDE = 'SYN-DEMO-01';

    /**
     * @return array<string, int|float|null>
     */
    private static function settlement(): array
    {
        return PrintRig::settlement(3500, 0, 2000, 1120, 361, 19);
    }

    /**
     * Prints with the given name permission and token override (none: the default hashed token).
     *
     * @param array<string, string> $fields
     * @return array{PrintRig, string, string} the rig, the html and the token the factory gives for the patient
     */
    private function printed(bool $mayReadName, ?string $override = null, array $fields = []): array
    {
        $print = new PrintRig($this, mayReadName: $mayReadName);
        $tokens = $override === null ? $print->rig->tokens : new PatientTokenFactory(Wire::FAKE_SALT, 'default', [ControllerRig::PID => $override]);
        $rig = $print->rig;
        $rig->h->http->enqueue(FakeHttpClient::json(200, $rig->claim('CLEARED', ['settlement' => self::settlement(), 'claim_ref' => 'CLM-EST-42'])));
        $response = $this->controller($print, $tokens)->handle($rig->post(['action' => 'print', 'claim_ref' => ControllerRig::CLAIM_REF] + $fields));
        self::assertSame(200, $response->getStatusCode());
        return [$print, $print->html($response), $tokens->forPid(ControllerRig::PID)];
    }

    /**
     * The print controller of the rig with another token source (the rig's own factory cannot be replaced).
     */
    private function controller(PrintRig $print, PatientTokenFactory $tokens): PrintController
    {
        $rig = $print->rig;
        return new PrintController(
            $rig->guard,
            $rig->gate,
            $rig->actingUsers,
            $rig->encounters,
            $rig->refs,
            $rig->client,
            $tokens,
            $print->names,
            $print->facilities,
            $print->billing,
            $print->auditor,
            $rig->twig,
            $rig->h->clock,
            '/css/omnisyn-print.css',
            $print->nameAccess,
            $print->refusals,
        );
    }

    /**
     * @return iterable<string, array{bool, ?string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function permissionAndTokenProvider(): iterable
    {
        yield 'name shown, hashed token' => [true, null];
        yield 'name hidden, hashed token' => [false, null];
        yield 'name shown, SYN override' => [true, self::OVERRIDE];
        yield 'name hidden, SYN override' => [false, self::OVERRIDE];
        yield 'name shown, OEMR override' => [true, 'OEMR-abc-DEF-0123'];
    }

    // ---- criteria 1, 2, 8

    #[Test]
    #[DataProvider('permissionAndTokenProvider')]
    public function theExactTokenIsInOneCodeElementAndOccursOnceInTheDocument(bool $mayReadName, ?string $override): void
    {
        [, $html, $token] = $this->printed($mayReadName, $override);

        if ($override === null) {
            $this->assertMatchesRegularExpression('/^OEMR-[0-9a-f]{24}$/D', $token);
        } else {
            $this->assertSame($override, $token);
        }
        $elements = PanelDom::byClass($html, 'omnisyn-est-token-value');
        $this->assertCount(1, $elements);
        $this->assertSame('code', $elements[0]->tagName);
        $this->assertSame($token, $elements[0]->textContent, 'exact text: no spaces, dashes, case change or trimming');
        $this->assertSame(1, substr_count($html, $token), 'the token occurs once in the whole document');
    }

    #[Test]
    public function withoutTheDemographicsPermissionTheNameIsNotInTheDocumentAtAll(): void
    {
        [$print, $html] = $this->printed(false);

        $this->assertSame([], $print->names->reads);
        foreach (['Tan', 'Siew', 'Lan', self::NAME] as $part) {
            $this->assertStringNotContainsString($part, $html, $part);
        }
    }

    #[Test]
    public function withThePermissionTheNameIsInTheDocument(): void
    {
        [$print, $html] = $this->printed(true);

        $this->assertSame([ControllerRig::PID], $print->names->reads);
        $this->assertSame(1, substr_count($html, self::NAME));
    }

    // ---- criteria 3 and 4

    #[Test]
    public function withTheNameTheForLineHoldsOnlyTheNameAndTheClaimTypeAndThereIsNoBlankNameLine(): void
    {
        [, $html, $token] = $this->printed(true);
        $for = PanelDom::byClass($html, 'omnisyn-est-for');
        $this->assertCount(1, $for);
        $this->assertSame('For Tan Siew Lan', PanelDom::nodeText($for[0]));
        $this->assertStringNotContainsString($token, PanelDom::nodeText($for[0]));
        $this->assertSame([], PanelDom::byClass($html, 'omnisyn-est-name-blank'));

        [, $typed, $typedToken] = $this->printed(true, null, ['claim_type' => 'ONCOLOGY']);
        $line = PanelDom::nodeText(PanelDom::byClass($typed, 'omnisyn-est-for')[0]);
        $this->assertStringStartsWith('For Tan Siew Lan · ', $line);
        $this->assertStringContainsStringIgnoringCase('oncology', $line);
        $this->assertStringNotContainsString($typedToken, $line);
        $this->assertSame([], PanelDom::byClass($typed, 'omnisyn-est-name-blank'));
    }

    #[Test]
    public function withoutTheNameTheBlankNameLineStaysAndTheForLineIsAbsentOrTheClaimTypeAlone(): void
    {
        [, $html, $token] = $this->printed(false);
        $blank = PanelDom::byClass($html, 'omnisyn-est-name-blank');
        $this->assertCount(1, $blank);
        $this->assertSame('Patient name: ______________________________', PanelDom::nodeText($blank[0]));
        $this->assertSame([], PanelDom::byClass($html, 'omnisyn-est-for'), 'no claim type, no name: no For paragraph');

        [, $typed, $typedToken] = $this->printed(false, null, ['claim_type' => 'ONCOLOGY']);
        $for = PanelDom::byClass($typed, 'omnisyn-est-for');
        $this->assertCount(1, $for);
        $text = PanelDom::nodeText($for[0]);
        $this->assertStringNotContainsString($typedToken, $text);
        $this->assertStringNotContainsString('For', $text);
        $this->assertStringContainsStringIgnoringCase('oncology', $text);
        $this->assertCount(1, PanelDom::byClass($typed, 'omnisyn-est-name-blank'));
        $this->assertNotSame('', $token);
    }

    // ---- criteria 5 and 6

    #[Test]
    #[DataProvider('permissionAndTokenProvider')]
    public function theLabelIsPatientTokenTheEstimateNumberIsUnchangedAndTheTokenSitsBetweenTitleAndPaySection(bool $mayReadName, ?string $override): void
    {
        [, $html, $token] = $this->printed($mayReadName, $override);
        $xp = PanelDom::xpath($html);

        $label = PanelDom::byClass($html, 'omnisyn-est-token-label');
        $this->assertCount(1, $label);
        $this->assertSame('Patient token', PanelDom::nodeText($label[0]));
        $number = PanelDom::byClass($html, 'omnisyn-est-number');
        $this->assertCount(1, $number);
        $this->assertSame('Estimate no. CLM-EST-42', PanelDom::nodeText($number[0]));
        $this->assertStringNotContainsString($token, PanelDom::nodeText($number[0]));
        $this->assertSame([], PanelDom::find($xp, '//*[' . PanelDom::cls('omnisyn-est-ref') . ']//*[' . PanelDom::cls('omnisyn-est-token-value') . ']'));
        $this->assertSame([], PanelDom::find($xp, '//*[' . PanelDom::cls('omnisyn-est-ref') . ']//*[' . PanelDom::cls('omnisyn-est-token') . ']'));

        $this->assertCount(1, PanelDom::find($xp, '//h1/following::*[' . PanelDom::cls('omnisyn-est-token-value') . ']'), 'after the h1');
        $this->assertCount(1, PanelDom::find($xp, '//*[' . PanelDom::cls('omnisyn-est-token-value') . ']/following::*[' . PanelDom::cls('omnisyn-est-pay') . ']'), 'before the pay section');
        $this->assertLessThan(strpos($html, 'omnisyn-est-pay"'), strpos($html, 'omnisyn-est-token-value'));
        $this->assertGreaterThan(strpos($html, '</h1>'), strpos($html, 'omnisyn-est-token-value'));
    }

    #[Test]
    public function theSectionsOfTheBillAreUnchangedByTheTokenBlock(): void
    {
        [, $html] = $this->printed(true);
        $text = PanelDom::plainText((string) preg_replace('#<head\b.*?</head>#is', '', $html));

        $last = -1;
        foreach (['Raffles Oncology Clinic', 'Estimate no. CLM-EST-42', '15 December 2026', 'Your bill, before treatment', 'For Tan Siew Lan', 'Patient token', 'You pay today', 'What the bill is for', 'Total bill', 'Who pays what', 'Patient signature: I have read this estimate', 'Checked by OmniSyn SG. Health in sync. Live in balance.'] as $marker) {
            $at = strpos($text, $marker, $last + 1);
            $this->assertNotFalse($at, $marker . ' missing or out of order');
            $last = $at;
        }
        $this->assertSame('S$0', PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-est-pay-amount')[0]));
        $this->assertSame([], PanelDom::find(PanelDom::xpath($html), '//script'));
    }

    // ---- criterion 9

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function anEmptyTokenRefusesThePrintoutWith409AndAuditsARefusal(): void
    {
        $this->assertRefused('');
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function aBlankTokenRefusesThePrintoutWith409AndAuditsARefusal(): void
    {
        $this->assertRefused("  \t ");
    }

    private function assertRefused(string $token): void
    {
        // PatientTokenFactory is final, so a separate process declares a stand-in of the same name before the real one loads.
        $this->assertFalse(class_exists(PatientTokenFactory::class, false), 'the real factory is not loaded yet');
        $source = file_get_contents(__DIR__ . '/fixtures/EmptyTokenFactory.php.txt');
        $this->assertIsString($source);
        $file = tempnam(sys_get_temp_dir(), 'omnisyn-token-');
        $this->assertIsString($file);
        file_put_contents($file, "<?php\n\ndeclare(strict_types=1);\n\n" . $source);
        require $file;
        unlink($file);
        $this->assertStringContainsString('omnisyn-token-', (string) (new \ReflectionClass(PatientTokenFactory::class))->getFileName(), 'the stand-in is in use');
        putenv('OMNISYN_TEST_TOKEN=' . $token);

        $print = new PrintRig($this, mayReadName: true);
        $print->saved('1B', 'Item text', '3500.00');
        $response = $print->print('CLEARED', ['settlement' => self::settlement()]);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame(['state' => 'invalid'], ControllerRig::decode($response));
        $this->assertSame('{"state":"invalid"}', (string) $response->getContent());
        $this->assertSame([], $print->auditor->events, 'no print event');
        $this->assertCount(1, $print->refusals->events);
        $this->assertSame('no-token', $print->refusals->events[0]['reason']);
        $this->assertSame('clinic_user', $print->refusals->events[0]['actor']);
        $this->assertSame([], $print->names->reads, 'the name is not read');
        $this->assertSame([], $print->billing->reads, 'the fees are not read');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    // ---- criterion 11

    #[Test]
    #[DataProvider('permissionAndTokenProvider')]
    public function noLogLineOrAuditRecordHoldsTheTokenTogetherWithTheName(bool $mayReadName, ?string $override): void
    {
        [$print, , $token] = $this->printed($mayReadName, $override);

        $records = $print->rig->h->logger->dump()
            . json_encode([$print->auditor->events, $print->refusals->events], JSON_THROW_ON_ERROR)
            . json_encode(array_map(static fn (array $row): array => $row['event']->body(), $print->rig->outboxRepo->rows), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString(self::NAME, $records, 'the name is in no log, audit or outbox record');
        $this->assertStringNotContainsString('Siew', $records);
        $this->assertFalse(str_contains($records, $token) && str_contains($records, self::NAME));
        foreach ($print->rig->h->logger->records as $record) {
            $line = $record['message'] . json_encode($record['context'], JSON_PARTIAL_OUTPUT_ON_ERROR);
            $this->assertFalse(str_contains($line, $token) && str_contains($line, 'Tan'), 'one record with both: ' . $line);
        }
    }
}
