<?php

/**
 * Fail-open against a closed local port: the check is skipped with a classified reason, never an exception.
 * Needs no credentials and no network beyond the loopback interface.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';

use GuzzleHttp\Client;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Harness;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\OutcomeReader;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Probe;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class OmniSynFailOpenLiveTest extends TestCase
{
    #[Test]
    public function aClosedLocalPortYieldsASkippedOutcomeNotAnException(): void
    {
        $dummy = 'unit-test-fake-key-not-real';
        $h = new Harness($this, [
            'baseUrl' => 'http://127.0.0.1:9',
            'baseUri' => 'http://127.0.0.1:9',
            'integrationId' => 'unit-test-integration',
            'integrationKey' => $dummy,
            'integrationSecret' => $dummy,
            'apiKey' => $dummy,
            'key' => $dummy,
            'secret' => $dummy,
            'timeoutMs' => 2000,
            'timeout' => 2000,
        ]);
        $h->wire->with(new Client(['timeout' => 2, 'connect_timeout' => 2, 'http_errors' => false, 'allow_redirects' => false]));
        $h->wire->with(new class () implements \Psr\Clock\ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable();
            }
        });

        $outcome = $h->validate([
            'patient_token' => 'SYN-P01',
            'gross_sgd' => 2200,
            'tosp_codes' => ['1B'],
            'care_setting' => 'DAY_SURGERY',
            'encounter_ref' => 'ENC-ITEST-' . bin2hex(random_bytes(6)),
        ]);

        $this->assertSame('Skipped', Probe::kind($outcome));
        $this->assertContains(OutcomeReader::reason($outcome), ['NETWORK_ERROR', 'TIMEOUT']);
        $this->assertNull(OutcomeReader::httpStatus($outcome), 'no HTTP response was received');
    }
}
