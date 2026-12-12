<?php

/**
 * Looks the username up from the users table and maps its ACL groups through the role map.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Auth;

use OpenEMR\Common\Database\QueryUtils;

final readonly class ActorRoleLookup implements ActorRoleLookupInterface
{
    /**
     * @param array<string, string> $roleMap ACL group title => role value
     */
    public function __construct(private RoleResolver $roles, private array $roleMap)
    {
    }

    public function currentRole(string $userId): ?ActingRole
    {
        if (preg_match('/^\d+$/D', $userId) !== 1) {
            return null;
        }
        $rows = QueryUtils::fetchRecords(
            <<<'SQL'
            SELECT username FROM users
            WHERE id = ? AND active = 1 LIMIT 1
            SQL,
            [(int) $userId]
        );
        $username = $rows[0]['username'] ?? null;
        if (!is_string($username) || $username === '') {
            return null;
        }
        return $this->roles->resolve($username, $this->roleMap);
    }
}
