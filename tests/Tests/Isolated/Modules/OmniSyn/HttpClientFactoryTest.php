<?php

/**
 * HttpClientFactory options: the timeout comes from settings, the connect phase is capped, redirects and HTTP errors are off.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Client\HttpClientFactory;
use OpenEMR\Modules\OmniSyn\Settings\OmniSynSettings;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\InMemorySettingsRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class HttpClientFactoryTest extends TestCase
{
    private static function settings(int $timeoutMs): OmniSynSettings
    {
        $base = (new InMemorySettingsRepository())->load();
        return new OmniSynSettings(
            $base->enabled,
            $base->baseUrl,
            $base->integrationId,
            $base->integrationKey,
            $base->salt,
            $timeoutMs,
            $base->circuitFailureThreshold,
            $base->circuitCooldownSeconds,
            $base->backoffCapSeconds,
            $base->roleMap,
            $base->tospCodeTypes,
            $base->residencyFieldId,
            $base->residencyMap,
            $base->patientTokenOverrides,
            $base->siteId,
        );
    }

    /**
     * @return array<string, array{int, float, float}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function timeoutProvider(): array
    {
        return [
            'default 3000 ms' => [3000, 3.0, 3.0],
            '1500 ms is below the connect cap' => [1500, 1.5, 1.5],
            '10000 ms keeps the connect cap at 3 s' => [10000, 10.0, 3.0],
            '500 ms' => [500, 0.5, 0.5],
        ];
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('timeoutProvider')]
    public function timeoutsFollowTheSettingAndTheConnectPhaseIsCapped(int $timeoutMs, float $timeout, float $connect): void
    {
        $options = (new HttpClientFactory())->options(self::settings($timeoutMs));

        $this->assertSame($timeout, $options['timeout']);
        $this->assertSame($connect, $options['connect_timeout']);
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private static function widen(array $options): array
    {
        return $options;
    }

    #[Test]
    public function redirectsAndHttpErrorExceptionsAreOff(): void
    {
        $options = self::widen((new HttpClientFactory())->options(self::settings(3000)));

        $this->assertFalse($options['allow_redirects']);
        $this->assertFalse($options['http_errors']);
    }

    #[Test]
    public function theConnectCapIsTheDeclaredConstantForLongTimeouts(): void
    {
        $options = self::widen((new HttpClientFactory())->options(self::settings(60000)));

        $this->assertSame(HttpClientFactory::MAX_CONNECT_TIMEOUT_SECONDS, $options['connect_timeout']);
        $this->assertSame(60.0, $options['timeout']);
    }
}
