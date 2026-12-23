<?php

/**
 * Plan omnisyn-form-styling, criteria 2 to 6: the toolbar and the result panel use the Bootstrap form classes of the
 * OpenEMR theme, the ids, labels and data attributes the scripts rely on do not change, and the module carries no
 * colours, no !important and no inline style.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';

use DOMDocument;
use DOMElement;
use DOMXPath;
use OpenEMR\Modules\OmniSyn\Demo\DemoScenario;
use OpenEMR\Modules\OmniSyn\Mapping\ClerkFieldCatalog;
use OpenEMR\Modules\OmniSyn\Web\ResultPresenter;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\PanelDom;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\PresenterRig;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ToolbarTwig;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\TwigFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class FormStylingContractTest extends TestCase
{
    private const CSS_FILE = '/interface/modules/custom_modules/oe-module-omnisyn/public/css/omnisyn.css';

    private static function toolbarHtml(): string
    {
        $scenario = new DemoScenario('S1', 'Scenario one', 'DEMO-1', [], 'ONCOLOGY', 'OUTPATIENT', '100.00', [], [], null, false, '');
        return (new ResultPresenter(ToolbarTwig::env()))->toolbar([$scenario]);
    }

    private static function dom(string $html): DOMXPath
    {
        $doc = new DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');
        libxml_clear_errors();
        return new DOMXPath($doc);
    }

    /**
     * @return list<DOMElement>
     */
    private static function elements(DOMXPath $xp, string $query): array
    {
        $out = [];
        $nodes = $xp->query($query);
        if ($nodes === false) {
            return $out;
        }
        foreach ($nodes as $node) {
            if ($node instanceof DOMElement) {
                $out[] = $node;
            }
        }
        return $out;
    }

    /**
     * @return list<string>
     */
    private static function classes(DOMElement $element): array
    {
        $tokens = preg_split('/\s+/', trim($element->getAttribute('class')), -1, PREG_SPLIT_NO_EMPTY);
        return $tokens === false ? [] : $tokens;
    }

    /**
     * @return array{html: string, blocks: bool, needs_confirm: bool|null, outcome: object}
     */
    private function panel(string $status): array
    {
        $claim = $status === 'ADVISORY'
            ? ['advisories' => [['code' => 'ERR-33', 'message' => 'Advisory text', 'checklist' => [], 'recommendation' => 'Do it', 'resolution' => 'ADVISORY']]]
            : [];
        return PresenterRig::claim($this, $status, $claim);
    }

    private static function css(): string
    {
        $css = (string) file_get_contents(dirname(__DIR__, 5) . self::CSS_FILE);
        return (string) preg_replace('#/\*.*?\*/#s', '', $css);
    }

    /**
     * @return list<string>
     */
    private static function templateFiles(): array
    {
        $files = glob(TwigFactory::templatesDir() . '/omnisyn/*.twig');
        return $files === false ? [] : $files;
    }

    #[Test]
    public function everySelectAndTextInputOfTheToolbarIsASmallBootstrapControlIncludingTheLineTemplate(): void
    {
        $xp = self::dom(self::toolbarHtml());

        $controls = self::elements($xp, '//*[@id="omnisyn-toolbar"]//select|//*[@id="omnisyn-toolbar"]//input[@type="text"]');
        $this->assertGreaterThanOrEqual(25, count($controls));
        foreach ($controls as $control) {
            $this->assertContains('form-control', self::classes($control), '#' . $control->getAttribute('id') . ' has form-control');
            $this->assertContains('form-control-sm', self::classes($control), '#' . $control->getAttribute('id') . ' has form-control-sm');
        }
        $inTemplate = self::elements($xp, '//template[contains(@class,"omnisyn-line-template")]//select|//template[contains(@class,"omnisyn-line-template")]//input');
        $this->assertCount(4, $inTemplate, 'type, amount, code and drug code of one line');
        $this->assertNotSame([], self::elements($xp, '//*[@id="omnisyn-demo-scenario"]'), 'the demo scenario select is part of this check');
    }

    #[Test]
    public function theCheckButtonIsAPrimaryButton(): void
    {
        $xp = self::dom(self::toolbarHtml());

        $buttons = self::elements($xp, '//button[contains(@class,"omnisyn-check-button")]');
        $this->assertCount(1, $buttons);
        $this->assertContains('btn', self::classes($buttons[0]));
        $this->assertContains('btn-primary', self::classes($buttons[0]));
    }

    #[Test]
    public function theConfirmCheckboxIsABootstrapCheckboxAndKeepsItsHooks(): void
    {
        $view = $this->panel('ADVISORY');
        $xp = self::dom($view['html']);

        $boxes = self::elements($xp, '//input[@type="checkbox"]');
        $this->assertCount(1, $boxes);
        $this->assertContains('form-check-input', self::classes($boxes[0]));
        $this->assertContains('omnisyn-confirm', self::classes($boxes[0]));
        $this->assertFalse($boxes[0]->hasAttribute('checked'));
        $continue = self::elements($xp, '//button[contains(@class,"omnisyn-continue")]');
        $this->assertCount(1, $continue);
        $this->assertTrue($continue[0]->hasAttribute('disabled'));
    }

    #[Test]
    public function theConfirmCheckboxAndItsLabelArePairedInsideAFormCheckWrapper(): void
    {
        $xp = self::dom($this->panel('ADVISORY')['html']);

        $box = self::elements($xp, '//input[@type="checkbox"]');
        $this->assertCount(1, $box);
        $this->assertSame('omnisyn-confirm-box', $box[0]->getAttribute('id'));
        $labels = self::elements($xp, '//label[@for="omnisyn-confirm-box"]');
        $this->assertCount(1, $labels);
        $this->assertContains('form-check-label', self::classes($labels[0]));
        $wrappers = self::elements($xp, '//div[contains(concat(" ", normalize-space(@class), " "), " form-check ")][input[@id="omnisyn-confirm-box"]][label[@for="omnisyn-confirm-box"]]');
        $this->assertCount(1, $wrappers, 'the checkbox and its label are direct children of one div.form-check');
    }

    #[Test]
    public function theToolbarAnchorsAndTheDisclosureAreUnchanged(): void
    {
        $xp = self::dom(self::toolbarHtml());

        $this->assertCount(1, self::elements($xp, '//*[@id="omnisyn-toolbar"]'));
        $this->assertCount(1, self::elements($xp, '//*[@id="omnisyn-status"]'));
        $this->assertCount(1, self::elements($xp, '//button[contains(@class,"omnisyn-check-button")]'));
        $details = self::elements($xp, '//details[contains(@class,"omnisyn-more")]');
        $this->assertCount(1, $details);
        $this->assertFalse($details[0]->hasAttribute('open'));
        $this->assertCount(1, self::elements($xp, '//details[contains(@class,"omnisyn-more")]/summary'));
        $this->assertCount(1, self::elements($xp, '//select[@id="omnisyn-claim-type"]'));
        $this->assertCount(1, self::elements($xp, '//select[@id="omnisyn-care-setting"]'));
        $this->assertCount(1, self::elements($xp, '//input[@id="omnisyn-gross"]'));
    }

    #[Test]
    public function everyFieldHasAUniqueIdAndExactlyOneLabelAndNoControlHasAName(): void
    {
        $xp = self::dom(self::toolbarHtml());

        $ids = [];
        foreach (self::elements($xp, '//input|//select') as $field) {
            $id = $field->getAttribute('id');
            $this->assertNotSame('', $id);
            $this->assertNotContains($id, $ids, 'duplicate id ' . $id);
            $ids[] = $id;
            $this->assertCount(1, self::elements($xp, '//label[@for="' . $id . '"]'), 'one label for #' . $id);
        }
        foreach (self::elements($xp, '//input|//select|//textarea|//button') as $control) {
            $this->assertFalse($control->hasAttribute('name'), '#' . $control->getAttribute('id') . ' has no name');
        }
        $allIds = array_map(static fn (DOMElement $e): string => $e->getAttribute('id'), self::elements($xp, '//*[@id]'));
        $this->assertSame($allIds, array_values(array_unique($allIds)), 'no id is used twice anywhere in the toolbar');
    }

    #[Test]
    public function theDataAttributesTheScriptReadsAreUnchanged(): void
    {
        $xp = self::dom(self::toolbarHtml());

        $keys = array_map(static fn (DOMElement $e): string => $e->getAttribute('data-omnisyn-key'), self::elements($xp, '//*[@data-omnisyn-key]'));
        $this->assertSame(array_keys(ClerkFieldCatalog::fields()), $keys, 'one control per catalog field, in catalog order');

        $lineKeys = array_map(
            static fn (DOMElement $e): string => $e->getAttribute('data-omnisyn-line'),
            self::elements($xp, '//template[contains(@class,"omnisyn-line-template")]//*[@data-omnisyn-line]'),
        );
        $this->assertSame(ClerkFieldCatalog::LINE_ITEM_KEYS, $lineKeys);

        $groups = self::elements($xp, '//fieldset[@data-group]');
        $this->assertCount(count(ClerkFieldCatalog::groups()) + 1, $groups);
        foreach (ClerkFieldCatalog::groups() as $index => $group) {
            $this->assertSame($group->id, $groups[$index]->getAttribute('data-group'));
            $this->assertSame(implode(' ', $group->claimTypes), $groups[$index]->getAttribute('data-claim-types'));
        }
        $lines = $groups[count($groups) - 1];
        $this->assertSame('lines', $lines->getAttribute('data-group'));
        $this->assertSame(implode(' ', ClerkFieldCatalog::lineItemClaimTypes()), $lines->getAttribute('data-claim-types'));
    }

    /**
     * @return array<string, array{string, list<string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function panelClassProvider(): array
    {
        return [
            'blocked' => ['BLOCKED', ['omnisyn-panel', 'omnisyn-blocking-dialog', 'omnisyn-go-back', 'omnisyn-item-code', 'omnisyn-err-code', 'omnisyn-refresh-claim', 'alert-danger']],
            'advisory' => ['ADVISORY', ['omnisyn-panel', 'omnisyn-continue', 'omnisyn-confirm', 'omnisyn-item-code', 'omnisyn-err-code', 'omnisyn-refresh-claim']],
        ];
    }

    /**
     * @param list<string> $required
     */
    #[Test]
    #[DataProvider('panelClassProvider')]
    public function theResultPanelKeepsTheClassesTheScriptsSelectOn(string $status, array $required): void
    {
        $claim = $status === 'BLOCKED'
            ? ['err_codes' => ['ERR-27'], 'blocking' => [['code' => 'ERR-27', 'category' => 'Rule', 'reason' => 'Why', 'recommendation' => 'Fix', 'resolution' => 'BLOCK', 'priority' => 1]]]
            : ['err_codes' => ['ERR-33'], 'advisories' => [['code' => 'ERR-33', 'message' => 'Advisory text', 'checklist' => [], 'recommendation' => 'Do it', 'resolution' => 'ADVISORY']]];
        $view = PresenterRig::claim($this, $status, $claim);
        $xp = self::dom($view['html']);

        foreach ($required as $class) {
            $this->assertNotSame([], self::elements($xp, '//*[contains(concat(" ", normalize-space(@class), " "), " ' . $class . ' ")]'), $class . ' is rendered');
        }
        $panel = self::elements($xp, '//div[contains(concat(" ", normalize-space(@class), " "), " omnisyn-panel ")]');
        $this->assertCount(1, $panel);
        $this->assertSame($status, $panel[0]->getAttribute('data-omnisyn-status'));
        $this->assertSame('checked', $panel[0]->getAttribute('data-omnisyn-state'));
    }

    #[Test]
    public function theBlockingDialogIsAnAlertDialogWithTheDangerAlertClass(): void
    {
        $html = ToolbarTwig::env()->render('omnisyn/blocking_dialog.html.twig', [
            'items' => [['code' => 'ERR-27', 'category' => 'Rule', 'reason' => 'Why', 'recommendation' => 'Fix', 'priority' => 1]],
        ]);
        $xp = self::dom($html);

        $dialog = self::elements($xp, '//div[contains(@class,"omnisyn-blocking-dialog")]');
        $this->assertCount(1, $dialog);
        $this->assertSame('alertdialog', $dialog[0]->getAttribute('role'));
        $this->assertContains('alert', self::classes($dialog[0]));
        $this->assertContains('alert-danger', self::classes($dialog[0]));
        $this->assertCount(1, self::elements($xp, '//button[contains(@class,"omnisyn-go-back")]'));
        $code = self::elements($xp, '//span[contains(@class,"omnisyn-item-code")]');
        $this->assertCount(1, $code);
        $this->assertSame('ERR-27', $code[0]->getAttribute('data-omnisyn-item-code'));
    }

    #[Test]
    public function theTasksAndRefreshHooksSurviveInAReferredPanel(): void
    {
        $view = PresenterRig::claim($this, 'REFERRED', [
            'hitl_task' => ['task_id' => '9', 'task_ref' => 'TASK-DEMO-0009', 'task_type' => 'MEDICAL_OFFICER', 'state' => 'PENDING', 'reason' => 'r', 'recommendation' => 'c'],
        ]);
        $xp = self::dom($view['html']);

        $refresh = self::elements($xp, '//button[contains(@class,"omnisyn-refresh-tasks")]');
        $this->assertCount(1, $refresh);
        $this->assertNotSame('', $refresh[0]->getAttribute('data-claim-ref'));
        $this->assertCount(1, self::elements($xp, '//button[contains(@class,"omnisyn-refresh-claim")]'));
    }

    #[Test]
    public function noModuleTemplateCarriesAStyleAttributeOrStyleElement(): void
    {
        $files = self::templateFiles();
        $this->assertGreaterThanOrEqual(10, count($files));
        foreach ($files as $file) {
            // The result panel sets the width of its split-bar segments inline (plan omnisyn-result-panel-design, risk 8):
            // the only inline style allowed is `style="width: <number>%"` computed from the view model.
            $source = (string) preg_replace('/\sstyle="width:\s*\{\{\s*segment\.width\|attr\s*\}\}%"/', '', (string) file_get_contents($file));
            $this->assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $source, basename($file) . ' has a style attribute');
            $this->assertDoesNotMatchRegularExpression('/<style\b/i', $source, basename($file) . ' has a style element');
        }
    }

    /**
     * The brand and status colours of plan omnisyn-result-panel-design (section 3), white, and neutral greys
     * (channels within 32 of each other, for the neutral NOT PRICED pill and quiet text).
     */
    private const PALETTE = ['#02254a', '#0487a0', '#dc181c', '#eaf4f7', '#f6fafb', '#d5e3e9', '#0f2238', '#4a6274', '#b26a00', '#5b5f97', '#2d5c8a', '#ffffff'];

    /**
     * Plan omnisyn-panel-design-match, section 3 item 4: the six payer colours are custom properties on .omnisyn-panel,
     * defined once, with these exact values (grey-blue MAF, brand navy, subsidy green-teal, darker teal and amber for
     * text-safe contrast, brand red).
     */
    private const PAYER_PROPERTIES = [
        '--omnisyn-pay-maf' => '#5f7388',
        '--omnisyn-pay-corp' => '#02254a',
        '--omnisyn-pay-subsidy' => '#1f7a5a',
        '--omnisyn-pay-ip' => '#037a91',
        '--omnisyn-pay-medisave' => '#9a5b00',
        '--omnisyn-pay-cash' => '#dc181c',
    ];

    /** The amber advisory-chip background tint of the target design: the only tint outside the palette. */
    private const CHIP_TINT = '#fdf1de';

    /**
     * Hex custom properties declared on .omnisyn-panel, name to lower-case value.
     *
     * @return array<string, string>
     */
    private static function panelProperties(): array
    {
        $rules = PanelDom::cssRules(self::css());
        $found = [];
        foreach ($rules as $rule) {
            if (!in_array('.omnisyn-panel', array_map(trim(...), explode(',', $rule['selector'])), true)) {
                continue;
            }
            if (preg_match_all('/(--[\w-]+)\s*:\s*(#[0-9a-fA-F]{3,6})\s*(?:;|$)/', $rule['body'], $m, PREG_SET_ORDER) > 0) {
                foreach ($m as $match) {
                    $found[$match[1]] = strtolower($match[2]);
                }
            }
        }
        return $found;
    }

    private static function isAllowedColour(string $hex): bool
    {
        $hex = strtolower($hex);
        if (strlen($hex) === 4) {
            $hex = '#' . $hex[1] . $hex[1] . $hex[2] . $hex[2] . $hex[3] . $hex[3];
        }
        if (in_array($hex, self::PALETTE, true) || in_array($hex, self::PAYER_PROPERTIES, true) || $hex === self::CHIP_TINT) {
            return true;
        }
        return false;
    }

    #[Test]
    public function thePanelDeclaresExactlyTheSixPayerColourProperties(): void
    {
        $declared = self::panelProperties();

        foreach (self::PAYER_PROPERTIES as $name => $value) {
            $this->assertSame($value, $declared[$name] ?? null, $name);
        }
        $payer = array_filter($declared, static fn (string $v, string $k): bool => str_starts_with($k, '--omnisyn-pay-'), ARRAY_FILTER_USE_BOTH);
        $this->assertSame(self::PAYER_PROPERTIES, $payer, 'no other payer property');
    }

    #[Test]
    public function aLiteralOutsideThePaletteIsRejected(): void
    {
        $this->assertTrue(self::isAllowedColour('#FDF1DE'));
        $this->assertTrue(self::isAllowedColour('#1f7a5a'));
        $this->assertFalse(self::isAllowedColour('#fdf1df'), 'a near tint is not the chip tint');
        $this->assertFalse(self::isAllowedColour('#ffe0e0'), 'a light pink is not allowed');
        $this->assertFalse(self::isAllowedColour('#808080'), 'no neutral grey exemption');
        $this->assertFalse(self::isAllowedColour('#ff00ff'));
        $this->assertFalse(self::isAllowedColour('#1f7a5b'));
    }

    #[Test]
    public function theStylesheetHasOnlyBrandColourLiteralsAndNoImportant(): void
    {
        $css = self::css();

        $this->assertNotSame('', trim($css));
        preg_match_all('/#[0-9a-f]{3,8}\b/i', $css, $literals);
        foreach (array_unique($literals[0]) as $literal) {
            $this->assertTrue(self::isAllowedColour($literal), 'colour ' . $literal . ' is not in the brand palette');
        }
        $this->assertDoesNotMatchRegularExpression('/\b(?:rgba?|hsla?)\s*\(/i', $css, 'rgb or hsl colour');
        $this->assertDoesNotMatchRegularExpression('/!\s*important/i', $css);
        $this->assertDoesNotMatchRegularExpression('/outline\s*:\s*(none|0)\b/i', $css, 'the focus ring stays');
    }

    #[Test]
    public function theStylesheetSetsColoursOnlyFromThePaletteAndOnlyTheCodeSelectorsOrTheBrandStacksSetAFont(): void
    {
        $this->assertGreaterThan(5, preg_match_all('/([^{}]+)\{([^{}]*)\}/', self::css(), $rules, PREG_SET_ORDER));
        $monospace = ['.omnisyn-err-code', '.omnisyn-item-code'];
        foreach ($rules as $rule) {
            $selectors = array_map(trim(...), explode(',', $rule[1]));
            $body = $rule[2];
            // A palette variable such as var(--omnisyn-red) is not a named colour.
            $plain = (string) preg_replace('/var\([^)]*\)/', 'var()', $body);
            $this->assertDoesNotMatchRegularExpression('/(?:^|[;\s])(?:color|background[a-z-]*|border(?:-[a-z]+)*-color)\s*:[^;]*\b(?:red|black|white|gr[ae]y|blue|green|orange)\b/i', $plain, $rule[1] . ' uses a named colour');
            $this->assertDoesNotMatchRegularExpression('/(?:^|[;\s])border(?:-[a-z]+)?\s*:[^;]*(?:rgb|hsl|\b(?:red|black|white|gr[ae]y)\b)/i', $plain, $rule[1] . ' sets a border colour by name');
            if (preg_match('/(?:^|[;\s])font-family\s*:\s*([^;]+)/i', $body, $font) === 1) {
                if (array_diff($selectors, $monospace) === []) {
                    $this->assertMatchesRegularExpression('/font-family\s*:\s*monospace/i', $body);
                    continue;
                }
                $this->assertMatchesRegularExpression('/^"(Inter|Montserrat)",.*(sans-serif|system-ui)$/', trim($font[1]), 'a brand font stack in ' . $rule[1]);
            }
        }
    }
}
