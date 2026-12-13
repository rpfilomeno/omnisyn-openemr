<?php

/**
 * What the database part of a demo user restore did, and which users still need their ACL groups.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

final readonly class DemoUserRestoreResult
{
    /**
     * @param list<DemoUser> $needGroups users created or reset whose groups are assigned after the commit
     */
    public function __construct(
        public int $created,
        public int $reset,
        public int $skipped,
        public array $needGroups,
    ) {
    }
}
