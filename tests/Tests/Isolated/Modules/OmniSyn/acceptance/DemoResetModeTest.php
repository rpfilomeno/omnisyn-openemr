<?php

/**
 * Plan omnisyn-reset-demo-button, criterion 1: the reset gate is On only for the value 1, byte for byte.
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
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeEnvReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class DemoResetModeTest extends TestCase
{
    /**
     * @return array<string, array{array<string, string>, DemoResetMode}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function modeProvider(): array
    {
        return [
            'unset' => [[], DemoResetMode::Off],
            'empty' => [['SEED_DEMO' => ''], DemoResetMode::Off],
            'zero' => [['SEED_DEMO' => '0'], DemoResetMode::Off],
            'true word' => [['SEED_DEMO' => 'true'], DemoResetMode::Off],
            'leading space' => [['SEED_DEMO' => ' 1'], DemoResetMode::Off],
            'trailing space' => [['SEED_DEMO' => '1 '], DemoResetMode::Off],
            'trailing newline' => [['SEED_DEMO' => "1\n"], DemoResetMode::Off],
            'two' => [['SEED_DEMO' => '2'], DemoResetMode::Off],
            'yes' => [['SEED_DEMO' => 'yes'], DemoResetMode::Off],
            'only the picker flag' => [['DEMO_LOGIN_PICKER' => '1'], DemoResetMode::Off],
            'only the password' => [['DEMO_PASSWORD' => '1'], DemoResetMode::Off],
            'one' => [['SEED_DEMO' => '1'], DemoResetMode::On],
        ];
    }

    /**
     * @param array<string, string> $env
     */
    #[Test]
    #[DataProvider('modeProvider')]
    public function theModeIsDerivedFromTheSeedFlagOnly(array $env, DemoResetMode $expected): void
    {
        $this->assertSame($expected, DemoResetMode::fromEnv(new FakeEnvReader($env)));
    }
}
