<?php

/**
 * Drops the stale demo entries of the patient token override map before the demo patients are seeded again.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

use OpenEMR\Modules\OmniSyn\Settings\SettingsRepository;
use OpenEMR\Modules\OmniSyn\Settings\SettingsRepositoryInterface;

final readonly class DemoOverrideCleaner
{
    public function __construct(
        private SettingsRepositoryInterface $repository,
        private DemoPatientPurger $patients,
    ) {
    }

    /**
     * Removes the entries whose pid was just deleted, and the entries for a catalogue token whose pid no longer has a
     * patient. Entries for any other token or for a pid that still exists are left as they are, and nothing is
     * written when nothing is removed.
     *
     * @param list<int> $deletedPids
     * @return int entries removed
     */
    public function clean(array $deletedPids): int
    {
        $overrides = $this->repository->load()->patientTokenOverrides;
        $catalogue = DemoPatients::pubpids();
        $deleted = array_flip($deletedPids);
        $candidates = array_keys($overrides);
        $present = array_flip($this->patients->pidsPresent($candidates));
        $removed = 0;
        foreach ($overrides as $pid => $token) {
            $stale = array_key_exists($pid, $deleted) || (in_array($token, $catalogue, true) && !array_key_exists($pid, $present));
            if ($stale) {
                unset($overrides[$pid]);
                $removed++;
            }
        }
        if ($removed > 0) {
            $this->repository->save(
                [SettingsRepository::KEY_TOKEN_OVERRIDES => json_encode($overrides, JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT)],
                null
            );
        }
        return $removed;
    }
}
