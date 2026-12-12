<?php

/**
 * OpenEmrAclBackend with injected closures: each method calls exactly its own closure with exactly the intended arguments.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Web\AclBackend;
use OpenEMR\Modules\OmniSyn\Web\OpenEmrAclBackend;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

#[Group('isolated')]
#[Group('omnisyn')]
final class OpenEmrAclBackendTest extends TestCase
{
    /** @var list<array{string, list<mixed>}> */
    private array $calls = [];

    /**
     * Every injected closure that must stay unused calls this and fails the test.
     */
    private function forbidden(string $name): \Closure
    {
        return function () use ($name): never {
            $this->fail($name . ' must not be consulted');
        };
    }

    private function recording(string $name, mixed $answer): \Closure
    {
        return function (mixed ...$args) use ($name, $answer): mixed {
            $this->calls[] = [$name, array_values($args)];
            return $answer;
        };
    }

    #[Test]
    public function theDefaultConstructorBuildsWithoutTouchingOpenEmr(): void
    {
        $backend = new OpenEmrAclBackend();

        $this->assertContains(AclBackend::class, class_implements($backend));
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function formAnswerProvider(): iterable
    {
        yield 'true' => [true, true];
        yield 'false' => [false, false];
        yield 'int one' => [1, true];
        yield 'int zero' => [0, false];
        yield 'null' => [null, false];
        yield 'non-empty string' => ['1', true];
        yield 'zero string' => ['0', false];
    }

    #[Test]
    #[DataProvider('formAnswerProvider')]
    public function feeSheetAllowedCallsTheFormCheckOnceWithFeeSheetAndCastsTheAnswer(mixed $answer, bool $expected): void
    {
        $backend = new OpenEmrAclBackend(
            $this->recording('form', $answer),
            $this->forbidden('core check'),
            $this->forbidden('csrf verify'),
            $this->forbidden('csrf collect'),
        );

        $this->assertSame($expected, $backend->feeSheetAllowed());
        $this->assertSame([['form', ['fee_sheet']]], $this->calls);
    }

    /**
     * @return iterable<string, array{bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function boolProvider(): iterable
    {
        yield 'true' => [true];
        yield 'false' => [false];
    }

    #[Test]
    #[DataProvider('boolProvider')]
    public function manageModulesAllowedCallsTheCoreCheckOnceWithAdminAndManageModules(bool $answer): void
    {
        $backend = new OpenEmrAclBackend(
            $this->forbidden('form check'),
            $this->recording('core', $answer),
            $this->forbidden('csrf verify'),
            $this->forbidden('csrf collect'),
        );

        $this->assertSame($answer, $backend->manageModulesAllowed());
        $this->assertSame([['core', ['admin', 'manage_modules']]], $this->calls);
    }

    #[Test]
    #[DataProvider('boolProvider')]
    public function csrfTokenValidCallsTheVerifierOnceWithTheTokenAndTheSession(bool $answer): void
    {
        $session = new Session(new MockArraySessionStorage());
        $backend = new OpenEmrAclBackend(
            $this->forbidden('form check'),
            $this->forbidden('core check'),
            $this->recording('verify', $answer),
            $this->forbidden('csrf collect'),
        );

        $this->assertSame($answer, $backend->csrfTokenValid('tok-123', $session));
        $this->assertCount(1, $this->calls);
        $this->assertSame('verify', $this->calls[0][0]);
        $this->assertCount(2, $this->calls[0][1]);
        $this->assertSame('tok-123', $this->calls[0][1][0]);
        $this->assertSame($session, $this->calls[0][1][1]);
    }

    #[Test]
    public function csrfTokenForCallsTheCollectorOnceWithTheSessionAndReturnsItsToken(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $backend = new OpenEmrAclBackend(
            $this->forbidden('form check'),
            $this->forbidden('core check'),
            $this->forbidden('csrf verify'),
            $this->recording('collect', 'issued-token'),
        );

        $this->assertSame('issued-token', $backend->csrfTokenFor($session));
        $this->assertCount(1, $this->calls);
        $this->assertSame('collect', $this->calls[0][0]);
        $this->assertCount(1, $this->calls[0][1]);
        $this->assertSame($session, $this->calls[0][1][0]);
        $this->assertContains(SessionInterface::class, class_implements($this->calls[0][1][0]));
    }

    #[Test]
    public function feeSheetAndManagePermissionsAreIndependent(): void
    {
        $backend = new OpenEmrAclBackend(
            static fn (string $form): bool => true,
            static fn (string $section, string $value): bool => false,
            $this->forbidden('csrf verify'),
            $this->forbidden('csrf collect'),
        );
        $this->assertTrue($backend->feeSheetAllowed());
        $this->assertFalse($backend->manageModulesAllowed());

        $swapped = new OpenEmrAclBackend(
            static fn (string $form): bool => false,
            static fn (string $section, string $value): bool => true,
            $this->forbidden('csrf verify'),
            $this->forbidden('csrf collect'),
        );
        $this->assertFalse($swapped->feeSheetAllowed());
        $this->assertTrue($swapped->manageModulesAllowed());
    }
}
