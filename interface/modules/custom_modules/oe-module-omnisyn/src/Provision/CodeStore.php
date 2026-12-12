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

interface CodeStore
{
    /**
     * The code_types id for a type key such as CPT4, or null when the site has no such type.
     */
    public function typeId(string $typeKey): ?int;

    public function exists(string $code, int $typeId): bool;

    public function insert(string $code, int $typeId, string $text): void;
}
