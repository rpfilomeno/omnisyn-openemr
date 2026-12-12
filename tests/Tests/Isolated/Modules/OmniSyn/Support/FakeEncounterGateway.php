<?php

/**
 * Encounter gateway fake: known (pid, encounter) pairs have a header, anything else is unknown.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use OpenEMR\Modules\OmniSyn\Mapping\EncounterGatewayInterface;
use OpenEMR\Modules\OmniSyn\Mapping\EncounterHeader;
use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetLine;

final class FakeEncounterGateway implements EncounterGatewayInterface
{
    /** @var array<string, EncounterHeader> */
    private array $headers = [];

    /** @var list<FeeSheetLine> */
    public array $saved = [];

    public function __construct()
    {
        $this->saved = [new FeeSheetLine('TOSP', '1B', '', 1, '')];
    }

    public function add(int $pid, int $encounter, EncounterHeader $header): self
    {
        $this->headers[$pid . ':' . $encounter] = $header;
        return $this;
    }

    public function header(int $pid, int $encounter): ?EncounterHeader
    {
        return $this->headers[$pid . ':' . $encounter] ?? null;
    }

    /**
     * @return list<FeeSheetLine>
     */
    public function savedLines(int $pid, int $encounter): array
    {
        return $this->saved;
    }
}
