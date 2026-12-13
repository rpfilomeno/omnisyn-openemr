<?php

/**
 * A ProvisionRig with the demo-user collaborators faked: DemoUserStore, PasswordHasher and the known ACL group
 * titles (the stock titles from the installer). The Provisioner is built through Wire, so the engineer's
 * constructor signatures are not assumed.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use PHPUnit\Framework\TestCase;

final readonly class DemoRig
{
    /** @var list<string> the stock ARO group titles (Installer::add_group) */
    public const STOCK_GROUPS = ['Administrators', 'Clinicians', 'Physicians', 'Front Office', 'Accounting', 'Emergency Login'];

    public const EXPECTED_ROLE_MAP = [
        'Front Office' => 'CLINIC_CLERK',
        'Physicians' => 'CLINIC_DOCTOR',
        'Accounting' => 'CLINIC_CLERK',
        'Administrators' => 'CLINIC_DOCTOR',
    ];

    public ProvisionRig $rig;
    public FakeDemoUserStore $users;
    public FakePasswordHasher $hasher;

    /**
     * @param array<string, string> $env by EnvVar case name; the trio is added
     * @param list<string> $groups titles the ACL knows
     */
    public function __construct(TestCase $case, array $env = [], ?array $groups = null)
    {
        $this->rig = new ProvisionRig($case, $env + [
            'BASE_URL' => ProvisionRig::URL,
            'INTEGRATION_ID' => ProvisionRig::INTEGRATION_ID,
            'INTEGRATION_KEY' => ProvisionRig::KEY,
        ]);
        $this->users = new FakeDemoUserStore();
        $this->hasher = new FakePasswordHasher();
        $titles = $groups ?? self::STOCK_GROUPS;
        $closure = static fn (): array => $titles;
        $this->rig->wire->named([
            'knownGroups' => $closure,
            'knownTitles' => $closure,
            'groupTitles' => $closure,
            'groupTitleList' => $closure,
            'aclGroupTitles' => $closure,
            'groupTitleLookup' => $closure,
            'groups' => $closure,
            'titles' => $closure,
            'existingGroups' => $closure,
        ]);
        $this->rig->wire->with($this->users)->with($this->hasher);
    }

    /**
     * @return array<string, string> the stored role_map, decoded
     */
    public function storedRoleMap(): array
    {
        $raw = $this->rig->value('role_map');
        if ($raw === null) {
            return [];
        }
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $out = [];
        if (is_array($decoded)) {
            foreach ($decoded as $key => $value) {
                if (is_string($value)) {
                    $out[(string) $key] = $value;
                }
            }
        }
        return $out;
    }

    /**
     * Number of writes the settings store saw for one key.
     */
    public function writesOf(string $key): int
    {
        return count(array_filter(
            $this->rig->store->calls,
            static fn (array $call): bool => $call['key'] === $key && $call['op'] !== 'read'
        ));
    }
}
