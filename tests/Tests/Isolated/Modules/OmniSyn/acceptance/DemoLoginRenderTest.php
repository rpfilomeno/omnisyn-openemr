<?php

/**
 * Plan omnisyn-demo-login-picker, criteria 7 to 9: the module template rendered over every stock login layout with
 * the core Twig environment (autoescape off, as in core).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance;

require_once dirname(__DIR__) . '/Support/autoload.php';

use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Modules\OmniSyn\Login\DemoLoginEntry;
use OpenEMR\Modules\OmniSyn\Login\DemoLoginView;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeDemoLoginUserProvider;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\TwigFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class DemoLoginRenderTest extends TestCase
{
    private const XSS = '"><script>alert(1)</script>';
    private const SCRIPT = '/openemr/interface/modules/custom_modules/oe-module-omnisyn/public/js/omnisyn-demo-login.js?v=abc';

    private static ?Environment $twig = null;

    private static function twig(): Environment
    {
        if (self::$twig === null) {
            $globals = OEGlobalsBag::getInstance();
            foreach (['OE_SITE_DIR' => '/var/www/sites/default', 'OE_SITE_WEBROOT' => '/sites/default'] as $key => $value) {
                if (!$globals->has($key)) {
                    $globals->set($key, $value);
                }
            }
            $twig = TwigFactory::create();
            $loader = $twig->getLoader();
            self::assertInstanceOf(FilesystemLoader::class, $loader);
            $loader->addPath(TwigFactory::templatesDir(), 'omnisyn');
            self::$twig = $twig;
        }
        return self::$twig;
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function layoutProvider(): array
    {
        return [
            'vertical band' => ['login/layouts/vertical_band.html.twig'],
            'vertical box' => ['login/layouts/vertical_box.html.twig'],
            'horizontal band' => ['login/horizontal_band.html.twig'],
            'horizontal box' => ['login/horizontal_box.html.twig'],
            'horizontal band left logo' => ['login/layouts/horizontal_band_left_logo.html.twig'],
            'horizontal band right logo' => ['login/layouts/horizontal_band_right_logo.html.twig'],
            'horizontal box left logo' => ['login/layouts/horizontal_box_left_logo.html.twig'],
            'horizontal box right logo' => ['login/layouts/horizontal_box_right_logo.html.twig'],
        ];
    }

    /**
     * @return array<string, mixed> the variables login.php passes, reduced to constants
     */
    private static function baseVariables(): array
    {
        return [
            'title' => 'OpenEMR Login',
            'displayLanguage' => false,
            'defaultLangID' => 1,
            'defaultLangName' => 'English',
            'languageList' => [],
            'relogin' => false,
            'loginFail' => false,
            'displayFacilities' => false,
            'facilityList' => [],
            'facilitySelected' => null,
            'displayGoogleSignin' => false,
            'googleSigninClientID' => '',
            'displaySmallLogo' => false,
            'smallLogoOne' => '',
            'smallLogoTwo' => '',
            'showTitleOnLogin' => true,
            'displayTagline' => false,
            'tagline' => '',
            'displayAck' => false,
            'hasSession' => true,
            'cookieText' => '"x=y"',
            'regConstants' => '{"webroot":"/openemr"}',
            'siteID' => 'default',
            'showLabels' => true,
            'displayPrimaryLogo' => false,
            'primaryLogo' => '',
            'primaryLogoWidth' => 100,
            'logoPosition' => 'left',
            'secondaryLogoWidth' => 100,
            'displaySecondaryLogo' => false,
            'secondaryLogo' => '',
            'secondaryLogoPosition' => 'left',
        ];
    }

    /**
     * @param list<DemoLoginEntry>|null $entries
     */
    private static function picked(string $layout, ?array $entries = null, bool $prefill = false, ?string $password = null, string $script = self::SCRIPT): string
    {
        $view = new DemoLoginView($entries ?? FakeDemoLoginUserProvider::catalogue(), $prefill, $password, $script);
        return self::twig()->render('@omnisyn/login/demo_picker.html.twig', self::baseVariables() + [
            'omnisynBaseLayout' => $layout,
            'omnisynDemoLogin' => $view,
        ]);
    }

    private static function stock(string $layout): string
    {
        return self::twig()->render($layout, self::baseVariables());
    }

    private static function form(string $html): string
    {
        self::assertSame(1, preg_match('/<form\b[^>]*\bid="login_form".*?<\/form>/s', $html, $m), 'the stock login form is present');
        return $m[0];
    }

    private static function withoutContainer(string $html): string
    {
        return (string) preg_replace('/\s*<div id="omnisyn-demo-login".*?<\/script>\s*<\/div>/s', '', $html, -1, $count);
    }

    #[Test]
    #[DataProvider('layoutProvider')]
    public function theStockPageIsKeptAndOneContainerWithOneNamelessSelectIsAdded(string $layout): void
    {
        $stock = self::stock($layout);
        $page = self::picked($layout);
        $this->assertSame(1, substr_count($page, 'id="omnisyn-demo-login"'));
        $this->assertSame(1, preg_match_all('/<select\b/i', self::container($page)));
        $this->assertSame(1, preg_match('/<select\b([^>]*)>/i', self::container($page), $select));
        $this->assertDoesNotMatchRegularExpression('/\bname\s*=/i', $select[1], 'the select has no name');
        // blank first option, then one per entry in order
        $this->assertSame(1, preg_match('/<select\b[^>]*>(.*?)<\/select>/s', $page, $body));
        preg_match_all('/<option\b([^>]*)>(.*?)<\/option>/s', $body[1], $options, PREG_SET_ORDER);
        $this->assertCount(4, $options);
        $this->assertMatchesRegularExpression('/value=["\']["\']/', $options[0][1]);
        $this->assertSame('', trim($options[0][2]));
        $expected = [['demo_clerk', 'Demo Clerk'], ['demo_doctor', 'Demo Doctor'], ['demo_billing', 'Demo Billing']];
        foreach ($expected as $n => [$username, $label]) {
            $this->assertMatchesRegularExpression('/value=["\']' . $username . '["\']/', $options[$n + 1][1]);
            $this->assertSame($label, trim($options[$n + 1][2]));
        }
        // the core markup is unchanged
        $this->assertSame(self::form($stock), self::form($page), 'the login form is byte-identical');
        $this->assertSame(1, substr_count($page, 'id="authUser"'));
        $this->assertSame(1, substr_count($page, 'id="clearPass"'));
        $this->assertSame(preg_replace('/\s+/', ' ', $stock), preg_replace('/\s+/', ' ', self::withoutContainer($page)), 'everything outside the container is the stock page');
        $this->assertSame(substr_count($stock, '<script'), substr_count($page, '<script') - 1, 'exactly one script element is added');
        $this->assertSame(1, substr_count($page, 'omnisyn-demo-login.js'));
    }

    private static function container(string $html): string
    {
        self::assertSame(1, preg_match('/<div id="omnisyn-demo-login".*?<\/script>\s*<\/div>/s', $html, $m), 'the container is present');
        return $m[0];
    }

    #[Test]
    #[DataProvider('layoutProvider')]
    public function theContainerIsInsideTheBodyAfterTheStockContent(string $layout): void
    {
        $page = self::picked($layout);
        $container = (int) strpos($page, 'id="omnisyn-demo-login"');
        $this->assertGreaterThan((int) strpos($page, 'id="login_form"'), $container);
        $this->assertLessThan((int) strrpos($page, '</body>'), $container);
    }

    #[Test]
    public function theAddedScriptElementHasASourceAndNoBody(): void
    {
        $container = self::container(self::picked('login/layouts/vertical_band.html.twig'));
        $this->assertSame(1, preg_match_all('/<script\b/i', $container));
        $this->assertSame(1, preg_match('/<script\b[^>]*\bsrc="' . preg_quote(self::SCRIPT, '/') . '"[^>]*><\/script>/', $container));
    }

    #[Test]
    public function theUsernameOnlyPageNeverContainsAPassword(): void
    {
        $page = self::picked('login/layouts/vertical_band.html.twig', null, false, null);
        $this->assertStringNotContainsString('data-password', $page);
        $this->assertStringNotContainsString('data-prefill', $page);
        $this->assertStringNotContainsString('publishes the demo password', $page);
        $this->assertSame(1, preg_match('/role="note"/', $page), 'a visible note is present');
        $this->assertStringContainsString('Demo accounts', $page);
    }

    #[Test]
    public function thePrefillPageCarriesThePasswordExactlyOnceInAnAttributeAndAWarning(): void
    {
        $password = 'Zx9-distinct-pw';
        $page = self::picked('login/layouts/vertical_band.html.twig', null, true, $password);
        $this->assertSame(1, substr_count($page, $password));
        $this->assertSame(1, preg_match('/<div id="omnisyn-demo-login"[^>]*\bdata-password="' . preg_quote($password, '/') . '"/', $page));
        $this->assertMatchesRegularExpression('/publishes the demo password/i', self::container($page));
        $this->assertMatchesRegularExpression('/role="note"/', $page);
    }

    #[Test]
    #[DataProvider('layoutProvider')]
    public function hostileValuesAreEscapedInAttributeAndTextPositions(string $layout): void
    {
        $stock = self::stock($layout);
        $hostile = [new DemoLoginEntry(self::XSS, self::XSS)];
        $page = self::picked($layout, $hostile, true, self::XSS, '/p.js?v=' . self::XSS);
        $container = self::container($page);
        $this->assertStringNotContainsString(self::XSS, $container);
        $this->assertStringNotContainsString('<script>alert(1)', $page);
        $this->assertStringNotContainsString('"><script>', $container);
        $this->assertStringContainsString('&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;', $container);
        $this->assertSame(substr_count($stock, '<script') + 1, substr_count($page, '<script'), 'no script other than the module tag and the stock ones');
        // one username value, one password attribute, one src: still a single container and a single select
        $this->assertSame(1, substr_count($page, 'id="omnisyn-demo-login"'));
        $this->assertSame(1, preg_match_all('/<option\b/', $container) - 1);
    }

    #[Test]
    public function aSingleQuoteAndAnAmpersandCannotBreakOutOfTheAttributes(): void
    {
        $nasty = "x' onfocus='alert(1)&\"";
        $page = self::picked('login/layouts/vertical_band.html.twig', [new DemoLoginEntry($nasty, $nasty)], true, $nasty);
        $container = self::container($page);
        $this->assertSame(1, preg_match('/data-password="([^"]*)"/', $container, $password));
        preg_match_all('/<option value="([^"]*)"/', $container, $values);
        $this->assertCount(2, $values[1]);
        foreach ([$password[1], $values[1][1]] as $attribute) {
            $this->assertStringNotContainsString("'", $attribute, 'a raw single quote in an attribute value');
            $this->assertStringContainsString('&#039;', $attribute);
            $this->assertStringContainsString('&amp;', $attribute);
            $this->assertStringContainsString('&quot;', $attribute);
        }
        $dom = new \DOMDocument();
        $dom->loadHTML('<html><body>' . $container . '</body></html>', LIBXML_NOERROR);
        foreach ((new \DOMXPath($dom))->query('//*') ?: [] as $element) {
            $this->assertInstanceOf(\DOMElement::class, $element);
            foreach ($element->attributes ?? [] as $attribute) {
                $this->assertDoesNotMatchRegularExpression('/^on/i', $attribute->name, 'an event handler attribute was injected');
            }
        }
        $this->assertSame($nasty, $dom->getElementById('omnisyn-demo-login')?->getAttribute('data-password'), 'the value round trips through the attribute');
    }
}
