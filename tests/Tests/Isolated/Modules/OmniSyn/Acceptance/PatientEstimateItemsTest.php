<?php

/**
 * Plan omnisyn-result-panel-design, criteria 23 to 29: the bill items of the printout come from the saved fee sheet
 * and are listed only when their fees match the OmniSyn bill to the cent; nothing of it goes to OmniSyn; the README
 * says what is read from OpenEMR.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance;

require_once dirname(__DIR__) . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetLine;
use OpenEMR\Modules\OmniSyn\Print\BillItem;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeBillingLineReader;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\PanelDom;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\PrintRig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class PatientEstimateItemsTest extends TestCase
{
    /**
     * @return list<string>
     */
    private static function itemRows(string $html): array
    {
        return array_map(PanelDom::nodeText(...), PanelDom::byClass($html, 'omnisyn-est-item'));
    }

    /**
     * @param list<array{string, string, ?string}> $lines code, code_text, fee
     */
    private function printWith(array $lines, int|float|null $total): PrintRig
    {
        $print = new PrintRig($this);
        foreach ($lines as [$code, $text, $fee]) {
            $print->saved($code, $text, $fee);
        }
        $print->response = $print->print('CLEARED', ['settlement' => PrintRig::settlement($total, 0, corp: $total)]);
        return $print;
    }

    // ---- criterion 23

    #[Test]
    public function theReaderContractFiltersByPidEncounterActivityAndDiagnosisAndOrdersById(): void
    {
        $reader = new FakeBillingLineReader();
        $reader->add(5, 7, new BillItem('TOSP', 'B', '', 'second row', '2.00'))
            ->add(5, 7, new BillItem('TOSP', 'A', '', 'first row', '1.00'))
            ->add(6, 7, new BillItem('TOSP', 'X', '', 'other patient', '9.00'))
            ->add(5, 8, new BillItem('TOSP', 'Y', '', 'other encounter', '9.00'))
            ->add(5, 7, new BillItem('TOSP', 'Z', '', 'inactive', '9.00'), activity: 0)
            ->add(5, 7, new BillItem('ICD10', 'J06.9', '', 'diagnosis', '0.00'), diagnosis: true);

        $this->assertSame(['B', 'A'], array_map(static fn (BillItem $i): string => $i->code, $reader->savedLines(5, 7)), 'insertion (id) order, only the open pid and encounter, active, non-diagnosis');
    }

    #[Test]
    public function theQueryUtilsReaderSqlHasTheContractedShape(): void
    {
        $source = (string) file_get_contents(PanelDom::moduleDir() . '/src/Print/QueryUtilsBillingLineReader.php');
        $this->assertSame(1, preg_match("/<<<'SQL'\\R(.*?)\\R\\s*SQL,/s", $source, $m), 'a single SQL nowdoc');
        $sql = (string) preg_replace('/\s+/', ' ', $m[1]);

        $this->assertMatchesRegularExpression('/\bFROM billing\b/i', $sql);
        $this->assertMatchesRegularExpression('/JOIN code_types\b.*\bON\b[^W]*code_type/i', $sql);
        $this->assertMatchesRegularExpression('/\bpid\s*=\s*\?/i', $sql);
        $this->assertMatchesRegularExpression('/\bencounter\s*=\s*\?/i', $sql);
        $this->assertMatchesRegularExpression('/\bactivity\s*=\s*1\b/i', $sql);
        $this->assertMatchesRegularExpression('/\bct_diag\s*=\s*0\b/i', $sql);
        $this->assertMatchesRegularExpression('/ORDER BY\s+(b\.)?id\b/i', $sql);
        $this->assertDoesNotMatchRegularExpression('/\bbilled\b\s*=/i', $sql, 'billed and unbilled lines are both listed');
        $this->assertStringNotContainsString('$', $m[1], 'no interpolation in the query');
    }

    // ---- criterion 24

    #[Test]
    public function matchingFeesListTheItemsAndTheTotalRowIsTheBillAsReturned(): void
    {
        $print = $this->printWith([['1A', 'Pembrolizumab (lung cancer)', '2000.00'], ['2B', 'Chemotherapy day', '800.00'], ['3C', 'Scan', '700.00']], 3500);
        $body = $print->body($print->response());
        $html = $print->html($print->response());

        $this->assertSame(['Pembrolizumab (lung cancer) S$2000.00', 'Chemotherapy day S$800.00', 'Scan S$700.00'], self::itemRows($html));
        $this->assertSame('Total bill S$3500', PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-est-total')[0]));
        $this->assertTrue($body['items_listed']);
        $this->assertSame('', $body['note']);
        $this->assertStringNotContainsString('3500.00', $html, 'the item sum is never printed');
    }

    // ---- criterion 25

    /**
     * @return iterable<string, array{list<array{string, string, ?string}>, int|float|null}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function mismatchProvider(): iterable
    {
        $three = [['1A', 'One', '2000.00'], ['2B', 'Two', '800.00'], ['3C', 'Three', '600.00']];
        yield 'sum 3400 vs 3500' => [$three, 3500];
        yield 'one cent short (3499.99 vs 3500)' => [[['1A', 'One', '3499.99']], 3500];
        yield 'one cent over (3500.01 vs 3500)' => [[['1A', 'One', '3500.01']], 3500];
        yield 'no saved lines' => [[], 3500];
        yield 'null total' => [[['1A', 'One', '3500.00']], null];
        yield 'null fee' => [[['1A', 'One', '3500.00'], ['2B', 'Two', null]], 3500];
        yield 'negative fee' => [[['1A', 'One', '3600.00'], ['2B', 'Two', '-100.00']], 3500];
        yield 'sub-cent fee' => [[['1A', 'One', '3500.004']], 3500];
    }

    /**
     * @param list<array{string, string, ?string}> $lines
     */
    #[Test]
    #[DataProvider('mismatchProvider')]
    public function aMismatchPrintsOnlyTheTotalRowAndTellsTheClerk(array $lines, int|float|null $total): void
    {
        $print = $this->printWith($lines, $total);
        $body = $print->body($print->response());
        $html = $print->html($print->response());

        $this->assertSame(200, $print->response()->getStatusCode());
        $this->assertSame([], self::itemRows($html));
        $this->assertCount(1, PanelDom::byClass($html, 'omnisyn-est-total'));
        $this->assertSame($total === null ? 'Total bill Not assessed' : 'Total bill S$' . $total, PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-est-total')[0]));
        $this->assertFalse($body['items_listed']);
        $this->assertIsString($body['note']);
        $this->assertNotSame('', trim($body['note']));
        $this->assertStringNotContainsString('<', $body['note'], 'the note is plain text');
        $text = PanelDom::plainText($html);
        $this->assertDoesNotMatchRegularExpression('/\b(matches|matched|equals?|agrees?|same as)\b/i', $text, 'no claim of equality on paper');
        foreach ($lines as [, $itemText]) {
            $this->assertStringNotContainsString($itemText . ' ', $text);
        }
    }

    /**
     * @return iterable<string, array{list<array{string, string, ?string}>, int|float|null}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function matchProvider(): iterable
    {
        yield '3500.00 vs 3500' => [[['1A', 'One', '3500.00']], 3500];
        yield 'cents add up' => [[['1A', 'One', '0.10'], ['2B', 'Two', '0.20']], 0.3];
        yield 'two decimals vs float total' => [[['1A', 'One', '3500.50']], 3500.5];
        yield 'zero fee line among others' => [[['1A', 'One', '100.00'], ['2B', 'Free', '0.00']], 100];
    }

    /**
     * @param list<array{string, string, ?string}> $lines
     */
    #[Test]
    #[DataProvider('matchProvider')]
    public function aCentExactMatchListsTheItems(array $lines, int|float|null $total): void
    {
        $print = $this->printWith($lines, $total);
        $body = $print->body($print->response());

        $this->assertTrue($body['items_listed']);
        $this->assertSame('', $body['note']);
        $this->assertCount(count($lines), self::itemRows($print->html($print->response())));
    }

    // ---- criterion 26

    #[Test]
    public function onlyTheRowsTheReaderReturnsAreEverPrinted(): void
    {
        $print = new PrintRig($this);
        $print->saved('1A', 'Saved line', '100.00');
        // Typed on the open fee sheet but not saved: it is in no billing row, so the reader cannot return it.
        $response = $print->print('CLEARED', ['settlement' => PrintRig::settlement(100, 0, corp: 100)], [
            'bill' => 'x', 'omnisyn_lines' => 'x', 'code' => 'UNSAVED', 'fee' => '999.00',
        ]);
        $html = $print->html($response);

        $this->assertSame(['Saved line S$100.00'], self::itemRows($html));
        $this->assertStringNotContainsString('UNSAVED', $html);
        $this->assertStringNotContainsString('999', $html);
    }

    #[Test]
    public function unsavedExtraLinesMakeTheSavedTotalDifferAndTheItemsDropOut(): void
    {
        // The bill OmniSyn priced (on the posted sheet) is 300; only 100 is saved.
        $print = $this->printWith([['1A', 'Saved line', '100.00']], 300);

        $this->assertSame([], self::itemRows($print->html($print->response())));
        $this->assertFalse($print->body($print->response())['items_listed']);
    }

    // ---- criterion 27

    #[Test]
    public function anEmptyCodeTextPrintsTheCodeAndTheModifierAndNothingIsGroupedOrMultiplied(): void
    {
        $print = new PrintRig($this);
        $print->saved('99213', '', '600.00', 'TC');
        $print->saved('99213', '', '600.00');
        $print->saved('77777', 'Three units', '600.00');
        $response = $print->print('CLEARED', ['settlement' => PrintRig::settlement(1800, 0, corp: 1800)]);
        $rows = self::itemRows($print->html($response));

        $this->assertCount(3, $rows, 'two rows with the same code are two rows');
        $this->assertStringContainsString('99213', $rows[0]);
        $this->assertStringContainsString('TC', $rows[0], 'the modifier is shown with the code');
        $this->assertStringEndsWith('S$600.00', $rows[0]);
        $this->assertStringStartsWith('99213', $rows[1]);
        $this->assertStringNotContainsString('TC', $rows[1]);
        $this->assertSame('Three units S$600.00', $rows[2], 'no units multiplication');
    }

    // ---- criterion 28

    #[Test]
    public function theMappingStillCarriesNoMoneyAndNoOpenEmrReaderIsUsedByTheRequestSide(): void
    {
        $properties = array_map(static fn (\ReflectionProperty $p): string => $p->getName(), (new \ReflectionClass(FeeSheetLine::class))->getProperties());
        $this->assertSame(['codeType', 'code', 'modifier', 'units', 'justify'], $properties);

        $root = PanelDom::moduleDir() . '/src';
        $readers = '/\b(BillingLineReader|BillItem|PatientNameReader|FacilityReader|PrintViewModel|PrintController)\b/';
        foreach (['Mapping', 'Client', 'Outbox', 'Patient'] as $dir) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if (!$file instanceof \SplFileInfo || !$file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                if (str_starts_with($file->getFilename(), 'PatientNameReader') || str_starts_with($file->getFilename(), 'QueryUtilsPatientNameReader')) {
                    continue;
                }
                $this->assertDoesNotMatchRegularExpression($readers, (string) file_get_contents($file->getPathname()), $dir . '/' . $file->getFilename() . ' must not know the printout readers');
            }
        }
    }

    #[Test]
    public function theCheckControllerNeverReadsTheNameTheFacilityOrTheBillingRows(): void
    {
        $source = (string) file_get_contents(PanelDom::moduleDir() . '/src/Web/CheckController.php');

        $this->assertDoesNotMatchRegularExpression('/PatientNameReader|BillingLineReader|FacilityReader|patient_data|fname|lname/', $source);
    }

    #[Test]
    public function theEncounterGatewayStillSelectsNoFees(): void
    {
        $source = (string) file_get_contents(PanelDom::moduleDir() . '/src/Mapping/EncounterGateway.php');

        $this->assertDoesNotMatchRegularExpression('/\bfee\b|\bcode_text\b/i', (string) preg_replace('#/\*.*?\*/|//[^\n]*#s', '', $source), 'no fee or description column is selected for the request');
    }

    // ---- criterion 29

    #[Test]
    public function theReadmeQualifiesTheOldStatementsAndStatesWhatIsReadFromOpenEmr(): void
    {
        $readme = (string) file_get_contents(PanelDom::moduleDir() . '/README.md');
        $flat = (string) preg_replace('/\s+/', ' ', $readme);

        $this->assertStringNotContainsString('The module only transports, authenticates and displays. Every rule, cap and amount comes from OmniSyn.', $flat);
        $this->assertDoesNotMatchRegularExpression('/Every rule, cap and amount comes from OmniSyn\.(?! )/', $flat);
        $this->assertDoesNotMatchRegularExpression('/(?<!For the check, the module )only transports, authenticates and displays\./', $flat);
        $this->assertMatchesRegularExpression('/printout[^.]*lists? (the )?(saved )?(fee-sheet )?items/i', $flat);
        $this->assertMatchesRegularExpression('/facility|clinic/i', $flat);
        $this->assertMatchesRegularExpression('/patient.s name|patient name/i', $flat);
        $this->assertMatchesRegularExpression('/never sent to OmniSyn/i', $flat);
    }

    #[Test]
    public function theMappingDocSaysFeesAreNeverReadForTheRequest(): void
    {
        $doc = (string) file_get_contents(PanelDom::moduleDir() . '/docs/MAPPING.md');

        $this->assertMatchesRegularExpression('/fees?[^.\n]*(never|not)[^.\n]*(read|sent)/i', $doc);
    }
}
