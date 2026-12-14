<?php

/**
 * Provisioning step 5: synthetic demo billing codes, patients and token overrides.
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
use OpenEMR\Modules\OmniSyn\Settings\SettingsRules;
use Psr\Clock\ClockInterface;

final readonly class DemoSeeder
{
    /** Columns the demo patient insert sets itself (lower case; MySQL column names are case-insensitive). */
    private const INSERT_COLUMNS = [
        'id', 'pid', 'uuid', 'pubpid', 'fname', 'lname', 'dob', 'sex', 'date', 'regdate', 'created_by', 'updated_by',
        'active', 'inactive_reason', 'inactive_date',
    ];

    public function __construct(
        private CodeStore $codes,
        private DemoPatientStore $patients,
        private SettingsRepositoryInterface $repository,
        private SettingsRules $rules,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Whether the residency field names a column that the demo patient insert fills itself.
     */
    public static function isReservedColumn(string $field): bool
    {
        return in_array(strtolower($field), self::INSERT_COLUMNS, true);
    }

    /**
     * @param string|null $residencyField the stored residency field id, whose patient_data column gets the residency text
     */
    public function seed(?string $residencyField): ProvisionReport
    {
        // Checked first so that a refused run writes nothing at all, not even the demo codes.
        if ($residencyField !== null && self::isReservedColumn($residencyField)) {
            return (new ProvisionReport())->with(Step::Demo, 'patients_residency_field_is_reserved_column', Outcome::Skipped);
        }
        $report = $this->seedCodes(new ProvisionReport());
        if ($residencyField === null || !$this->rules->isValidFieldId($residencyField) || !$this->patients->hasColumn($residencyField)) {
            return $report->with(Step::Demo, 'patients', Outcome::Skipped);
        }

        $pids = [];
        foreach (DemoPatients::all() as $patient) {
            $pubpid = $patient->pubpid;
            $pid = $this->patients->findPid($pubpid);
            if ($pid !== null) {
                $report = $report->with(Step::Demo, 'patient.' . $pubpid, Outcome::AlreadyPresent);
            } else {
                $pid = $this->patients->create(
                    $pubpid,
                    $patient->firstName,
                    $patient->lastName,
                    $this->birthDate($patient->age),
                    DemoPatients::SEX,
                    $residencyField,
                    $patient->residency,
                );
                $report = $report->with(Step::Demo, 'patient.' . $pubpid, Outcome::Applied);
            }
            $pids[$pid] = $pubpid;
        }
        $report = $report->with(Step::Demo, 'residency_map', $this->mergeResidencyMap());
        return $this->mergeOverrides($report, $pids);
    }

    private function seedCodes(ProvisionReport $report): ProvisionReport
    {
        $typeId = $this->codes->typeId(DemoPatients::CODE_TYPE_KEY);
        if ($typeId === null) {
            return $report->with(Step::Demo, 'codes', Outcome::Skipped);
        }
        $added = false;
        foreach (DemoPatients::CODES as $code) {
            if ($this->codes->exists($code, $typeId)) {
                continue;
            }
            $this->codes->insert($code, $typeId, 'OmniSyn demo code ' . $code);
            $added = true;
        }
        return $report->with(Step::Demo, 'codes', $added ? Outcome::Applied : Outcome::AlreadyPresent);
    }

    /**
     * The date of birth that makes the patient exactly the given age today. A birthday on 29 February moves to the
     * 28th in a year without one, so the age is right on 29 February too.
     */
    private function birthDate(int $age): string
    {
        $today = $this->clock->now();
        $year = (int) $today->format('Y') - $age;
        $month = (int) $today->format('n');
        $firstOfMonth = $today->setDate($year, $month, 1);
        $day = min((int) $today->format('j'), (int) $firstOfMonth->format('t'));
        return $firstOfMonth->setDate($year, $month, $day)->format('Y-m-d');
    }

    /**
     * Adds the catalogue residency texts to the stored residency map where the text is absent; an entry already there
     * is never replaced.
     */
    private function mergeResidencyMap(): Outcome
    {
        $map = $this->repository->load()->residencyMap;
        $changed = false;
        foreach (DemoPatients::residencyMap() as $text => $code) {
            if (array_key_exists($text, $map)) {
                continue;
            }
            $map[$text] = $code;
            $changed = true;
        }
        if (!$changed) {
            return Outcome::AlreadyPresent;
        }
        $this->repository->save(
            [SettingsRepository::KEY_RESIDENCY_MAP => json_encode($map, JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT)],
            null
        );
        return Outcome::Applied;
    }

    /**
     * Adds pid => pubpid where the pid has no override yet and the token is not used by another pid. Every token that
     * is not added gets its own Skipped report entry.
     *
     * @param array<int, string> $tokensByPid
     */
    private function mergeOverrides(ProvisionReport $report, array $tokensByPid): ProvisionReport
    {
        $overrides = $this->repository->load()->patientTokenOverrides;
        $changed = false;
        foreach ($tokensByPid as $pid => $token) {
            if (array_key_exists($pid, $overrides) && $overrides[$pid] === $token) {
                continue;
            }
            if (array_key_exists($pid, $overrides) || in_array($token, $overrides, true) || $this->rules->overrideLine($pid . '=' . $token) === null) {
                $report = $report->with(Step::Demo, 'token_override.' . $token, Outcome::Skipped);
                continue;
            }
            $overrides[$pid] = $token;
            $changed = true;
        }
        if (!$changed) {
            return $report->with(Step::Demo, 'token_overrides', Outcome::AlreadyPresent);
        }
        $this->repository->save(
            [SettingsRepository::KEY_TOKEN_OVERRIDES => json_encode($overrides, JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT)],
            null
        );
        return $report->with(Step::Demo, 'token_overrides', Outcome::Applied);
    }
}
