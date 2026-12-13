<?php

/**
 * A fixed list of demo login entries.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use OpenEMR\Modules\OmniSyn\Login\DemoLoginEntry;
use OpenEMR\Modules\OmniSyn\Login\DemoLoginUserProvider;

final class FakeDemoLoginUserProvider implements DemoLoginUserProvider
{
    public int $calls = 0;

    /**
     * @param list<DemoLoginEntry> $entries
     */
    public function __construct(private readonly array $entries)
    {
    }

    public function available(): array
    {
        $this->calls++;
        return $this->entries;
    }

    /**
     * @return list<DemoLoginEntry> the three catalogue users
     */
    public static function catalogue(): array
    {
        return [
            new DemoLoginEntry('demo_clerk', 'Demo Clerk'),
            new DemoLoginEntry('demo_doctor', 'Demo Doctor'),
            new DemoLoginEntry('demo_billing', 'Demo Billing'),
        ];
    }
}
