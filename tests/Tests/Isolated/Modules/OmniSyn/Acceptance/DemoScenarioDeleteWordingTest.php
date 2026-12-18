<?php

/**
 * Plan fee-sheet-scenario-check-reliable, criterion A (text half): the confirm texts of the scenario dropdown tell the
 * clerk that saved lines outside the scenario are marked for deletion and removed on Save, and the toolbar carries the
 * busy text. The wording is checked by the words that carry the warning, not by a whole sentence.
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
use OpenEMR\Modules\OmniSyn\Web\ResultPresenter;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Demo\CollectingLogger;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ToolbarTwig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class DemoScenarioDeleteWordingTest extends TestCase
{
    private const FILE = __DIR__ . '/../../../../../../interface/modules/custom_modules/oe-module-omnisyn/data/demo_scenarios.json';

    private static function toolbar(): DOMDocument
    {
        $scenarios = DemoScenarios::fromFile(self::FILE, new CollectingLogger())->forPatient('SYN-P01');
        self::assertNotSame([], $scenarios, 'the toolbar needs at least one scenario to render the dropdown');
        $html = (new ResultPresenter(ToolbarTwig::env()))->toolbar($scenarios);
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
        libxml_clear_errors();
        return $dom;
    }

    private static function attribute(DOMDocument $dom, string $xpath, string $name): string
    {
        $nodes = (new DOMXPath($dom))->query($xpath);
        self::assertNotFalse($nodes);
        self::assertSame(1, $nodes->length, 'exactly one element matches ' . $xpath);
        $node = $nodes->item(0);
        self::assertInstanceOf(DOMElement::class, $node);
        self::assertTrue($node->hasAttribute($name), $name . ' is missing');
        return $node->getAttribute($name);
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function confirmAttributeProvider(): array
    {
        return [
            'add lines' => ['data-msg-confirm'],
            'fill only' => ['data-msg-confirm-fill'],
            'no storage' => ['data-msg-confirm-nostore'],
        ];
    }

    #[Test]
    #[DataProvider('confirmAttributeProvider')]
    public function confirmTextSaysSavedOtherLinesAreMarkedForDeletionAndRemovedOnSave(string $attribute): void
    {
        $text = self::attribute(self::toolbar(), '//select[@id="omnisyn-demo-scenario"]', $attribute);

        $this->assertStringContainsStringIgnoringCase('delet', $text);
        $this->assertStringContainsStringIgnoringCase('delete', $text);
        $this->assertStringContainsStringIgnoringCase('Save', $text);
        $this->assertStringContainsStringIgnoringCase('marked', $text);
    }

    #[Test]
    public function toolbarCarriesTheBusyText(): void
    {
        $text = self::attribute(self::toolbar(), '//*[@id="omnisyn-toolbar"]', 'data-msg-scenario-busy');

        $this->assertNotSame('', trim($text));
        $this->assertStringContainsString('Adding scenario lines', $text);
    }
}
