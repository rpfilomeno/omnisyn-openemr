<?php

/**
 * Plan omnisyn-reset-demo-button, criteria 2 to 5: the endpoint checks in order, and the settings page shows the form
 * only when the mode is On and the gate allows it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance;

require_once dirname(__DIR__) . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Provision\DemoResetMode;
use OpenEMR\Modules\OmniSyn\Provision\DemoResetOutcome;
use OpenEMR\Modules\OmniSyn\Provision\DemoResetRefusal;
use OpenEMR\Modules\OmniSyn\Provision\DemoResetResult;
use OpenEMR\Modules\OmniSyn\Web\DemoResetController;
use OpenEMR\Modules\OmniSyn\Web\SessionUser;
use OpenEMR\Modules\OmniSyn\Web\SettingsController;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeAccessGate;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeResetRunner;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\InMemoryOutboxRepository;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\InMemorySettingsRepository;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\SpyLogger;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\StubTwig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class DemoResetControllerTest extends TestCase
{
    private FakeAccessGate $gate;
    private FakeResetRunner $runner;
    private SpyLogger $logger;

    protected function setUp(): void
    {
        $this->gate = new FakeAccessGate();
        $this->gate->user = new SessionUser(1, 'admin');
        $this->runner = new FakeResetRunner();
        $this->logger = new SpyLogger();
    }

    private function controller(DemoResetMode $mode = DemoResetMode::On, bool $startupFailed = false): DemoResetController
    {
        return new DemoResetController($this->gate, $this->runner, $mode, StubTwig::create(), $this->logger, $startupFailed);
    }

    /**
     * @param array<string, string> $fields
     */
    private static function post(array $fields = ['csrf_token_form' => 'csrf-ok', 'confirm' => 'RESET DEMO']): Request
    {
        return Request::create('/reset_demo.php', 'POST', $fields);
    }

    private function assertNoDetail(Response $response): void
    {
        $body = (string) $response->getContent();
        foreach (['SQLSTATE', 'secret', '/var/www', '.php:', 'Exception', 'Stack trace', 'Synthetic', 'SYN-P', '$2y$'] as $needle) {
            $this->assertStringNotContainsString($needle, $body, 'the page contains ' . $needle);
        }
    }

    #[Test]
    public function theConfirmationPhraseIsExactlyResetDemo(): void
    {
        $response = $this->controller()->handle(self::post(['csrf_token_form' => 'csrf-ok', 'confirm' => 'RESET DEMO']));

        $this->assertSame(200, $response->getStatusCode(), 'the literal phrase is accepted');
        $this->assertCount(1, $this->runner->calls);
        $this->assertStringContainsString('RESET DEMO', (string) $this->settings(DemoResetMode::On)->handle(Request::create('/settings.php', 'GET'))->getContent(), 'the label says what to type');
    }

    #[Test]
    public function aUserWhoMayNotManageGetsTheDeniedPageAndTheServiceIsNeverCalled(): void
    {
        $this->gate->mayManage = false;

        foreach ([self::post(), Request::create('/reset_demo.php', 'GET')] as $request) {
            $response = $this->controller()->handle($request);
            $this->assertSame(403, $response->getStatusCode());
            $this->assertStringContainsString('Not authorized', (string) $response->getContent());
        }
        $this->assertSame([], $this->runner->calls);
        $this->assertSame([], $this->gate->tokensChecked, 'the token is not even looked at');
    }

    #[Test]
    public function theAclCheckComesBeforeEveryOtherCheck(): void
    {
        $this->gate->mayManage = false;

        $response = $this->controller(DemoResetMode::Off)->handle(Request::create('/reset_demo.php', 'GET'));

        $this->assertSame(403, $response->getStatusCode(), 'not 405 and not 404');
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function nonPostProvider(): array
    {
        return ['GET' => ['GET'], 'HEAD' => ['HEAD'], 'PUT' => ['PUT'], 'DELETE' => ['DELETE'], 'PATCH' => ['PATCH'], 'OPTIONS' => ['OPTIONS']];
    }

    #[Test]
    #[DataProvider('nonPostProvider')]
    public function anyMethodButPostGets405WithAllowPostAndNothingIsReadOrDone(string $method): void
    {
        $query = ['csrf_token_form' => 'csrf-ok', 'confirm' => 'RESET DEMO'];

        $response = $this->controller()->handle(Request::create('/reset_demo.php', $method, $query));

        $this->assertSame(405, $response->getStatusCode());
        $this->assertSame('POST', $response->headers->get('Allow'));
        $this->assertSame([], $this->runner->calls);
        $this->assertSame([], $this->gate->tokensChecked);
    }

    #[Test]
    public function withTheModeOffAPostGets404AndTheServiceIsNeverCalled(): void
    {
        $response = $this->controller(DemoResetMode::Off)->handle(self::post());

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame([], $this->runner->calls);
        $this->assertSame([], $this->gate->tokensChecked);
    }

    /**
     * @return array<string, array{array<string, string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function badTokenProvider(): array
    {
        return [
            'missing' => [['confirm' => 'RESET DEMO']],
            'empty' => [['csrf_token_form' => '', 'confirm' => 'RESET DEMO']],
            'wrong' => [['csrf_token_form' => 'forged', 'confirm' => 'RESET DEMO']],
            'token in an array' => [['csrf_token_form' => 'csrf-ok ', 'confirm' => 'RESET DEMO']],
        ];
    }

    /**
     * @param array<string, string> $fields
     */
    #[Test]
    #[DataProvider('badTokenProvider')]
    public function aMissingEmptyOrWrongCsrfTokenIsForbiddenAndTheServiceIsNeverCalled(array $fields): void
    {
        $response = $this->controller()->handle(self::post($fields));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertStringContainsString('Not authorized', (string) $response->getContent());
        $this->assertSame([], $this->runner->calls);
    }

    /**
     * @return array<string, array{array<string, string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function badConfirmProvider(): array
    {
        return [
            'missing' => [['csrf_token_form' => 'csrf-ok']],
            'empty' => [['csrf_token_form' => 'csrf-ok', 'confirm' => '']],
            'lower case' => [['csrf_token_form' => 'csrf-ok', 'confirm' => 'reset demo']],
            'leading space' => [['csrf_token_form' => 'csrf-ok', 'confirm' => ' RESET DEMO']],
            'trailing space' => [['csrf_token_form' => 'csrf-ok', 'confirm' => 'RESET DEMO ']],
            'trailing newline' => [['csrf_token_form' => 'csrf-ok', 'confirm' => "RESET DEMO\n"]],
            'other text' => [['csrf_token_form' => 'csrf-ok', 'confirm' => 'wrong']],
            'one word' => [['csrf_token_form' => 'csrf-ok', 'confirm' => 'RESET']],
        ];
    }

    /**
     * @param array<string, string> $fields
     */
    #[Test]
    #[DataProvider('badConfirmProvider')]
    public function aMissingOrDifferentConfirmationGets422AndTheServiceIsNeverCalled(array $fields): void
    {
        $response = $this->controller()->handle(self::post($fields));

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame([], $this->runner->calls);
        $this->assertStringContainsString('name="confirm"', (string) $response->getContent(), 'the form is shown again');
        $this->assertStringContainsString('name="csrf_token_form" value="csrf-ok"', (string) $response->getContent());
    }

    #[Test]
    public function theCsrfCheckComesBeforeTheConfirmationCheck(): void
    {
        $response = $this->controller()->handle(self::post(['csrf_token_form' => 'forged', 'confirm' => 'wrong']));

        $this->assertSame(403, $response->getStatusCode());
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function demoUserProvider(): array
    {
        return ['clerk' => ['demo_clerk'], 'doctor' => ['demo_doctor'], 'billing' => ['demo_billing']];
    }

    #[Test]
    #[DataProvider('demoUserProvider')]
    public function aSessionOfADemoCatalogueUserGets409AndTheServiceIsNeverCalled(string $username): void
    {
        $this->gate->user = new SessionUser(9, $username);

        $response = $this->controller()->handle(self::post());

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame([], $this->runner->calls);
        $this->assertNoDetail($response);
    }

    #[Test]
    public function anotherAdminWhoseNameResemblesADemoNameIsNotRefused(): void
    {
        foreach (['Demo_Clerk', 'demo_clerk2', 'xdemo_doctor', 'admin'] as $name) {
            $this->gate->user = new SessionUser(9, $name);
            $response = $this->controller()->handle(self::post());
            $this->assertSame(200, $response->getStatusCode(), $name);
        }
        $this->assertSame(['Demo_Clerk', 'demo_clerk2', 'xdemo_doctor', 'admin'], $this->runner->calls);
    }

    #[Test]
    public function aValidRequestCallsTheServiceOnceWithTheSessionUsernameAndShowsCountsOnly(): void
    {
        $this->gate->user = new SessionUser(1, 'real_admin');

        $response = $this->controller()->handle(self::post());
        $html = (string) $response->getContent();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['real_admin'], $this->runner->calls);
        $this->assertStringContainsString('The demo was reset.', $html);
        $this->assertMatchesRegularExpression('#Demo patients deleted</td><td>7</td>#', $html);
        $this->assertMatchesRegularExpression('#Demo patients created</td><td>7</td>#', $html);
        $this->assertMatchesRegularExpression('#Demo users created</td><td>1</td>#', $html);
        $this->assertMatchesRegularExpression('#Demo users reset</td><td>2</td>#', $html);
        $this->assertMatchesRegularExpression('#Rows deleted</td><td>10</td>#', $html);
        $this->assertMatchesRegularExpression('#<td>patient_data</td><td>7</td>#', $html);
        $this->assertNoDetail($response);
    }

    #[Test]
    public function aServiceExceptionGivesAGenericFiveHundredAndNoMessageAnywhere(): void
    {
        $this->runner->failure = new \RuntimeException('SQLSTATE[HY000] secret detail at /var/www/x.php');

        $response = $this->controller()->handle(self::post());

        $this->assertSame(500, $response->getStatusCode());
        $this->assertNoDetail($response);
        $log = $this->logger->dump();
        $this->assertNotSame([], $this->logger->records, 'the failure is logged');
        $this->assertStringContainsString('RuntimeException', $log);
        $this->assertStringNotContainsString('SQLSTATE', $log);
        $this->assertStringNotContainsString('secret detail', $log);
        foreach ($this->logger->records as $record) {
            $this->assertStringNotContainsString('SQLSTATE', $record['message']);
        }
    }

    /**
     * @return array<string, array{DemoResetOutcome, int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function outcomeProvider(): array
    {
        return [
            'already running' => [DemoResetOutcome::alreadyRunning(), 409],
            'failed' => [DemoResetOutcome::failed(), 500],
            'refused residency' => [DemoResetOutcome::refused(DemoResetRefusal::ResidencyFieldUnavailable), 409],
            'refused code type' => [DemoResetOutcome::refused(DemoResetRefusal::NoCodeType), 409],
            'refused conflict' => [DemoResetOutcome::refused(DemoResetRefusal::PubpidConflict), 409],
            'refused form' => [DemoResetOutcome::refused(DemoResetRefusal::UnsupportedForm), 409],
            'done' => [DemoResetOutcome::done(new DemoResetResult(0, [], 7, 0, 0, 0, 0, 0, 3, 0, 0, 0)), 200],
        ];
    }

    #[Test]
    #[DataProvider('outcomeProvider')]
    public function eachServiceOutcomeMapsToItsStatusWithAGenericBody(DemoResetOutcome $outcome, int $status): void
    {
        $this->runner->outcome = $outcome;

        $response = $this->controller()->handle(self::post());

        $this->assertSame($status, $response->getStatusCode());
        $this->assertNoDetail($response);
        $this->assertCount(1, $this->runner->calls);
    }

    #[Test]
    public function aFailedStartupGivesTheServiceUnavailablePageBeforeAnyOtherCheck(): void
    {
        $response = $this->controller(DemoResetMode::On, true)->handle(self::post());

        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame([], $this->runner->calls);
    }

    private function settings(DemoResetMode $mode): SettingsController
    {
        return new SettingsController(
            $this->gate,
            new InMemorySettingsRepository(),
            new InMemoryOutboxRepository(),
            StubTwig::create(),
            static fn (): array => ['Clerks', 'Physicians'],
            'asset-v1',
            false,
            $mode,
        );
    }

    #[Test]
    public function theSettingsPageShowsTheResetFormOnlyWithTheModeOnAndAGrantedGate(): void
    {
        $html = (string) $this->settings(DemoResetMode::On)->handle(Request::create('/settings.php', 'GET'))->getContent();

        $this->assertStringContainsString('action="reset_demo.php"', $html);
        $this->assertStringContainsString('name="confirm"', $html);
        $this->assertStringContainsString('Reset demo', $html);
        $this->assertSame(2, substr_count($html, 'name="csrf_token_form" value="csrf-ok"'), 'the settings form and the reset form each carry the token');
        $this->assertStringContainsString(DemoResetController::CONFIRM_PHRASE, $html, 'the label says what to type');
    }

    #[Test]
    public function theResetFormIsASeparateFormNotNestedInTheSettingsForm(): void
    {
        $html = (string) $this->settings(DemoResetMode::On)->handle(Request::create('/settings.php', 'GET'))->getContent();

        $this->assertSame(2, substr_count($html, '<form'));
        $this->assertSame(2, substr_count($html, '</form>'));
        $actionAt = (int) strpos($html, 'action="reset_demo.php"');
        $this->assertGreaterThan(0, $actionAt);
        $resetAt = (int) strrpos(substr($html, 0, $actionAt), '<form');
        $this->assertStringContainsString('</form>', substr($html, 0, $resetAt), 'the settings form is closed before the reset form opens');
        $this->assertSame(1, substr_count(substr($html, 0, $resetAt), '<form'), 'only the settings form opens before it');
        $this->assertSame(1, substr_count(substr($html, 0, $resetAt), '</form>'));
    }

    #[Test]
    public function withTheModeOffThePageHasNeitherTheFormNorTheWords(): void
    {
        $html = (string) $this->settings(DemoResetMode::Off)->handle(Request::create('/settings.php', 'GET'))->getContent();

        $this->assertStringNotContainsString('reset_demo.php', $html);
        $this->assertStringNotContainsString('name="confirm"', $html);
        $this->assertStringNotContainsString('Reset demo', $html);
        $this->assertStringNotContainsString('RESET DEMO', $html);
    }

    #[Test]
    public function aDeniedGateNeverShowsTheFormEvenWithTheModeOn(): void
    {
        $this->gate->mayManage = false;

        $html = (string) $this->settings(DemoResetMode::On)->handle(Request::create('/settings.php', 'GET'))->getContent();

        $this->assertStringNotContainsString('reset_demo.php', $html);
        $this->assertStringNotContainsString('Reset demo', $html);
        $this->assertStringNotContainsString('name="confirm"', $html);
    }

    #[Test]
    public function theSettingsControllerDefaultsToNoResetForm(): void
    {
        $controller = new SettingsController($this->gate, new InMemorySettingsRepository(), new InMemoryOutboxRepository(), StubTwig::create(), static fn (): array => []);

        $html = (string) $controller->handle(Request::create('/settings.php', 'GET'))->getContent();

        $this->assertStringNotContainsString('reset_demo.php', $html);
    }
}
