<?php

/**
 * Remembers the claim type and care setting last checked for an encounter.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Panel;

interface EncounterPanelRepositoryInterface
{
    /**
     * The stored values of the encounter, or null when none are stored.
     */
    public function find(int $pid, int $encounter): ?StoredPanel;

    /**
     * Stores the values for the encounter, replacing earlier ones. Both null removes any stored row.
     *
     * @param string $userId the acting user id of the check
     * @param \DateTimeImmutable $at when the check ran
     */
    public function remember(
        int $pid,
        int $encounter,
        ?string $claimType,
        ?string $careSetting,
        string $userId,
        \DateTimeImmutable $at,
    ): void;
}
