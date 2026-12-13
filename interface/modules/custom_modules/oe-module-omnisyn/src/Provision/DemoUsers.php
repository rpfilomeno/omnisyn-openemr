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
    /** Stored in users.info so an admin can spot a demo account and an interrupted creation can be finished. */
    public const MARKER = 'OmniSyn demo user';
    /** Group the clerk-role users also hold so that the fee sheet (encounters/coding) opens; never mapped to a role. */
    public const FEE_SHEET_GROUP = 'Clinicians';

    /** @var array<string, string> stock ACL group title => OmniSyn role */
    public const ROLE_MAP = [
        'Front Office' => 'CLINIC_CLERK',
        'Physicians' => 'CLINIC_DOCTOR',
        'Accounting' => 'CLINIC_CLERK',
        'Administrators' => 'CLINIC_DOCTOR',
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
