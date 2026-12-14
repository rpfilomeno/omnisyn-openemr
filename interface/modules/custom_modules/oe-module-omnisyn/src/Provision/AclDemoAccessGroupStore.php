<?php

/**
 * Creates the dedicated demo fee-sheet ARO group and its single acct/bill ACL through the core GACL API.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

use OpenEMR\Gacl\GaclApi;

final class AclDemoAccessGroupStore implements DemoAccessGroupStore
{
    /** ARO group value (the machine name; the title is DemoUsers::ACCESS_GROUP). */
    private const GROUP_VALUE = 'omnisyn_fee_sheet';
    /**
     * The lowest return value the stock ACLs use. aclCheckCore('acct', 'bill') passes on any allowing ACL when no
     * return value is asked for, which is how both fee-sheet endpoints call it.
     */
    private const RETURN_VALUE = 'view';
    private const ACO_SECTION = 'acct';
    private const ACO_VALUE = 'bill';
    private const ACL_NOTE = 'OmniSyn demo: acct/bill only, which also opens the other pages gated on acct/bill';

    private ?GaclApi $gacl = null;

    public function groupExists(): bool
    {
        return $this->groupId() !== null;
    }

    public function ensureGroup(): bool
    {
        $gacl = $this->api();
        $groupId = $this->groupId();
        $wrote = false;
        if ($groupId === null) {
            $wrote = true;
            $parentId = $gacl->get_root_group_id();
            $groupId = $this->asId($gacl->add_group(self::GROUP_VALUE, DemoUsers::ACCESS_GROUP, $parentId, 'ARO'));
        }
        if ($groupId === null) {
            throw new \RuntimeException('The demo fee-sheet ACL group could not be created.');
        }
        // Any ACL already on the group is left as an admin set it; only a missing one is added (a crash between the
        // two writes leaves an empty group that the next run completes).
        $existing = $gacl->search_acl(false, false, false, false, DemoUsers::ACCESS_GROUP);
        if (is_array($existing) && $existing !== []) {
            return $wrote;
        }
        $aclId = $gacl->add_acl(
            [self::ACO_SECTION => [self::ACO_VALUE]],
            [],
            [$groupId],
            null,
            null,
            1,
            1,
            self::RETURN_VALUE,
            self::ACL_NOTE,
        );
        if (!$aclId) {
            throw new \RuntimeException('The demo fee-sheet ACL could not be created.');
        }
        return true;
    }

    private function groupId(): ?int
    {
        return $this->asId($this->api()->get_group_id(self::GROUP_VALUE, DemoUsers::ACCESS_GROUP, 'ARO'));
    }

    /**
     * The GACL layer returns ids as numeric strings and failure as false.
     */
    private function asId(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    private function api(): GaclApi
    {
        return $this->gacl ??= new GaclApi();
    }
}
