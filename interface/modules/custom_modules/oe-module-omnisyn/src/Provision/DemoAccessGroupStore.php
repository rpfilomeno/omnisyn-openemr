<?php

/**
 * Persistence boundary for the dedicated demo fee-sheet ACL group.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

interface DemoAccessGroupStore
{
    /**
     * Whether the ARO group DemoUsers::ACCESS_GROUP exists.
     */
    public function groupExists(): bool;

    /**
     * Creates the group if absent and makes sure it has an ACL granting exactly acct/bill. Idempotent. Never removes
     * or edits anything an admin changed.
     *
     * @return bool true when the group or its ACL was written, false when both were already there
     *
     * @throws \RuntimeException when the group or its ACL could not be written
     */
    public function ensureGroup(): bool;
}
