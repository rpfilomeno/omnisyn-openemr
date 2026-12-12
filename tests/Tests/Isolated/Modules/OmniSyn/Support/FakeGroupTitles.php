<?php

/**
 * Group titles per username, standing in for the ACL lookup.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use OpenEMR\Modules\OmniSyn\Auth\GroupTitleProviderInterface;

final class FakeGroupTitles implements GroupTitleProviderInterface
{
    /**
     * @param array<string, list<string>> $byUser
     */
    public function __construct(public array $byUser = [])
    {
    }

    /**
     * @return list<string>
     */
    public function titlesFor(string $username): array
    {
        return $this->byUser[$username] ?? [];
    }
}
