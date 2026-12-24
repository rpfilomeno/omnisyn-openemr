<?php

/**
 * Plan omnisyn-saved-sheet-toolbar in a real browser: the OmniSyn toolbar of a saved fee sheet is refilled and
 * locked, of a saved sheet without a stored panel is half locked, of a new sheet is editable with the demo dropdown.
 *
 * NOT RUNNABLE without the walkthrough stack (OMNISYN_SEED_DEMO=1, OMNISYN_DEMO_LOGIN_PICKER=1, a reachable OmniSyn
 * API) and three prepared encounters of one patient. Fixtures, by encounter number:
 *   OMNISYN_E2E_ENCOUNTER_SAVED           billing lines saved (non-diagnosis, activity 1, fees summing to
 *                                         OMNISYN_E2E_EXPECT_GROSS) and an omnisyn_encounter_panel row with
 *                                         OMNISYN_E2E_EXPECT_CLAIM and OMNISYN_E2E_EXPECT_CARE.
 *   OMNISYN_E2E_ENCOUNTER_SAVED_NO_PANEL billing lines saved (same fee total) and no omnisyn_encounter_panel row.
 *   OMNISYN_E2E_ENCOUNTER_NEW             no billing lines at all (nothing saved).
 * Optional: OMNISYN_E2E_BASE_URL (default http://openemr), OMNISYN_E2E_USER (demo_clerk), OMNISYN_E2E_PASSWORD (demo),
 * OMNISYN_E2E_SELENIUM_URL (default http://selenium:4444/wd/hub).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\E2e;

use Facebook\WebDriver\Exception\WebDriverException;
use Facebook\WebDriver\WebDriverBy;
use Facebook\WebDriver\WebDriverElement;
use Facebook\WebDriver\WebDriverSelect;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresEnvironmentVariable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Panther\Client;

#[Group('e2e')]
#[Group('omnisyn-e2e')]
#[RequiresEnvironmentVariable('OMNISYN_E2E_PID')]
#[RequiresEnvironmentVariable('OMNISYN_E2E_ENCOUNTER_SAVED')]
#[RequiresEnvironmentVariable('OMNISYN_E2E_ENCOUNTER_SAVED_NO_PANEL')]
#[RequiresEnvironmentVariable('OMNISYN_E2E_ENCOUNTER_NEW')]
#[RequiresEnvironmentVariable('OMNISYN_E2E_EXPECT_CLAIM')]
#[RequiresEnvironmentVariable('OMNISYN_E2E_EXPECT_CARE')]
#[RequiresEnvironmentVariable('OMNISYN_E2E_EXPECT_GROSS')]
final class OmniSynSavedSheetToolbarTest extends TestCase
{
    private static function env(string $name, string $default = ''): string
    {
        $value = getenv($name);
        return is_string($value) && $value !== '' ? $value : $default;
    }

    private static function baseUrl(): string
    {
        return rtrim(self::env('OMNISYN_E2E_BASE_URL', 'http://openemr'), '/');
    }

    /**
     * Log in as the demo clerk through the demo login picker, select the patient and the encounter (both are session
     * scoped), open the fee sheet and wait for the server-rendered toolbar.
     */
    private static function openFeeSheet(string $encounter): Client
    {
        $base = self::baseUrl();
        $client = Client::createSeleniumClient(
            self::env('OMNISYN_E2E_SELENIUM_URL', 'http://selenium:4444/wd/hub'),
            null,
            $base,
        );
        try {
            $client->request('GET', $base . '/interface/login/login.php?site=default');
            $client->waitFor('#omnisyn-demo-login-select', 60);
            (new WebDriverSelect($client->findElement(WebDriverBy::id('omnisyn-demo-login-select'))))
                ->selectByValue(self::env('OMNISYN_E2E_USER', 'demo_clerk'));
            $client->findElement(WebDriverBy::id('clearPass'))->sendKeys(self::env('OMNISYN_E2E_PASSWORD', 'demo'));
            $client->findElement(WebDriverBy::id('login-button'))->click();
            $client->wait(60)->until(static fn (): bool => str_contains($client->getCurrentURL(), 'main.php'));

            $pid = self::env('OMNISYN_E2E_PID');
            $client->request('GET', $base . '/interface/patient_file/summary/demographics.php?set_pid=' . rawurlencode($pid));
            $client->request('GET', $base . '/interface/patient_file/encounter/encounter_top.php?set_encounter=' . rawurlencode($encounter));
            $client->request('GET', $base . '/interface/forms/fee_sheet/new.php');
            $client->waitFor('#omnisyn-toolbar', 60);
        } catch (\Throwable $e) {
            $client->quit();
            throw $e;
        }
        return $client;
    }

    private static function el(Client $client, string $css): WebDriverElement
    {
        return $client->findElement(WebDriverBy::cssSelector($css));
    }

    private static function has(Client $client, string $css): bool
    {
        return $client->findElements(WebDriverBy::cssSelector($css)) !== [];
    }

    private static function attr(Client $client, string $css, string $attribute): ?string
    {
        $value = self::el($client, $css)->getAttribute($attribute);
        return is_string($value) ? $value : null;
    }

    private static function value(Client $client, string $css): string
    {
        return (string) self::attr($client, $css, 'value');
    }

    private static function isLocked(Client $client, string $css, string $attribute): bool
    {
        // getAttribute returns "true" for a present boolean attribute and null when absent.
        return self::attr($client, $css, $attribute) === 'true';
    }

    /**
     * Try to change a control the way a clerk would; a locked control may refuse (WebDriver exception) or ignore it.
     */
    private static function tryToChange(Client $client): void
    {
        try {
            self::el($client, '.omnisyn-gross')->sendKeys('9');
        } catch (WebDriverException) {
            // not interactable: the control refused, which is the expected outcome for a locked field
        }
        foreach (['.omnisyn-claim-type', '.omnisyn-care-setting'] as $css) {
            try {
                (new WebDriverSelect(self::el($client, $css)))->selectByIndex(2);
            } catch (WebDriverException) {
                // disabled select refuses the selection
            }
        }
    }

    #[Test]
    public function savedSheetWithStoredPanelIsRefilledLockedAndChecksWithTheLockedValues(): void
    {
        $claim = self::env('OMNISYN_E2E_EXPECT_CLAIM');
        $care = self::env('OMNISYN_E2E_EXPECT_CARE');
        $gross = self::env('OMNISYN_E2E_EXPECT_GROSS');
        $client = self::openFeeSheet(self::env('OMNISYN_E2E_ENCOUNTER_SAVED'));
        try {
            $this->assertSame('1', self::attr($client, '#omnisyn-toolbar', 'data-saved'));
            $this->assertSame($claim, self::value($client, '.omnisyn-claim-type'));
            $this->assertSame($care, self::value($client, '.omnisyn-care-setting'));
            $this->assertTrue(self::isLocked($client, '.omnisyn-claim-type', 'disabled'), 'claim type is disabled');
            $this->assertTrue(self::isLocked($client, '.omnisyn-care-setting', 'disabled'), 'care setting is disabled');
            $this->assertSame($gross, self::value($client, '.omnisyn-gross'));
            $this->assertTrue(self::isLocked($client, '.omnisyn-gross', 'readonly'), 'gross is readonly');
            $this->assertFalse(self::has($client, '#omnisyn-demo-scenario'), 'no demo dropdown on a saved sheet');

            self::tryToChange($client);
            $this->assertSame($claim, self::value($client, '.omnisyn-claim-type'));
            $this->assertSame($care, self::value($client, '.omnisyn-care-setting'));
            $this->assertSame($gross, self::value($client, '.omnisyn-gross'));

            self::el($client, '.omnisyn-check-button')->click();
            $client->wait(90)->until(static fn (): bool => self::has($client, '.omnisyn-panel[data-omnisyn-state="checked"], .omnisyn-panel[data-omnisyn-state="skipped"]'));
            $state = self::attr($client, '.omnisyn-panel', 'data-omnisyn-state');
            $text = self::el($client, '.omnisyn-panel')->getText();
            $this->assertStringNotContainsString('SCHEMA_MISMATCH', $text);
            $this->assertSame('checked', $state, 'the check reached OmniSyn and returned a result; panel text: ' . $text);
            $status = self::attr($client, '.omnisyn-panel', 'data-omnisyn-status');
            $this->assertContains($status, ['CLEARED', 'ADVISORY', 'BLOCKED'], 'result status');
        } finally {
            $client->quit();
        }
    }

    #[Test]
    public function savedSheetWithoutStoredPanelLocksGrossAndLeavesBothSelectsEditableAndBlank(): void
    {
        $gross = self::env('OMNISYN_E2E_EXPECT_GROSS');
        $client = self::openFeeSheet(self::env('OMNISYN_E2E_ENCOUNTER_SAVED_NO_PANEL'));
        try {
            $this->assertSame('1', self::attr($client, '#omnisyn-toolbar', 'data-saved'));
            $this->assertSame($gross, self::value($client, '.omnisyn-gross'));
            $this->assertTrue(self::isLocked($client, '.omnisyn-gross', 'readonly'), 'gross is readonly');
            $this->assertSame('', self::value($client, '.omnisyn-claim-type'));
            $this->assertSame('', self::value($client, '.omnisyn-care-setting'));
            $this->assertFalse(self::isLocked($client, '.omnisyn-claim-type', 'disabled'), 'claim type is enabled');
            $this->assertFalse(self::isLocked($client, '.omnisyn-care-setting', 'disabled'), 'care setting is enabled');
            $this->assertFalse(self::has($client, '#omnisyn-demo-scenario'), 'no demo dropdown on a saved sheet');
        } finally {
            $client->quit();
        }
    }

    #[Test]
    public function newSheetIsEditableAndOffersTheDemoDropdown(): void
    {
        $client = self::openFeeSheet(self::env('OMNISYN_E2E_ENCOUNTER_NEW'));
        try {
            $this->assertNull(self::attr($client, '#omnisyn-toolbar', 'data-saved'));
            $this->assertTrue(self::has($client, '#omnisyn-demo-scenario'), 'demo dropdown present on a new sheet');
            $this->assertFalse(self::isLocked($client, '.omnisyn-claim-type', 'disabled'));
            $this->assertFalse(self::isLocked($client, '.omnisyn-care-setting', 'disabled'));
            $this->assertFalse(self::isLocked($client, '.omnisyn-gross', 'readonly'));
            $this->assertSame('', self::value($client, '.omnisyn-gross'));
            self::el($client, '.omnisyn-gross')->sendKeys('123');
            $this->assertSame('123', self::value($client, '.omnisyn-gross'));
            (new WebDriverSelect(self::el($client, '.omnisyn-claim-type')))->selectByIndex(1);
            $this->assertNotSame('', self::value($client, '.omnisyn-claim-type'));
        } finally {
            $client->quit();
        }
    }

    #[Test]
    public function newSheetCheckWithABlankGrossAsksForTheAmountAndDoesNotReachOmniSyn(): void
    {
        $client = self::openFeeSheet(self::env('OMNISYN_E2E_ENCOUNTER_NEW'));
        try {
            $this->assertSame('', self::value($client, '.omnisyn-gross'));
            // Index 1 is the first claim type, DAY_SURGERY; only ONCOLOGY and scheme CDL are exempt.
            (new WebDriverSelect(self::el($client, '.omnisyn-claim-type')))->selectByIndex(1);
            self::el($client, '.omnisyn-check-button')->click();
            $client->wait(30)->until(static fn (): bool => str_contains(self::el($client, '#omnisyn-status')->getText(), 'Enter the gross amount'));

            $this->assertSame('true', self::attr($client, '.omnisyn-gross', 'aria-invalid'));
            $this->assertFalse(self::has($client, '.omnisyn-panel[data-omnisyn-state="checked"]'), 'no result panel');
            $this->assertFalse(self::has($client, '.omnisyn-panel[data-omnisyn-state="skipped"]'), 'not an outage');
            $this->assertStringNotContainsString('not checked', self::el($client, '#omnisyn-status')->getText());
            $this->assertSame('Enter the gross amount', trim(self::el($client, '#omnisyn-status')->getText()));
        } finally {
            $client->quit();
        }
    }
}
