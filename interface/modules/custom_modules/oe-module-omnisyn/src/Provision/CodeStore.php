<?php

/**
 * Billing codes the demo seed adds.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

use OpenEMR\Modules\OmniSyn\Provision\Catalogue\CodeEntry;

interface CodeStore
{
    /**
     * The code_types id for a type key such as CPT4, or null when the site has no such type.
     */
    public function typeId(string $typeKey): ?int;

    public function exists(string $code, int $typeId): bool;

    /**
     * The codes of one code type that already exist, so existence is one read per type and not one per code.
     *
     * @return array<string, true> lower case code => true (a code compares case-insensitively in the database)
     */
    public function existingCodes(int $typeId): array;

    /**
     * Inserts one active code and returns its id (the price row of the code needs it).
     */
    public function insertEntry(CodeEntry $entry, int $typeId): int;
}
