<?php

/**
 * The fixed catalogue of demo users and the role-map entries that go with them.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

final readonly class DemoUsers
{
    /** Stored in users.info as a visible label only; nothing reads it back or acts on it. */
    public const LABEL = 'OmniSyn demo user';
    /** Group the clerk-role users also hold so that the fee sheet (encounters/coding) opens; never mapped to a role. */
    public const FEE_SHEET_GROUP = 'Clinicians';

    /** Mapped only on a fresh deploy (no stored role map entries); see DemoRoleMapMerger. */
    public const ADMIN_GROUP = 'Administrators';

    /**
     * Dedicated ARO group whose only ACL grants acct/bill, the check the fee-sheet option and search endpoints make.
     * Narrower than the stock Accounting group, which also carries EOB entry and financial reporting. Never mapped
     * to an OmniSyn role.
     */
    public const ACCESS_GROUP = 'OmniSyn Fee Sheet';

    /** @var array<string, list<string>> catalogue username => groups it holds in addition to its catalogue groups */
    public const ACCESS_GRANTS = [
        'demo_clerk' => [self::ACCESS_GROUP],
    ];

    /** @var array<string, string> stock ACL group title => OmniSyn role */
    public const ROLE_MAP = [
        'Front Office' => 'CLINIC_CLERK',
        'Physicians' => 'CLINIC_DOCTOR',
        'Accounting' => 'CLINIC_CLERK',
        self::ADMIN_GROUP => 'CLINIC_DOCTOR',
    ];

    /**
     * @return list<DemoUser>
     */
    public static function all(): array
    {
        return [
            new DemoUser('demo_clerk', 'Demo', 'Clerk', ['Front Office', self::FEE_SHEET_GROUP], 0, 0),
            new DemoUser('demo_doctor', 'Demo', 'Doctor', ['Physicians'], 1, 1),
            new DemoUser('demo_billing', 'Demo', 'Billing', ['Accounting', self::FEE_SHEET_GROUP], 0, 0),
        ];
    }
}
