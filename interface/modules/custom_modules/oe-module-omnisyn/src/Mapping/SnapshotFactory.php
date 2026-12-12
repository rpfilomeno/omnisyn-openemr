<?php

/**
 * Builds one FeeSheetSnapshot from posted lines or from the saved encounter.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Mapping;

final readonly class SnapshotFactory
{
    public function __construct(
        private EncounterGatewayInterface $gateway,
        private FeeSheetPostParser $parser,
    ) {
    }

    /**
     * @param array<array-key, mixed> $bill the posted bill[] array
     */
    public function fromPost(int $pid, int $encounter, array $bill, ?string $claimType, ?string $careSetting, int|float|null $grossSgd): ?FeeSheetSnapshot
    {
        return $this->build($pid, $encounter, $this->parser->parse($bill), $claimType, $careSetting, $grossSgd);
    }

    public function fromSaved(int $pid, int $encounter, ?string $claimType, ?string $careSetting, int|float|null $grossSgd): ?FeeSheetSnapshot
    {
        return $this->build($pid, $encounter, $this->gateway->savedLines($pid, $encounter), $claimType, $careSetting, $grossSgd);
    }

    /**
     * @param list<FeeSheetLine> $lines
     */
    private function build(int $pid, int $encounter, array $lines, ?string $claimType, ?string $careSetting, int|float|null $grossSgd): ?FeeSheetSnapshot
    {
        $header = $this->gateway->header($pid, $encounter);
        if ($header === null) {
            return null;
        }
        return new FeeSheetSnapshot($pid, $encounter, $header->serviceDate, $header->facilityId, $lines, $claimType, $careSetting, $grossSgd);
    }
}
