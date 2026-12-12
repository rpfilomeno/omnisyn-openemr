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
    private const CODE_TYPE_KEY = 'CPT4';
    private const CODES = ['1B', '2B', '2C', '3A', '3B', '4A', '5A', '5B', 'MSP'];
    private const DEFAULT_RESIDENCY = 'Singaporean';
    private const SEX = 'Female';
    private const FIRST_NAME = 'Synthetic';

    /** Pubpid suffix and age in years; the residency value is the default unless one is named here. */
    private const PATIENTS = [
        'P01' => 38,
        'P03' => 56,
        'P06' => 29,
        'P07' => 44,
        'P09' => 7,
        'P10' => 35,
        'P13' => 58,
    ];
    /** Columns the demo patient insert sets itself (lower case; MySQL column names are case-insensitive). */
    private const INSERT_COLUMNS = [
        'id', 'pid', 'uuid', 'pubpid', 'fname', 'lname', 'dob', 'sex', 'date', 'regdate', 'created_by', 'updated_by',
        'active', 'inactive_reason', 'inactive_date',
    ];
    private const RESIDENCY_EXCEPTIONS = ['P07' => 'Permanent Resident'];

    public function __construct(
        private CodeStore $codes,
        private DemoPatientStore $patients,
        private SettingsRepositoryInterface $repository,
        private SettingsRules $rules,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param string|null $residencyField the stored residency field id, whose patient_data column gets the residency text
     */
    public function seed(?string $residencyField): ProvisionReport
    {
        // Checked first so that a refused run writes nothing at all, not even the demo codes.
        if ($residencyField !== null && in_array(strtolower($residencyField), self::INSERT_COLUMNS, true)) {
            return (new ProvisionReport())->with(Step::Demo, 'patients_residency_field_is_reserved_column', Outcome::Skipped);
        }
        $report = $this->seedCodes(new ProvisionReport());
        if ($residencyField === null || !$this->rules->isValidFieldId($residencyField) || !$this->patients->hasColumn($residencyField)) {
            return $report->with(Step::Demo, 'patients', Outcome::Skipped);
        }

        $pids = [];
        foreach (self::PATIENTS as $suffix => $age) {
            $pubpid = 'SYN-' . $suffix;
            $pid = $this->patients->findPid($pubpid);
            if ($pid !== null) {
                $report = $report->with(Step::Demo, 'patient.' . $pubpid, Outcome::AlreadyPresent);
            } else {
                $pid = $this->patients->create(
                    $pubpid,
                    self::FIRST_NAME,
                    $suffix,
                    $this->birthDate($age),
                    self::SEX,
                    $residencyField,
                    self::RESIDENCY_EXCEPTIONS[$suffix] ?? self::DEFAULT_RESIDENCY,
                );
                $report = $report->with(Step::Demo, 'patient.' . $pubpid, Outcome::Applied);
            }
            $pids[$pid] = $pubpid;
        }
        return $report->with(Step::Demo, 'token_overrides', $this->mergeOverrides($pids));
    }

    private function seedCodes(ProvisionReport $report): ProvisionReport
    {
        $typeId = $this->codes->typeId(self::CODE_TYPE_KEY);
        if ($typeId === null) {
            return $report->with(Step::Demo, 'codes', Outcome::Skipped);
        }
        $added = false;
        foreach (self::CODES as $code) {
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
     * Adds pid => pubpid where the pid has no override yet and the token is not used by another pid.
     *
     * @param array<int, string> $tokensByPid
     */
    private function mergeOverrides(array $tokensByPid): Outcome
    {
        $overrides = $this->repository->load()->patientTokenOverrides;
        $changed = false;
        foreach ($tokensByPid as $pid => $token) {
            if (array_key_exists($pid, $overrides) || in_array($token, $overrides, true) || $this->rules->overrideLine($pid . '=' . $token) === null) {
                continue;
            }
            $overrides[$pid] = $token;
            $changed = true;
        }
        if (!$changed) {
            return Outcome::AlreadyPresent;
        }
        $this->repository->save(
            [SettingsRepository::KEY_TOKEN_OVERRIDES => json_encode($overrides, JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT)],
            null
        );
        return Outcome::Applied;
    }
}
