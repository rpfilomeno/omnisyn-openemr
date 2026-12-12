<?php

/**
 * OpenEmrAccessGate over a fake AclBackend: every answer is delegated, independently.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Web\OpenEmrAccessGate;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeAclBackend;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

#[Group('isolated')]
#[Group('omnisyn')]
final class OpenEmrAccessGateTest extends TestCase
{
    private FakeAclBackend $acl;
    private Session $session;

    protected function setUp(): void
    {
        $this->acl = new FakeAclBackend();
        $this->session = new Session(new MockArraySessionStorage());
    }

    private function gate(): OpenEmrAccessGate
    {
        return new OpenEmrAccessGate($this->session, $this->acl);
    }

    #[Test]
    public function manageIsDeniedWhileCheckIsAllowed(): void
    {
        $this->acl->feeSheet = true;
        $this->acl->manage = false;

        $this->assertTrue($this->gate()->mayCheck());
        $this->assertFalse($this->gate()->mayManage());
    }

    #[Test]
    public function checkIsDeniedWhileManageIsAllowed(): void
    {
        $this->acl->feeSheet = false;
        $this->acl->manage = true;

        $this->assertFalse($this->gate()->mayCheck());
        $this->assertTrue($this->gate()->mayManage());
    }

    #[Test]
    public function bothDeniedAndBothAllowedFollowTheBackend(): void
    {
        $this->assertFalse($this->gate()->mayCheck());
        $this->assertFalse($this->gate()->mayManage());

        $this->acl->feeSheet = true;
        $this->acl->manage = true;
        $this->assertTrue($this->gate()->mayCheck());
        $this->assertTrue($this->gate()->mayManage());
    }

    #[Test]
    public function csrfValidityAndTokenAreDelegatedWithTheSession(): void
    {
        $this->assertTrue($this->gate()->csrfValid('tok-good'));
        $this->assertFalse($this->gate()->csrfValid('tok-bad'));
        $this->assertFalse($this->gate()->csrfValid(''));
        $this->assertSame('tok-good', $this->gate()->csrfToken());
        $this->assertSame(['tok-good', 'tok-bad', ''], array_map(static fn (array $c): string => $c[0], $this->acl->csrfChecks));
        $this->assertSame($this->session, $this->acl->csrfChecks[0][1]);
    }

    #[Test]
    public function noSessionUserMeansNull(): void
    {
        $this->assertNull($this->gate()->currentUser());

        $this->session->set('authUserID', 0);
        $this->session->set('authUser', 'clinic_user');
        $this->assertNull($this->gate()->currentUser(), 'zero id');

        $this->session->set('authUserID', 42);
        $this->session->set('authUser', '');
        $this->assertNull($this->gate()->currentUser(), 'empty name');

        $this->session->set('authUserID', 'abc');
        $this->session->set('authUser', 'clinic_user');
        $this->assertNull($this->gate()->currentUser(), 'non-numeric id');
    }

    #[Test]
    public function aSessionUserIsReadFromTheSession(): void
    {
        $this->session->set('authUserID', '42');
        $this->session->set('authUser', 'clinic_user');

        $user = $this->gate()->currentUser();

        $this->assertNotNull($user);
        $this->assertSame(42, $user->id);
        $this->assertSame('clinic_user', $user->username);
    }

    #[Test]
    public function activePidAndEncounterComeFromTheSessionAndDefaultToZero(): void
    {
        $this->assertSame(0, $this->gate()->activePid());
        $this->assertSame(0, $this->gate()->activeEncounter());

        $this->session->set('pid', '15');
        $this->session->set('encounter', 99);
        $this->assertSame(15, $this->gate()->activePid());
        $this->assertSame(99, $this->gate()->activeEncounter());

        $this->session->set('pid', 'x');
        $this->assertSame(0, $this->gate()->activePid());
    }
}
