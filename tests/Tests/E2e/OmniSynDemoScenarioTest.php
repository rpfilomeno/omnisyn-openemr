<?php

/**
 * Plan fee-sheet-scenario-dropdown, criteria 6 to 9, 12 and 13, in a browser. NOT RUNNABLE without the walkthrough stack
 * (OMNISYN_SEED_DEMO=1, demo_clerk, SYN-P01 with a New Encounter). Written, never run.
 *
 * Set OMNISYN_E2E_FEE_SHEET_URL to the full fee sheet URL of an open encounter of SYN-P01.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\E2e;

use Facebook\WebDriver\WebDriverBy;
use Facebook\WebDriver\WebDriverSelect;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Panther\Client;

#[Group('e2e')]
#[Group('omnisyn-e2e')]
final class OmniSynDemoScenarioTest extends TestCase
{
    private static function client(): Client
    {
        $url = getenv('OMNISYN_E2E_FEE_SHEET_URL');
        self::assertIsString($url);
        $c = Client::createSeleniumClient('http://selenium:4444/wd/hub', null, 'http://openemr');
        $c->request('GET', $url);
        return $c;
    }

    private static function pick(Client $c, string $option): void
    {
        $c->executeScript('window.confirm = function () { return true; };');
        (new WebDriverSelect($c->findElement(WebDriverBy::id('omnisyn-demo-scenario'))))->selectByVisibleText($option);
        $c->wait(15)->until(static fn (): bool => $c->executeScript('return document.readyState') === 'complete');
    }

    #[Test]
    public function s01FillsLineCareSettingAndGrossOnly(): void
    {
        $c = self::client();
        self::pick($c, 'S01: cleared with no corrections');
        $this->assertStringContainsString('SA710B', $c->getPageSource());
        $this->assertSame('DAY_SURGERY', $c->findElement(WebDriverBy::id('omnisyn-care-setting'))->getAttribute('value'));
        $this->assertSame('2200', $c->findElement(WebDriverBy::id('omnisyn-gross'))->getAttribute('value'));
        $this->assertSame('', $c->findElement(WebDriverBy::id('omnisyn-claim-type'))->getAttribute('value'));
        $c->quit();
    }

    #[Test]
    public function applyingTwiceLeavesOneRowPerCodeAndReloadDoesNotRefill(): void
    {
        $c = self::client();
        self::pick($c, 'S01: cleared with no corrections');
        self::pick($c, 'S01: cleared with no corrections');
        $this->assertSame(1, substr_count($c->getPageSource(), 'value="SA710B"'));
        $c->reload();
        $c->reload();
        $this->assertSame('', $c->findElement(WebDriverBy::id('omnisyn-gross'))->getAttribute('value'));
        $c->quit();
    }
}
