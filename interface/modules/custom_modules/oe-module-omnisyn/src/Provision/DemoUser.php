<?php

/**
 * A synthetic login user the demo seed may create.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

final readonly class DemoUser
{
    /**
     * @param list<string> $groupTitles stock ACL group titles the user joins
     */
    public function __construct(
        public string $username,
        public string $firstName,
        public string $lastName,
        public array $groupTitles,
        public int $authorized,
        public int $calendar,
    ) {
    }
}
