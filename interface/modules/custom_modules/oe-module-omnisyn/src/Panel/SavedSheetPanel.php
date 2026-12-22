<?php

/**
 * Decides whether a fee sheet is saved and builds the locked toolbar values.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Panel;

use Doctrine\DBAL\Exception as DbalException;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Modules\OmniSyn\Print\BillingLineReader;
use OpenEMR\Modules\OmniSyn\Print\FeeTotalMatcher;
use Psr\Log\LoggerInterface;

final readonly class SavedSheetPanel
{
    public function __construct(
        private BillingLineReader $billing,
        private EncounterPanelRepositoryInterface $panels,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Null when the encounter has no saved non-diagnosis line (a new sheet) or the lines could not be read.
     * Otherwise the summed fees and the
     * stored values, each checked against the known lists.
     */
    public function forEncounter(int $pid, int $encounter): ?SavedSheet
    {
        try {
            $items = $this->billing->savedLines($pid, $encounter);
        } catch (SqlQueryException | DbalException $e) {
            $this->logger?->warning('OmniSyn: could not read the saved fee sheet lines', [
                'pid' => $pid,
                'encounter' => $encounter,
                'exception' => $e,
            ]);
            return null;
        }
        if ($items === []) {
            return null;
        }
        $total = 0;
        $complete = true;
        foreach ($items as $item) {
            $cents = $item->fee === null ? null : FeeTotalMatcher::cents($item->fee);
            if ($cents === null) {
                $complete = false;
                break;
            }
            $total += $cents;
        }
        $stored = $this->stored($pid, $encounter);
        return new SavedSheet(
            $complete ? self::format($total) : null,
            $stored?->claimType,
            $stored?->careSetting,
        );
    }

    /**
     * A failed read behaves as if nothing was stored. The repository has already checked the values on read.
     */
    private function stored(int $pid, int $encounter): ?StoredPanel
    {
        try {
            return $this->panels->find($pid, $encounter);
        } catch (SqlQueryException | DbalException $e) {
            $this->logger?->warning('OmniSyn: could not read the remembered claim type and care setting', [
                'pid' => $pid,
                'encounter' => $encounter,
                'exception' => $e,
            ]);
            return null;
        }
    }

    /**
     * A whole amount without decimals, otherwise two decimals.
     */
    private static function format(int $cents): string
    {
        $whole = intdiv($cents, 100);
        $rest = $cents % 100;
        return $rest === 0 ? (string) $whole : sprintf('%d.%02d', $whole, $rest);
    }
}
