<?php

/**
 * Plan omnisyn-print-token, criteria 7, 10 and 12: the Twig template renders the token once, escaped, with and without
 * a name; everything except the For paragraph and the token paragraph is byte-compatible with the template as it was
 * before the change (recorded in fixtures/); the print stylesheet styles the token and never hides it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\AcceptancePrintToken;

require_once dirname(__DIR__, 2) . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Web\PrintViewModel;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\PanelDom;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\TwigFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Twig\Loader\FilesystemLoader;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class PrintTokenTemplateTest extends TestCase
{
    private const TOKEN = 'OEMR-0123456789abcdef01234567';

    private static function view(?string $name, string $token = self::TOKEN, ?string $claimType = null): PrintViewModel
    {
        return new PrintViewModel(
            'Raffles Oncology Clinic',
            '1 Orchard Road, Singapore',
            '+65 6000 0000',
            'CLM-EST-42',
            '15',
            'December',
            '2026',
            $name,
            $token,
            $claimType,
            3500,
            0,
            PrintViewModel::SENTENCE_OWING,
            [['description' => 'TOSP 1B Infusion', 'fee' => '3500']],
            true,
            [
                ['label' => 'Your employer’s plan', 'subline' => 'Employer benefit', 'amount' => 2000, 'amountText' => '2000'],
                ['label' => 'Government assistance', 'subline' => '', 'amount' => 1120, 'amountText' => '1120'],
            ],
            '3500',
            '0',
        );
    }

    private static function render(string $template, PrintViewModel $view): string
    {
        $twig = TwigFactory::create();
        $loader = $twig->getLoader();
        self::assertInstanceOf(FilesystemLoader::class, $loader);
        if (!in_array(__DIR__ . '/fixtures', $loader->getPaths('omnisynprev'), true)) {
            $loader->addPath(__DIR__ . '/fixtures', 'omnisynprev');
        }
        return $twig->render($template, ['view' => $view, 'stylesheetUrl' => '/css/omnisyn-print.css']);
    }

    private static function current(PrintViewModel $view): string
    {
        return self::render('omnisyn/patient_estimate.html.twig', $view);
    }

    private static function before(PrintViewModel $view): string
    {
        return self::render('@omnisynprev/patient_estimate_before.html.twig.txt', $view);
    }

    // ---- criterion 7

    /**
     * @return iterable<string, array{?string, ?string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function nameAndClaimTypeProvider(): iterable
    {
        yield 'name' => ['Tan Siew Lan', null];
        yield 'name and claim type' => ['Tan Siew Lan', 'ONCOLOGY'];
        yield 'no name' => [null, null];
        yield 'no name, claim type' => [null, 'ONCOLOGY'];
    }

    #[Test]
    #[DataProvider('nameAndClaimTypeProvider')]
    public function theKnownTokenIsInOneCodeElementOnceWithAndWithoutAName(?string $name, ?string $claimType): void
    {
        $html = self::current(self::view($name, self::TOKEN, $claimType));

        $elements = PanelDom::byClass($html, 'omnisyn-est-token-value');
        $this->assertCount(1, $elements);
        $this->assertSame('code', $elements[0]->tagName);
        $this->assertSame(self::TOKEN, $elements[0]->textContent);
        $this->assertSame(1, substr_count($html, self::TOKEN));
        $this->assertSame('Patient token', PanelDom::nodeText(PanelDom::byClass($html, 'omnisyn-est-token-label')[0]));
    }

    #[Test]
    public function aTokenWithMarkupCharactersIsEscaped(): void
    {
        $hostile = 'OEMR-<b>&"x\'';
        $html = self::current(self::view(null, $hostile));

        $this->assertStringNotContainsString('<b>', $html);
        $this->assertStringNotContainsString($hostile, $html);
        $this->assertSame(1, substr_count($html, 'OEMR-&lt;b&gt;&amp;'));
        $elements = PanelDom::byClass($html, 'omnisyn-est-token-value');
        $this->assertCount(1, $elements);
        $this->assertSame($hostile, $elements[0]->textContent, 'the browser reads back the exact value');
    }

    // ---- criterion 10

    /**
     * The document with the two changed paragraphs removed and blank lines dropped.
     */
    private static function stripped(string $html): string
    {
        $html = (string) preg_replace('#<p class="omnisyn-est-(for|token)">.*?</p>#s', '', $html);
        $html = (string) preg_replace('/^[ \t]+|[ \t]+$/m', '', $html);
        return (string) preg_replace('/\n+/', "\n", $html);
    }

    #[Test]
    #[DataProvider('nameAndClaimTypeProvider')]
    public function everythingExceptTheForAndTokenParagraphsIsByteCompatibleWithTheTemplateBeforeTheChange(?string $name, ?string $claimType): void
    {
        $view = self::view($name, self::TOKEN, $claimType);
        $old = self::before($view);
        $new = self::current($view);

        $this->assertNotSame($old, $new);
        $this->assertStringContainsString('<p class="omnisyn-est-for">', $old);
        $this->assertSame(self::stripped($old), self::stripped($new));
        $this->assertStringContainsString('omnisyn-est-token', $new);
        $this->assertStringNotContainsString('omnisyn-est-token', $old);
    }

    #[Test]
    public function theForParagraphChangedOnlyWhereTheTokenUsedToBe(): void
    {
        $named = self::view('Tan Siew Lan', self::TOKEN, 'ONCOLOGY');
        $this->assertSame(
            PanelDom::nodeText(PanelDom::byClass(self::before($named), 'omnisyn-est-for')[0]),
            PanelDom::nodeText(PanelDom::byClass(self::current($named), 'omnisyn-est-for')[0]),
            'with a name the For line reads as before',
        );
        $this->assertStringStartsWith('For Tan Siew Lan · ', PanelDom::nodeText(PanelDom::byClass(self::current($named), 'omnisyn-est-for')[0]));

        $anonymous = self::view(null);
        $this->assertSame('For ' . self::TOKEN, PanelDom::nodeText(PanelDom::byClass(self::before($anonymous), 'omnisyn-est-for')[0]), 'the recorded old template put the token here');
        $this->assertSame([], PanelDom::byClass(self::current($anonymous), 'omnisyn-est-for'));
    }

    // ---- criterion 12

    private static function css(): string
    {
        $css = file_get_contents(PanelDom::moduleDir() . '/public/css/omnisyn-print.css');
        self::assertIsString($css);
        return $css;
    }

    #[Test]
    public function theStylesheetGivesTheTokenValueAMonospaceFontFamily(): void
    {
        $rules = PanelDom::cssRules(self::css());
        $family = PanelDom::declaration($rules, '.omnisyn-est-token-value', 'font-family');

        $this->assertNotNull($family);
        $this->assertMatchesRegularExpression('/monospace/i', $family);
    }

    #[Test]
    public function noTokenSelectorIsHiddenInAnyContextIncludingPrint(): void
    {
        $seen = 0;
        foreach (PanelDom::cssRules(self::css()) as $rule) {
            if (!str_contains($rule['selector'], 'omnisyn-est-token')) {
                continue;
            }
            $seen++;
            $body = strtolower((string) preg_replace('/\s+/', '', $rule['body']));
            $this->assertStringNotContainsString('display:none', $body, $rule['selector']);
            $this->assertStringNotContainsString('visibility:hidden', $body, $rule['selector']);
            $this->assertStringNotContainsString('opacity:0;', $body . ';', $rule['selector']);
        }
        $this->assertGreaterThanOrEqual(2, $seen, 'the token box and value are styled');
    }
}
