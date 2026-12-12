<?php

/**
 * Reads an encounter and its saved billing lines.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Mapping;

interface EncounterGatewayInterface
{
    public function header(int $pid, int $encounter): ?EncounterHeader;

    /**
     * @return list<FeeSheetLine>
     */
    public function savedLines(int $pid, int $encounter): array;
}
