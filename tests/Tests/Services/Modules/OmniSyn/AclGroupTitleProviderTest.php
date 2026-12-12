<?php

/**
 * AclGroupTitleProvider against real ACL group membership.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\OmniSyn;

use OpenEMR\Modules\OmniSyn\Auth\AclGroupTitleProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

#[Group('omnisyn')]
#[Group('omnisyn-db')]
final class AclGroupTitleProviderTest extends OmniSynDbTestCase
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

    #[Test]
    public function aUserInOneGroupGetsThatGroupsTitle(): void
    {
        $user = $this->createUser('one', 1, [$this->groupTitle('front')]);

        $this->assertSame([$this->groupTitle('front')], (new AclGroupTitleProvider())->titlesFor($user['username']));
    }

    #[Test]
    public function aUserInTwoGroupsGetsBothTitlesSorted(): void
    {
        $user = $this->createUser('two', 1, [$this->groupTitle('doc'), $this->groupTitle('front')]);

        $expected = [$this->groupTitle('front'), $this->groupTitle('doc')];
        sort($expected);
        $this->assertSame($expected, (new AclGroupTitleProvider())->titlesFor($user['username']));
    }

    #[Test]
    public function aUserWithoutAnyGroupGetsAnEmptyList(): void
    {
        $user = $this->createUser('none', 1, []);

        $this->assertSame([], (new AclGroupTitleProvider())->titlesFor($user['username']));
    }

    #[Test]
    public function anUnknownUsernameGetsAnEmptyList(): void
    {
        $this->assertSame([], (new AclGroupTitleProvider())->titlesFor('omnisyn-test-does-not-exist'));
    }
}
