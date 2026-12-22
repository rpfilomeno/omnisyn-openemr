<?php

/**
 * Plan omnisyn-saved-sheet-toolbar, criteria 1 to 8 and 14: the toolbar the init answer of the check endpoint renders
 * for a new sheet and for a saved fee sheet, read from the rendered HTML. Fakes stand in for the saved-line reader and
 * the stored panel values; the controller, the presenter and the Twig template are the real ones.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance;

require_once dirname(__DIR__) . '/Support/autoload.php';

use DOMDocument;
use DOMElement;
use DOMXPath;
use OpenEMR\Modules\OmniSyn\Demo\DemoScenarios;
use OpenEMR\Modules\OmniSyn\Demo\DemoScenarioSelector;
use OpenEMR\Modules\OmniSyn\Demo\PubpidReader;
use OpenEMR\Modules\OmniSyn\Provision\Catalogue\CodeEntry;
use OpenEMR\Modules\OmniSyn\Provision\DemoResetMode;
use OpenEMR\Modules\OmniSyn\Web\ResultPresenter;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Demo\CollectingLogger;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Provision\Catalogue\MemoryCodeStore;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ControllerRig;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\PanelRig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class SavedSheetToolbarRenderTest extends TestCase
{
    private const MODULE = '/interface/modules/custom_modules/oe-module-omnisyn';
    private const CLAIM = 'ONCOLOGY';
    private const CARE = 'INPATIENT';

    private static function selector(): DemoScenarioSelector
    {
        $store = new MemoryCodeStore(['CPT4' => 1]);
        $store->insertEntry(new CodeEntry('CPT4', 'SITE-LOCAL-1', 'Site-local procedure', 'Site-local', '4800', 'Other'), 1);
        $scenarios = DemoScenarios::fromFile(dirname(__DIR__, 6) . self::MODULE . '/data/demo_scenarios.json', new CollectingLogger());
        $pubpids = new class ('SYN-P01') implements PubpidReader {
            public function __construct(private readonly ?string $pubpid)
            {
            }

            public function pubpid(int $pid): ?string
            {
                return $this->pubpid;
            }
        };
        return new DemoScenarioSelector(DemoResetMode::On, $scenarios, $pubpids, $store);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function html(array $payload): string
    {
        $html = $payload['html'] ?? null;
        self::assertIsString($html);
        return $html;
    }

    private static function dom(string $html): DOMXPath
    {
        $doc = new DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');
        libxml_clear_errors();
        return new DOMXPath($doc);
    }

    private static function element(DOMXPath $xp, string $id): DOMElement
    {
        $nodes = $xp->query('//*[@id="' . $id . '"]');
        self::assertNotFalse($nodes);
        self::assertSame(1, $nodes->length, '#' . $id . ' must exist exactly once');
        $node = $nodes->item(0);
        self::assertInstanceOf(DOMElement::class, $node);
        return $node;
    }

    private static function nodeCount(DOMXPath $xp, string $query): int
    {
        $nodes = $xp->query($query);
        self::assertNotFalse($nodes);
        return $nodes->length;
    }

    /**
     * @return list<string> the values of the options of the select that carry a selected attribute
     */
    private static function selectedValues(DOMXPath $xp, string $selectId): array
    {
        $nodes = $xp->query('//*[@id="' . $selectId . '"]//option[@selected]');
        self::assertNotFalse($nodes);
        $values = [];
        foreach ($nodes as $node) {
            self::assertInstanceOf(DOMElement::class, $node);
            $values[] = $node->getAttribute('value');
        }
        return $values;
    }

    private static function assertNoDemoDropdown(string $html): void
    {
        $xp = self::dom($html);
        self::assertSame(0, self::nodeCount($xp, '//*[@id="omnisyn-demo-scenario"]'), 'no demo select');
        self::assertSame(0, self::nodeCount($xp, '//*[contains(concat(" ", normalize-space(@class), " "), " omnisyn-demo ")]'), 'no omnisyn-demo block');
        self::assertStringNotContainsString('omnisyn-demo', $html);
        self::assertStringNotContainsString('data-fill', $html);
        self::assertStringNotContainsString('"claimType"', $html, 'no scenario fill JSON');
    }

    private static function assertEditableBlankSelects(string $html): void
    {
        $xp = self::dom($html);
        foreach (['omnisyn-claim-type', 'omnisyn-care-setting'] as $id) {
            self::assertFalse(self::element($xp, $id)->hasAttribute('disabled'), $id . ' stays enabled');
            self::assertSame([], self::selectedValues($xp, $id), $id . ' has no selected option');
        }
    }

    private function newSheetBaseline(PanelRig $rig, DemoScenarioSelector $selector): string
    {
        return $rig->presenter()->toolbar($selector->forPatient(ControllerRig::PID));
    }

    #[Test]
    public function aNewSheetRendersTheToolbarUnchangedWithTheDemoDropdown(): void
    {
        $rig = new PanelRig($this);
        $selector = self::selector();
        $this->assertNotSame([], $selector->forPatient(ControllerRig::PID), 'the scenario list is not empty');

        $html = self::html($rig->init($selector));

        $this->assertSame($this->newSheetBaseline($rig, $selector), $html, 'byte-identical to the toolbar without saved values');
        $xp = self::dom($html);
        foreach (['omnisyn-claim-type', 'omnisyn-care-setting'] as $id) {
            $this->assertFalse(self::element($xp, $id)->hasAttribute('disabled'), $id);
            $this->assertFalse(self::element($xp, $id)->hasAttribute('readonly'), $id);
            $this->assertSame([], self::selectedValues($xp, $id), $id);
        }
        $gross = self::element($xp, 'omnisyn-gross');
        $this->assertFalse($gross->hasAttribute('readonly'));
        $this->assertFalse($gross->hasAttribute('disabled'));
        $this->assertSame('', $gross->getAttribute('value'));
        $this->assertFalse(self::element($xp, 'omnisyn-toolbar')->hasAttribute('data-saved'));
        self::element($xp, 'omnisyn-demo-scenario');
    }

    #[Test]
    public function aStoredRowIsIgnoredWhenNothingIsSavedOnTheSheet(): void
    {
        $rig = new PanelRig($this);
        $rig->panels->plant(ControllerRig::PID, ControllerRig::ENCOUNTER, self::CLAIM, self::CARE);
        $selector = self::selector();

        $this->assertSame($this->newSheetBaseline($rig, $selector), self::html($rig->init($selector)));
    }

    #[Test]
    public function diagnosisLinesOnlyCountAsANewSheet(): void
    {
        $rig = new PanelRig($this);
        $rig->saveLine('0.00', 'J45.909', true)->saveLine(null, 'R05', true);
        $rig->panels->plant(ControllerRig::PID, ControllerRig::ENCOUNTER, self::CLAIM, self::CARE);
        $selector = self::selector();

        $html = self::html($rig->init($selector));

        $this->assertSame($this->newSheetBaseline($rig, $selector), $html);
        $this->assertFalse(self::element(self::dom($html), 'omnisyn-toolbar')->hasAttribute('data-saved'));
    }

    #[Test]
    public function aSavedSheetShowsTheSumLockedAndTheStoredValuesLockedWithoutTheDemoDropdown(): void
    {
        $rig = new PanelRig($this);
        $rig->saveLine('100.10', '1B')->saveLine('200.20', '2B');
        $rig->panels->plant(ControllerRig::PID, ControllerRig::ENCOUNTER, self::CLAIM, self::CARE);
        $selector = self::selector();
        $this->assertNotSame([], $selector->forPatient(ControllerRig::PID));

        $html = self::html($rig->init($selector));
        $xp = self::dom($html);

        $gross = self::element($xp, 'omnisyn-gross');
        $this->assertSame('300.30', $gross->getAttribute('value'));
        $this->assertTrue($gross->hasAttribute('readonly'));
        $claim = self::element($xp, 'omnisyn-claim-type');
        $this->assertTrue($claim->hasAttribute('disabled'));
        $this->assertSame([self::CLAIM], self::selectedValues($xp, 'omnisyn-claim-type'));
        $care = self::element($xp, 'omnisyn-care-setting');
        $this->assertTrue($care->hasAttribute('disabled'));
        $this->assertSame([self::CARE], self::selectedValues($xp, 'omnisyn-care-setting'));
        $this->assertSame('1', self::element($xp, 'omnisyn-toolbar')->getAttribute('data-saved'));
        self::assertNoDemoDropdown($html);
    }

    #[Test]
    public function theSavedToolbarStillOffersTheKnownOptionsOfTheLockedSelects(): void
    {
        $rig = new PanelRig($this);
        $rig->saveLine('10.00');
        $rig->panels->plant(ControllerRig::PID, ControllerRig::ENCOUNTER, self::CLAIM, self::CARE);

        $xp = self::dom(self::html($rig->init()));

        $claimOptions = $xp->query('//*[@id="omnisyn-claim-type"]//option/@value');
        $this->assertNotFalse($claimOptions);
        $values = [];
        foreach ($claimOptions as $attr) {
            $values[] = $attr->nodeValue;
        }
        $this->assertSame(array_merge([''], ResultPresenter::CLAIM_TYPES), $values);
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function grossProvider(): iterable
    {
        yield 'two large fees' => [['1000.00', '1200.00'], '2200'];
        yield 'cents add exactly' => [['0.10', '0.20'], '0.30'];
        yield 'one zero fee' => [['0.00'], '0'];
        yield 'plain fees keep two decimals' => [['100.10', '200.20'], '300.30'];
        yield 'whole numbers without decimals' => [['5', '7'], '12'];
        yield 'one decimal digit' => [['5', '0.5'], '5.50'];
        yield 'single fee' => [['420.00'], '420'];
    }

    /**
     * @param list<string> $fees
     */
    #[Test]
    #[DataProvider('grossProvider')]
    public function theGrossIsTheWholeCentSumOfTheSavedFees(array $fees, string $expected): void
    {
        $rig = new PanelRig($this);
        foreach ($fees as $i => $fee) {
            $rig->saveLine($fee, 'C' . $i);
        }

        $gross = self::element(self::dom(self::html($rig->init())), 'omnisyn-gross');

        $this->assertSame($expected, $gross->getAttribute('value'));
        $this->assertTrue($gross->hasAttribute('readonly'));
    }

    /**
     * @return iterable<string, array{list<?string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function unusableFeeProvider(): iterable
    {
        yield 'null fee alone' => [[null]];
        yield 'empty fee alone' => [['']];
        yield 'fraction of a cent' => [['12.345']];
        yield 'letters' => [['abc']];
        yield 'valid then null' => [['10.00', null]];
        yield 'valid then malformed' => [['10.00', '12.345']];
        yield 'malformed then valid' => [['abc', '10.00']];
    }

    /**
     * @param list<?string> $fees
     */
    #[Test]
    #[DataProvider('unusableFeeProvider')]
    public function aMissingOrMalformedFeeLeavesTheGrossEmptyAndEditableAndStillDropsTheDropdown(array $fees): void
    {
        $rig = new PanelRig($this);
        foreach ($fees as $i => $fee) {
            $rig->saveLine($fee, 'C' . $i);
        }
        $rig->panels->plant(ControllerRig::PID, ControllerRig::ENCOUNTER, self::CLAIM, self::CARE);

        $html = self::html($rig->init(self::selector()));
        $gross = self::element(self::dom($html), 'omnisyn-gross');

        $this->assertSame('', $gross->getAttribute('value'));
        $this->assertFalse($gross->hasAttribute('readonly'));
        $this->assertFalse($gross->hasAttribute('disabled'));
        self::assertNoDemoDropdown($html);
    }

    #[Test]
    public function aSavedSheetWithNoStoredRowLocksTheGrossAndLeavesTheSelectsEditableAndBlank(): void
    {
        $rig = new PanelRig($this);
        $rig->saveLine('100.10')->saveLine('200.20', '2B');

        $html = self::html($rig->init(self::selector()));
        $gross = self::element(self::dom($html), 'omnisyn-gross');

        $this->assertSame('300.30', $gross->getAttribute('value'));
        $this->assertTrue($gross->hasAttribute('readonly'));
        self::assertEditableBlankSelects($html);
        self::assertNoDemoDropdown($html);
    }

    #[Test]
    public function aStoredRowOfAnotherEncounterDoesNotLockThisOne(): void
    {
        $rig = new PanelRig($this);
        $rig->saveLine('10.00');
        $rig->panels->plant(ControllerRig::PID, ControllerRig::ENCOUNTER + 1, self::CLAIM, self::CARE);
        $rig->panels->plant(ControllerRig::PID + 1, ControllerRig::ENCOUNTER, self::CLAIM, self::CARE);

        self::assertEditableBlankSelects(self::html($rig->init()));
    }

    #[Test]
    public function aRowWithOnlyTheClaimTypeLocksThatSelectAndLeavesTheCareSettingEditable(): void
    {
        $rig = new PanelRig($this);
        $rig->saveLine('10.00');
        $rig->panels->plant(ControllerRig::PID, ControllerRig::ENCOUNTER, self::CLAIM, null);

        $xp = self::dom(self::html($rig->init()));

        $this->assertTrue(self::element($xp, 'omnisyn-claim-type')->hasAttribute('disabled'));
        $this->assertSame([self::CLAIM], self::selectedValues($xp, 'omnisyn-claim-type'));
        $this->assertFalse(self::element($xp, 'omnisyn-care-setting')->hasAttribute('disabled'));
        $this->assertSame([], self::selectedValues($xp, 'omnisyn-care-setting'));
    }

    #[Test]
    public function aRowWithOnlyTheCareSettingLocksThatSelectAndLeavesTheClaimTypeEditable(): void
    {
        $rig = new PanelRig($this);
        $rig->saveLine('10.00');
        $rig->panels->plant(ControllerRig::PID, ControllerRig::ENCOUNTER, null, self::CARE);

        $xp = self::dom(self::html($rig->init()));

        $this->assertFalse(self::element($xp, 'omnisyn-claim-type')->hasAttribute('disabled'));
        $this->assertSame([], self::selectedValues($xp, 'omnisyn-claim-type'));
        $this->assertTrue(self::element($xp, 'omnisyn-care-setting')->hasAttribute('disabled'));
        $this->assertSame([self::CARE], self::selectedValues($xp, 'omnisyn-care-setting'));
    }

    #[Test]
    public function invalidStoredValuesAreNotRenderedAsOptionsOrMarkupAndLeaveTheSelectsEditable(): void
    {
        $rig = new PanelRig($this);
        $rig->saveLine('10.00');
        $rig->panels->plant(ControllerRig::PID, ControllerRig::ENCOUNTER, 'NOPE', '"><script>');

        $html = self::html($rig->init());

        self::assertEditableBlankSelects($html);
        $this->assertStringNotContainsString('NOPE', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('"><script>', $html);
        $xp = self::dom($html);
        $this->assertSame(1 + count(ResultPresenter::CLAIM_TYPES), self::nodeCount($xp, '//*[@id="omnisyn-claim-type"]//option'));
        $this->assertSame(1 + count(ResultPresenter::CARE_SETTINGS), self::nodeCount($xp, '//*[@id="omnisyn-care-setting"]//option'));
    }

    #[Test]
    public function aValidClaimTypeWithAnInvalidCareSettingLocksOnlyTheClaimType(): void
    {
        $rig = new PanelRig($this);
        $rig->saveLine('10.00');
        $rig->panels->plant(ControllerRig::PID, ControllerRig::ENCOUNTER, self::CLAIM, 'outpatient');

        $xp = self::dom(self::html($rig->init()));

        $this->assertTrue(self::element($xp, 'omnisyn-claim-type')->hasAttribute('disabled'));
        $this->assertFalse(self::element($xp, 'omnisyn-care-setting')->hasAttribute('disabled'));
        $this->assertSame([], self::selectedValues($xp, 'omnisyn-care-setting'));
    }

    #[Test]
    public function initForASavedSheetKeepsItsStateAndEncounterKey(): void
    {
        $rig = new PanelRig($this);
        $rig->saveLine('100.10')->saveLine('200.20', '2B');
        $rig->panels->plant(ControllerRig::PID, ControllerRig::ENCOUNTER, self::CLAIM, self::CARE);

        $payload = $rig->init(self::selector());

        $this->assertSame('init', $payload['state']);
        $this->assertSame($rig->rig->encounterRef(), $payload['encounter_key']);
        $this->assertSame($rig->rig->budget->abortMs(), $payload['check_timeout_ms']);
        $this->assertSame([[ControllerRig::PID, ControllerRig::ENCOUNTER]], array_values(array_unique($rig->lines->reads, SORT_REGULAR)), 'the reader is asked for the session encounter only');
        $this->assertSame('300.30', self::element(self::dom(self::html($payload)), 'omnisyn-gross')->getAttribute('value'));
    }

    #[Test]
    public function initForADeniedUserReturnsTheDenialAndReadsNothing(): void
    {
        $rig = new PanelRig($this);
        $rig->saveLine('100.10');
        $rig->panels->plant(ControllerRig::PID, ControllerRig::ENCOUNTER, self::CLAIM, self::CARE);
        $rig->rig->gate->mayCheck = false;

        $response = $rig->controller(self::selector())->handle($rig->rig->post(['action' => 'init']));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('forbidden', ControllerRig::decode($response)['state']);
        $this->assertSame([], $rig->lines->reads);
        $this->assertSame(0, $rig->panels->findCalls);
    }

    #[Test]
    public function initWithoutAValidCsrfTokenReadsNothing(): void
    {
        $rig = new PanelRig($this);
        $rig->saveLine('100.10');

        $response = $rig->controller()->handle($rig->rig->post(['action' => 'init'], false));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame([], $rig->lines->reads);
        $this->assertSame(0, $rig->panels->findCalls);
    }
}
