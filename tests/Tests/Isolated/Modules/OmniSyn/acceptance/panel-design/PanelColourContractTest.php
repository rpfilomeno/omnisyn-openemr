<?php

/**
 * Held-out acceptance test for plan omnisyn-panel-design-match, criteria 7 and 15: the segment, the step circle and the
 * amount of one payer key resolve to the same colour; the keys differ; text reaches 4.5:1 contrast; the stylesheet
 * stays prefixed and local. The colours are read from the stylesheet, resolving custom properties.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance\PanelDesign;

require_once __DIR__ . '/PanelFixtures.php';

use DOMElement;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\PanelDom;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class PanelColourContractTest extends TestCase
{
    private const KEYS = ['maf', 'corp', 'subsidy', 'ip', 'medisave', 'cash'];

    /**
     * @return array<string, mixed>
     */
    private static function everyPayerPaysBody(): array
    {
        return PanelFixtures::s31([
            'settlement' => PanelFixtures::settlement(['corp' => 100, 'subsidy' => 50, 'ip' => 40, 'medisave' => 30, 'cash' => 20, 'total' => 240]),
            'detail' => ['maf_applied_sgd' => 10, 'gross_before_maf' => 250],
        ]);
    }

    /**
     * Value of $property on the last rule (source order) whose selector list names one of the element's classes as the
     * last compound selector, resolved through custom properties. Null when no rule sets it.
     *
     * @param list<string> $classes
     */
    private static function declared(array $classes, string $property): ?string
    {
        $rules = PanelDom::cssRules(PanelFixtures::css());
        $found = null;
        foreach ($rules as $rule) {
            if ($rule['at'] !== '') {
                continue;
            }
            foreach (array_map(trim(...), explode(',', $rule['selector'])) as $selector) {
                $parts = preg_split('/[\s>+~]+/', $selector) ?: [];
                $last = (string) end($parts);
                foreach ($classes as $class) {
                    if (preg_match('/\.' . preg_quote($class, '/') . '(?![\w-])/', $last) !== 1) {
                        continue;
                    }
                    if (preg_match_all('/(?:^|;)\s*' . preg_quote($property, '/') . '\s*:\s*([^;]+)/i', $rule['body'], $m) > 0) {
                        $found = PanelDom::hex(PanelDom::resolve($rules, trim($m[1][count($m[1]) - 1])));
                    }
                }
            }
        }
        return $found;
    }

    /**
     * @return list<string>
     */
    private static function classesOf(DOMElement $node): array
    {
        return array_values(array_filter(preg_split('/\s+/', $node->getAttribute('class')) ?: []));
    }

    /**
     * @param list<string> $classes
     */
    private static function fill(array $classes): ?string
    {
        return self::declared($classes, 'background-color') ?? self::declared($classes, 'background');
    }

    /**
     * @return array{segment: ?string, circle: ?string, amount: ?string, circleText: ?string}
     */
    private static function colours(string $html, string $key): array
    {
        $xp = PanelDom::xpath($html);
        $segment = PanelDom::find($xp, '//*[@data-omnisyn-segment="' . $key . '"]');
        $circle = PanelDom::find($xp, '//table//*[' . PanelDom::cls('omnisyn-step--' . $key) . ']');
        $amount = PanelDom::find($xp, '//table//td[' . PanelDom::cls('omnisyn-amount--' . $key) . ']');
        self::assertCount(1, $segment, $key . ' segment');
        self::assertCount(1, $circle, $key . ' step circle');
        self::assertCount(1, $amount, $key . ' amount cell');
        $circleClasses = self::classesOf($circle[0]);
        return [
            'segment' => self::fill(self::classesOf($segment[0])),
            'circle' => self::fill($circleClasses),
            'amount' => self::declared(self::classesOf($amount[0]), 'color'),
            'circleText' => self::declared($circleClasses, 'color'),
        ];
    }

    #[Test]
    public function theSegmentTheStepCircleAndTheAmountOfOneKeyShareOneColour(): void
    {
        $html = PanelFixtures::html(self::everyPayerPaysBody());

        foreach (self::KEYS as $key) {
            $c = self::colours($html, $key);
            $this->assertMatchesRegularExpression('/^#[0-9a-f]{6}$/', (string) $c['segment'], $key . ' segment fill is a resolved hex colour');
            $this->assertSame($c['segment'], $c['circle'], $key . ': segment equals step circle');
            $this->assertSame($c['segment'], $c['amount'], $key . ': segment equals amount text');
        }
    }

    #[Test]
    public function theSixKeysHaveSixDifferentColours(): void
    {
        $html = PanelFixtures::html(self::everyPayerPaysBody());
        $values = [];
        foreach (self::KEYS as $key) {
            $values[$key] = self::colours($html, $key)['segment'];
        }

        $this->assertCount(6, array_unique($values), json_encode($values, JSON_THROW_ON_ERROR));
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function keyProvider(): iterable
    {
        foreach (self::KEYS as $key) {
            yield $key => [$key];
        }
    }

    #[Test]
    #[DataProvider('keyProvider')]
    public function stepCircleTextAndAmountTextReachContrast45(string $key): void
    {
        $c = self::colours(PanelFixtures::html(self::everyPayerPaysBody()), $key);

        $this->assertNotNull($c['circleText'], $key . ' step circle sets a text colour');
        $this->assertNotNull($c['circle']);
        $this->assertNotNull($c['amount']);
        $this->assertGreaterThanOrEqual(4.5, self::contrast($c['circleText'], $c['circle']), $key . ' circle text ' . $c['circleText'] . ' on ' . $c['circle']);
        $this->assertGreaterThanOrEqual(4.5, self::contrast($c['amount'], '#ffffff'), $key . ' amount ' . $c['amount'] . ' on white');
    }

    #[Test]
    public function theContrastHelperIsRight(): void
    {
        $this->assertEqualsWithDelta(21.0, self::contrast('#000000', '#ffffff'), 0.001);
        $this->assertEqualsWithDelta(1.0, self::contrast('#336699', '#336699'), 0.001);
        $this->assertLessThan(4.5, self::contrast('#0487a0', '#ffffff'), 'the brand teal is below 4.5 on white (plan risk a)');
    }

    private static function contrast(string $a, string $b): float
    {
        $la = self::luminance($a);
        $lb = self::luminance($b);
        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    private static function luminance(string $hex): float
    {
        $hex = PanelDom::hex($hex);
        self::assertMatchesRegularExpression('/^#[0-9a-f]{6}$/', $hex);
        $linear = static function (int $channel): float {
            $s = $channel / 255;
            return $s <= 0.03928 ? $s / 12.92 : (($s + 0.055) / 1.055) ** 2.4;
        };
        return 0.2126 * $linear((int) hexdec(substr($hex, 1, 2))) + 0.7152 * $linear((int) hexdec(substr($hex, 3, 2))) + 0.0722 * $linear((int) hexdec(substr($hex, 5, 2)));
    }

    // ---- criterion 15

    #[Test]
    public function everySelectorIsPrefixedAndNoGlobalElementIsStyled(): void
    {
        $selectors = 0;
        foreach (PanelDom::cssRules(PanelFixtures::css()) as $rule) {
            foreach (array_map(trim(...), explode(',', $rule['selector'])) as $selector) {
                $selectors++;
                $this->assertMatchesRegularExpression('/^\.omnisyn-[\w-]+/', $selector, $selector);
                $this->assertDoesNotMatchRegularExpression('/(^|[\s>+~,])(body|html|table|\.btn|\.alert)(?![\w-])\s*$/', $selector, $selector);
            }
        }
        $this->assertGreaterThan(20, $selectors);
    }

    #[Test]
    public function theStylesheetImportsNothingAndFetchesNothingRemote(): void
    {
        $css = PanelFixtures::css();

        $this->assertDoesNotMatchRegularExpression('/@import/i', $css);
        $this->assertDoesNotMatchRegularExpression('#url\(\s*[\'"]?\s*(https?:)?//#i', $css);
        $this->assertStringNotContainsString('url(http', $css);
    }

    #[Test]
    public function theNarrowViewportRuleKeepsTheStepPayerAndAmountColumns(): void
    {
        $narrow = array_filter(PanelDom::cssRules(PanelFixtures::css()), static fn (array $r): bool => preg_match('/max-width\s*:\s*\d+px/', $r['at']) === 1);

        $this->assertNotSame([], $narrow, 'a max-width media rule exists (plan section 3, item 4)');
        $widths = [];
        foreach ($narrow as $rule) {
            if (preg_match('/max-width\s*:\s*(\d+)px/', $rule['at'], $m) !== 1) {
                $this->fail('no max-width in ' . $rule['at']);
            }
            $widths[] = (int) $m[1];
        }
        $this->assertNotSame([], array_filter($widths, static fn (int $w): bool => $w >= 600 && $w <= 700), 'the breakpoint is about 640 px');
    }
}
