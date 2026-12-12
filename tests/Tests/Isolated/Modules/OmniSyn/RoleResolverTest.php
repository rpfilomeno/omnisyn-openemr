<?php

/**
 * Role resolution from ACL group titles and the admin role map.
 *
 * Covers plan acceptance criterion 15 and decision Q6: doctor group gives CLINIC_DOCTOR, clerk group gives
 * CLINIC_CLERK, both gives the least-privileged CLINIC_CLERK, none/null/unmapped (including a superuser) gives null.
 * The ACL lookup collaborator (GroupTitleProviderInterface) is stubbed to return the group titles.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Auth\ActingRole;
use OpenEMR\Modules\OmniSyn\Auth\GroupTitleProviderInterface;
use OpenEMR\Modules\OmniSyn\Auth\RoleResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class RoleResolverTest extends TestCase
{
    /**
     * @param list<string> $groups
     */
    private function resolve(array $groups): ?ActingRole
    {
        $provider = $this->createStub(GroupTitleProviderInterface::class);
        $provider->method('titlesFor')->willReturn($groups);
        return (new RoleResolver($provider))->resolve('alice', [
            'Front Office' => 'CLINIC_CLERK',
            'Physicians' => 'CLINIC_DOCTOR',
        ]);
    }

    /**
     * @return iterable<string, array{list<string>, ?string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function groupsProvider(): iterable
    {
        yield 'doctor group' => [['Physicians'], 'CLINIC_DOCTOR'];
        yield 'clerk group' => [['Front Office'], 'CLINIC_CLERK'];
        yield 'both roles resolve to the least privileged' => [['Physicians', 'Front Office'], 'CLINIC_CLERK'];
        yield 'both roles, reverse order' => [['Front Office', 'Physicians'], 'CLINIC_CLERK'];
        yield 'doctor plus an unmapped group' => [['Physicians', 'Billing'], 'CLINIC_DOCTOR'];
        yield 'only unmapped groups' => [['Billing', 'Accounting'], null];
        yield 'superuser with no mapped group' => [['Administrators'], null];
        yield 'no groups' => [[], null];
    }

    /**
     * @param list<string> $groups
     */
    #[Test]
    #[DataProvider('groupsProvider')]
    public function theRoleFollowsTheMappedGroups(array $groups, ?string $expected): void
    {
        $this->assertSame($expected, $this->resolve($groups)?->value);
    }

    #[Test]
    public function aGroupWithAnUnknownRoleValueInTheMapIsIgnored(): void
    {
        $provider = $this->createStub(GroupTitleProviderInterface::class);
        $provider->method('titlesFor')->willReturn(['Physicians']);
        $this->assertNull((new RoleResolver($provider))->resolve('alice', ['Physicians' => 'SUPERUSER']));
    }
}
