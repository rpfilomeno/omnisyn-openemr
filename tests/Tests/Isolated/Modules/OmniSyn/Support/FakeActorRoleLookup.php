<?php

/**
 * Role lookup fake for the outbox: the role each user holds now, null when the user has no mapped role.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use OpenEMR\Modules\OmniSyn\Auth\ActingRole;
use OpenEMR\Modules\OmniSyn\Auth\ActorRoleLookupInterface;

final class FakeActorRoleLookup implements ActorRoleLookupInterface
{
    /** @var list<string> every user id the code under test asked about */
    public array $asked = [];

    /**
     * @param array<int|string, ActingRole> $roles user id => current role; an absent user is unmapped
     */
    public function __construct(public array $roles = [])
    {
    }

    public function currentRole(string $userId): ?ActingRole
    {
        $this->asked[] = $userId;
        return $this->roles[$userId] ?? null;
    }
}
