<?php

/**
 * Plan omnisyn-clerk-passthrough, criterion 8: the rendered toolbar markup. No control posts by itself, every control has a
 * label, groups are fieldsets with legends and a claim type list, every label goes through the translation filter, and a
 * hostile translated string is escaped.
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
use DOMNode;
use DOMXPath;
use OpenEMR\Modules\OmniSyn\Mapping\ClerkFieldCatalog;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ToolbarTwig;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\TwigFactory;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class ClerkToolbarRenderTest extends TestCase
{
    private const CLAIM_TYPES = ['DAY_SURGERY', 'CDMP', 'ONCOLOGY', 'COB', 'PRE_POST', 'WORK_INJURY', 'SOC_OUTPATIENT', 'ACUTE_GP', 'PERSONAL_ACCIDENT', 'SOC'];
    private const HOSTILE = '<img src=x onerror=alert(1)>"\'&';

    private static function render(?string $translated = null): string
    {
        return ToolbarTwig::render($translated);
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

    private static function text(DOMNode $node): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $node->textContent));
    }

    /**
     * @return list<DOMElement> the form controls that a person fills in
     */
    private static function fields(DOMXPath $xp): array
    {
        return array_values(array_filter(
            self::elements($xp, '//input|//select|//textarea'),
            static fn (DOMElement $e): bool => !in_array(strtolower($e->getAttribute('type')), ['hidden', 'button', 'submit'], true),
        ));
    }

    #[Test]
    public function theToolbarStillHasItsAnchorsAndTheMoreFieldsDisclosureIsClosedByDefault(): void
    {
        $xp = self::dom(self::render());

        $this->assertCount(1, self::elements($xp, '//*[@id="omnisyn-toolbar"]'));
        $this->assertCount(1, self::elements($xp, '//*[@id="omnisyn-status"]'));
        $this->assertCount(1, self::elements($xp, '//button[contains(@class,"omnisyn-check-button")]'));
        $details = self::elements($xp, '//details[contains(@class,"omnisyn-more")]');
        $this->assertCount(1, $details);
        $this->assertFalse($details[0]->hasAttribute('open'), 'closed by default');
        $summary = self::elements($xp, '//details[contains(@class,"omnisyn-more")]/summary');
        $this->assertCount(1, $summary);
        $this->assertMatchesRegularExpression('/^\[\[T:.+\]\]$/', self::text($summary[0]), 'the summary goes through the translation filter');
    }

    #[Test]
    public function noControlHasANameAttributeSoNothingIsPostedWithTheFeeSheet(): void
    {
        $xp = self::dom(self::render());

        $controls = self::elements($xp, '//input|//select|//textarea|//button');
        $this->assertNotSame([], $controls);
        foreach ($controls as $control) {
            $this->assertFalse($control->hasAttribute('name'), '<' . $control->tagName . ' id="' . $control->getAttribute('id') . '"> must have no name attribute');
        }
    }

    #[Test]
    public function everyControlHasALabelForItsIdAndAmountsAreTextInputsWithADecimalKeypad(): void
    {
        $xp = self::dom(self::render());

        $fields = self::fields($xp);
        $this->assertGreaterThanOrEqual(25, count($fields), 'the three existing controls plus the pass-through fields');
        $ids = [];
        foreach ($fields as $field) {
            $id = $field->getAttribute('id');
            $this->assertNotSame('', $id, 'a <' . $field->tagName . '> with class "' . $field->getAttribute('class') . '" has no id');
            $this->assertNotContains($id, $ids, 'duplicate id ' . $id);
            $ids[] = $id;
            $labels = self::elements($xp, '//label[@for="' . $id . '"]');
            $this->assertCount(1, $labels, 'exactly one label for #' . $id);
            $this->assertMatchesRegularExpression('/\[\[T:.+\]\]/', self::text($labels[0]), 'label of #' . $id . ' is translated');
            $this->assertNotSame('number', strtolower($field->getAttribute('type')), '#' . $id . ' must not be type=number (the typed text must reach the server unchanged)');
        }
        $decimal = array_filter($fields, static fn (DOMElement $e): bool => $e->getAttribute('inputmode') === 'decimal' && strtolower($e->getAttribute('type')) === 'text');
        $this->assertGreaterThanOrEqual(3, count($decimal), 'gross, other payer paid and approved e-LOG are text inputs with inputmode decimal');
    }

    #[Test]
    public function everyGroupIsAFieldsetWithATranslatedLegendAndTheClaimTypeListOfTheCatalog(): void
    {
        $xp = self::dom(self::render());

        $groups = self::elements($xp, '//fieldset[@data-group]');
        $this->assertCount(count(ClerkFieldCatalog::groups()) + 1, $groups, 'one fieldset per catalog group plus the oncology rows');
        $this->assertGreaterThanOrEqual(6, count($groups), 'General, Specialist outpatient, Accident, COB, Pre/post, Oncology at least');
        $union = [];
        $legends = [];
        foreach ($groups as $group) {
            $own = [];
            foreach ($group->childNodes as $child) {
                if ($child instanceof DOMElement && $child->tagName === 'legend') {
                    $own[] = $child;
                }
            }
            $this->assertCount(1, $own, 'one legend per fieldset');
            $legendText = self::text($own[0]);
            $this->assertMatchesRegularExpression('/^\[\[T:.+\]\]$/', $legendText, 'the legend goes through the translation filter');
            $legends[] = $legendText;
            $this->assertTrue($group->hasAttribute('data-claim-types'), 'the group "' . $legendText . '" carries data-claim-types');
            $tokens = preg_split('/[\s,]+/', trim($group->getAttribute('data-claim-types')), -1, PREG_SPLIT_NO_EMPTY);
            $this->assertIsArray($tokens);
            foreach ($tokens as $token) {
                $this->assertContains($token, self::CLAIM_TYPES, 'data-claim-types of "' . $legendText . '" lists a real claim type');
                $union[$token] = true;
            }
        }
        $this->assertSame(count($legends), count(array_unique($legends)), 'legends are distinct');
        foreach (['ONCOLOGY', 'COB', 'PRE_POST', 'WORK_INJURY', 'PERSONAL_ACCIDENT', 'SOC_OUTPATIENT'] as $type) {
            $this->assertArrayHasKey($type, $union, $type . ' has a group that shows for it');
        }
        $empty = array_filter($groups, static fn (DOMElement $g): bool => trim($g->getAttribute('data-claim-types')) === '');
        $this->assertLessThanOrEqual(1, count($empty), 'only the General group (always shown) may have an empty list');
    }

    #[Test]
    public function everyVisibleStringGoesThroughTheTranslationFilterExceptRawCodes(): void
    {
        $html = self::render();
        $xp = self::dom($html);

        $bare = [];
        foreach (self::elements($xp, '//*[@id="omnisyn-toolbar"]//text()/..') as $element) {
            if (in_array($element->tagName, ['script', 'style'], true)) {
                continue;
            }
            foreach ($element->childNodes as $child) {
                if ($child->nodeType !== XML_TEXT_NODE) {
                    continue;
                }
                $text = self::text($child);
                if ($text === '' || str_contains($text, '[[T:')) {
                    continue;
                }
                if ($element->tagName === 'option' && preg_match('/^[A-Z][A-Z0-9_]*$/', $text) === 1) {
                    continue;
                }
                $bare[] = '<' . $element->tagName . '> ' . $text;
            }
        }
        $this->assertSame([], $bare, 'every shown word is translated, enum codes are shown as the raw code');

        foreach (self::elements($xp, '//button') as $button) {
            $named = self::text($button) !== '' || $button->getAttribute('aria-label') !== '';
            $this->assertTrue($named, 'a button has an accessible name');
            $this->assertSame('button', $button->getAttribute('type'), 'a button in the toolbar never submits the fee sheet');
        }
        foreach (self::elements($xp, '//*[@aria-label or @placeholder or @title]') as $element) {
            foreach (['aria-label', 'placeholder', 'title'] as $attribute) {
                if ($element->hasAttribute($attribute)) {
                    $this->assertStringContainsString('[[T:', $element->getAttribute($attribute), $attribute . ' goes through the translation filter');
                }
            }
        }
    }

    #[Test]
    public function theTriStateIsANativeSelectWithNotGivenYesAndNoInThatOrder(): void
    {
        $xp = self::dom(self::render());

        $tri = array_filter(self::elements($xp, '//select'), static function (DOMElement $s): bool {
            $values = [];
            foreach ($s->getElementsByTagName('option') as $option) {
                $values[] = $option->getAttribute('value');
            }
            return $values === ['', 'true', 'false'];
        });
        $this->assertGreaterThanOrEqual(5, count($tri), 'screening, exclusion, panel specialist, named doctor, enrolled clinic');
        foreach ($tri as $select) {
            $texts = [];
            foreach ($select->getElementsByTagName('option') as $option) {
                $texts[] = self::text($option);
            }
            $this->assertCount(3, $texts);
            foreach ($texts as $text) {
                $this->assertMatchesRegularExpression('/^\[\[T:.+\]\]$/', $text, 'tri-state words are translated');
            }
        }
    }

    #[Test]
    public function aHostileTranslatedStringIsEscapedEverywhereItIsShown(): void
    {
        $html = self::render(self::HOSTILE);

        $this->assertStringNotContainsString('<img src=x', $html, 'no raw markup from a translated string');
        $this->assertStringNotContainsString('onerror=alert(1)>', $html);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html, 'the hostile string is present, escaped');
        $xp = self::dom($html);
        foreach (self::elements($xp, '//*[@id="omnisyn-toolbar"]//*') as $element) {
            $this->assertNotContains(strtolower($element->tagName), ['img', 'script', 'iframe', 'svg'], 'no element was injected');
            foreach ($element->attributes ?? [] as $attribute) {
                $this->assertFalse(str_starts_with(strtolower($attribute->nodeName), 'on'), 'no event handler attribute: ' . $attribute->nodeName);
            }
        }
    }

    #[Test]
    public function theToolbarTemplateNeverBypassesEscaping(): void
    {
        $path = TwigFactory::templatesDir() . '/omnisyn/toolbar.html.twig';
        $source = (string) file_get_contents($path);

        $this->assertDoesNotMatchRegularExpression('/\|\s*raw\b/', $source, 'no |raw filter');
        $this->assertDoesNotMatchRegularExpression('/\{%-?\s*autoescape\s+(false|"false"|\'false\')/', $source);
    }
}
