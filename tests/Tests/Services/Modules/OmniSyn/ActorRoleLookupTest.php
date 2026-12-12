<?php

/**
 * ActorRoleLookup against real users rows and ACL group membership.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\OmniSyn;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\OmniSyn\Auth\AclGroupTitleProvider;
use OpenEMR\Modules\OmniSyn\Auth\ActingRole;
use OpenEMR\Modules\OmniSyn\Auth\ActorRoleLookup;
use OpenEMR\Modules\OmniSyn\Auth\RoleResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

#[Group('omnisyn')]
#[Group('omnisyn-db')]
final class ActorRoleLookupTest extends OmniSynDbTestCase
{
    use OmniSynUserFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->removeFixtureUsers();
    }

    protected function tearDown(): void
    {
        $this->removeFixtureUsers();
        parent::tearDown();
    }

    /**
     * @param array<string, string> $roleMap
     */
    private function lookup(array $roleMap): ActorRoleLookup
    {
        return new ActorRoleLookup(new RoleResolver(new AclGroupTitleProvider()), $roleMap);
    }

    /**
     * @return array<string, string>
     */
    private function roleMap(): array
    {
        return [
            $this->groupTitle('front') => 'CLINIC_CLERK',
            $this->groupTitle('doc') => 'CLINIC_DOCTOR',
        ];
    }

    #[Test]
    public function anActiveUserInAMappedGroupGetsThatRole(): void
    {
        $clerk = $this->createUser('clerk', 1, [$this->groupTitle('front')]);
        $doctor = $this->createUser('doctor', 1, [$this->groupTitle('doc')]);
        $lookup = $this->lookup($this->roleMap());

        $this->assertSame(ActingRole::ClinicClerk, $lookup->currentRole((string) $clerk['id']));
        $this->assertSame(ActingRole::ClinicDoctor, $lookup->currentRole((string) $doctor['id']));
    }

    #[Test]
    public function aUserInBothMappedGroupsGetsTheLeastPrivilegedRole(): void
    {
        $both = $this->createUser('both', 1, [$this->groupTitle('front'), $this->groupTitle('doc')]);

        $this->assertSame(ActingRole::ClinicClerk, $this->lookup($this->roleMap())->currentRole((string) $both['id']));
    }

    #[Test]
    public function anInactiveUserHasNoRoleWhateverTheirGroups(): void
    {
        $user = $this->createUser('inactive', 0, [$this->groupTitle('front')]);

        $this->assertNull($this->lookup($this->roleMap())->currentRole((string) $user['id']));
    }

    #[Test]
    public function deactivatingAUserTakesTheRoleAwayAtOnce(): void
    {
        $user = $this->createUser('flip', 1, [$this->groupTitle('doc')]);
        $lookup = $this->lookup($this->roleMap());
        $this->assertSame(ActingRole::ClinicDoctor, $lookup->currentRole((string) $user['id']));

        QueryUtils::sqlStatementThrowException('UPDATE users SET active = 0 WHERE id = ?', [$user['id']]);

        $this->assertNull($lookup->currentRole((string) $user['id']));
    }

    #[Test]
    public function aUserWhoseGroupIsNotMappedHasNoRole(): void
    {
        $user = $this->createUser('unmapped', 1, [$this->groupTitle('back')]);

        $this->assertNull($this->lookup($this->roleMap())->currentRole((string) $user['id']));
    }

    #[Test]
    public function anEmptyRoleMapGivesNoRoleToAnyone(): void
    {
        $user = $this->createUser('nomap', 1, [$this->groupTitle('front')]);

        $this->assertNull($this->lookup([])->currentRole((string) $user['id']));
    }

    #[Test]
    public function aMappedGroupWithAValueThatIsNotARoleGivesNoRole(): void
    {
        $user = $this->createUser('badrole', 1, [$this->groupTitle('front')]);

        $this->assertNull($this->lookup([$this->groupTitle('front') => 'SUPER_ADMIN'])->currentRole((string) $user['id']));
    }

    #[Test]
    public function aUserInNoGroupHasNoRole(): void
    {
        $user = $this->createUser('nogroup', 1, []);

        $this->assertNull($this->lookup($this->roleMap())->currentRole((string) $user['id']));
    }

    #[Test]
    public function anUnknownUserHasNoRole(): void
    {
        $this->assertNull($this->lookup($this->roleMap())->currentRole('2147483000'));
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function notUserIdsProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'text' => ['admin'];
        yield 'digits then text' => ['1abc'];
        yield 'leading space' => [' 1'];
        yield 'trailing newline' => ["1\n"];
        yield 'negative' => ['-1'];
        yield 'decimal' => ['1.0'];
    }

    #[Test]
    #[DataProvider('notUserIdsProvider')]
    public function aUserIdThatIsNotAllDigitsHasNoRole(string $userId): void
    {
        $this->createUser('digits', 1, [$this->groupTitle('front')]);

        $this->assertNull($this->lookup($this->roleMap())->currentRole($userId));
    }

    #[Test]
    public function anActiveUserWithAnEmptyUsernameHasNoRole(): void
    {
        $id = QueryUtils::sqlInsert(
            'INSERT INTO `users` (`username`, `password`, `fname`, `lname`, `active`, `authorized`) VALUES (?, ?, ?, ?, 1, 0)',
            ['', 'NoLogin', 'Fixture', self::FIXTURE_LNAME]
        );

        $this->assertNull($this->lookup($this->roleMap())->currentRole((string) $id));
    }
}
