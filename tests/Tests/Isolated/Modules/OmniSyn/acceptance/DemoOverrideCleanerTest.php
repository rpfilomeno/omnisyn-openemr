<?php

/**
 * Plan omnisyn-reset-demo-button, criterion 10: override cleanup touches only the deleted demo entries.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance;

require_once dirname(__DIR__) . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Provision\DemoOverrideCleaner;
use OpenEMR\Modules\OmniSyn\Provision\DemoPatients;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakePatientPurger;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\OverridesRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class DemoOverrideCleanerTest extends TestCase
{
    #[Test]
    public function aDeletedPidAndAStaleCatalogueTokenGoAndEveryOtherEntryStays(): void
    {
        $pubpids = DemoPatients::pubpids();
        $first = $pubpids[0];
        $second = $pubpids[1];
        // 11 is deleted; 12 maps a catalogue token but no patient has pid 12 any more; 13 is a live demo patient; 14 is another system's token.
        $repo = new OverridesRepository([11 => $first, 12 => $second, 13 => $pubpids[2], 14 => 'ABC-1']);
        $purger = new FakePatientPurger(presentPids: [13, 14]);

        $removed = (new DemoOverrideCleaner($repo, $purger))->clean([11]);

        $this->assertSame(2, $removed);
        $this->assertSame([13 => $pubpids[2], 14 => 'ABC-1'], $repo->overrides);
        $this->assertCount(1, $repo->saves);
    }

    #[Test]
    public function anOverrideOfAnotherTokenForAPidThatIsGoneIsNotTouched(): void
    {
        $repo = new OverridesRepository([99 => 'ABC-1']);

        $removed = (new DemoOverrideCleaner($repo, new FakePatientPurger(presentPids: [])))->clean([]);

        $this->assertSame(0, $removed);
        $this->assertSame([99 => 'ABC-1'], $repo->overrides);
        $this->assertSame([], $repo->saves, 'nothing is written when nothing is removed');
    }

    #[Test]
    public function aCatalogueTokenOnALivePidIsKept(): void
    {
        $token = DemoPatients::pubpids()[0];
        $repo = new OverridesRepository([7 => $token]);

        $removed = (new DemoOverrideCleaner($repo, new FakePatientPurger(presentPids: [7])))->clean([]);

        $this->assertSame(0, $removed);
        $this->assertSame([7 => $token], $repo->overrides);
        $this->assertSame([], $repo->saves);
    }

    #[Test]
    public function aDeletedPidWithAForeignTokenIsStillRemoved(): void
    {
        $repo = new OverridesRepository([5 => 'ABC-1', 6 => 'ABC-2']);

        $removed = (new DemoOverrideCleaner($repo, new FakePatientPurger(presentPids: [6])))->clean([5]);

        $this->assertSame(1, $removed);
        $this->assertSame([6 => 'ABC-2'], $repo->overrides);
    }
}
