<?php

/**
 * Provisioning step 5: synthetic demo billing codes (the band codes and, when a dataset is given, the code lists: TOSP,
 * service and diagnosis codes, prices, fee-sheet categories), patients and token overrides. The one place that decides
 * which codes are seeded; Provisioner and the demo reset both call it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

use OpenEMR\Modules\OmniSyn\Provision\Catalogue\CatalogueExtras;
use OpenEMR\Modules\OmniSyn\Provision\Catalogue\CodeEntry;
use OpenEMR\Modules\OmniSyn\Provision\Catalogue\CodeLists;
use OpenEMR\Modules\OmniSyn\Provision\Catalogue\FeeOverlay;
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

    /** Code types the code lists need switched on to be visible in the fee sheet. */
    private const ACTIVATED_TYPES = ['CPT4', 'HCPCS', 'ICD10'];
    private const DIAGNOSIS_TABLE = 'icd10_dx_order_code';

    /**
     * @param ?CodeLists $codeLists the code lists with their extras; with null only the band codes are seeded
     * @param ?ResetTransaction $transaction wraps the code writes; a caller that already holds the one transaction (the
     *                                       demo reset) passes one that runs the work as it is; null runs them directly
     * @param ?FeeOverlayStore $feeStore with $feeOverlay, fills the fees the code list files leave empty; null skips the step
     * @param ?FeeOverlay $feeOverlay the fees to fill; null skips the step
     */
    public function __construct(
        private CodeStore $codes,
        private DemoPatientStore $patients,
        private SettingsRepositoryInterface $repository,
        private SettingsRules $rules,
        private ClockInterface $clock,
        private ?CodeLists $codeLists = null,
        private ?ResetTransaction $transaction = null,
        private ?FeeOverlayStore $feeStore = null,
        private ?FeeOverlay $feeOverlay = null,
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

    /**
     * How many code rows a seed run would add now: the number of entries (band codes, plus the code list codes when
     * there is a dataset) that do not exist yet under a code type the site has. Read only.
     */
    public function missingCodeCount(): int
    {
        $missing = 0;
        foreach ($this->entriesByType() as $typeKey => $entries) {
            $typeId = $this->codes->typeId($typeKey);
            if ($typeId === null) {
                continue;
            }
            $existing = $this->codes->existingCodes($typeId);
            foreach ($entries as $entry) {
                if (!isset($existing[strtolower($entry->code)])) {
                    $missing++;
                }
            }
        }
        return $missing;
    }

    /**
     * The single insert-if-missing path for every code: an existing row is never changed or deleted.
     */
    private function seedCodes(ProvisionReport $report): ProvisionReport
    {
        if ($this->transaction === null) {
            return $this->writeCodes($report);
        }
        return $this->transaction->run(fn(): ProvisionReport => $this->writeCodes($report));
    }

    private function writeCodes(ProvisionReport $report): ProvisionReport
    {
        $lists = $this->codeLists;
        if ($lists !== null) {
            foreach (self::ACTIVATED_TYPES as $typeKey) {
                $report = $report->with(Step::Demo, 'codes.activate.' . $typeKey, $this->activate($lists->extras, $typeKey));
            }
            $report = $report->with(Step::Demo, 'codes.superbill', $this->seedCategories($lists));
        }

        $prices = 0;
        $anyType = false;
        foreach ($this->entriesByType() as $typeKey => $entries) {
            $name = $typeKey === DemoPatients::CODE_TYPE_KEY ? 'codes' : 'codes.' . strtolower($typeKey);
            $typeId = $this->codes->typeId($typeKey);
            if ($typeId === null) {
                $report = $report->with(Step::Demo, $name, Outcome::Skipped);
                continue;
            }
            $anyType = true;
            $existing = $this->codes->existingCodes($typeId);
            $added = false;
            foreach ($entries as $entry) {
                if (isset($existing[strtolower($entry->code)])) {
                    continue;
                }
                $id = $this->codes->insertEntry($entry, $typeId);
                $added = true;
                if ($lists !== null && $entry->fee !== null) {
                    $lists->extras->insertPrice($id, $entry->fee);
                    $prices++;
                }
            }
            $report = $report->with(Step::Demo, $name, $added ? Outcome::Applied : Outcome::AlreadyPresent);
        }
        if ($lists === null) {
            return $report;
        }
        $report = $report->with(Step::Demo, 'codes.prices', !$anyType ? Outcome::Skipped : ($prices > 0 ? Outcome::Applied : Outcome::AlreadyPresent));
        $report = $report->with(Step::Demo, 'codes.icd10', $this->seedDiagnoses($lists));
        return $this->feeStore === null || $this->feeOverlay === null ? $report : $report->with(Step::Demo, 'codes.fees', $this->applyFeeOverlay($this->feeStore, $this->feeOverlay));
    }

    /**
     * Gives a seeded code the fee the code list files lack. Only a code with no fee and no standard price gets one, and
     * only an empty category is filled, so a value an admin set (0.00 included) is never changed and a re-run writes
     * nothing. Repairs a stack seeded before the overlay existed.
     */
    private function applyFeeOverlay(FeeOverlayStore $store, FeeOverlay $overlay): Outcome
    {
        $typeIds = [];
        $anyType = false;
        $written = false;
        foreach ($overlay->entries() as $entry) {
            if (!array_key_exists($entry->typeKey, $typeIds)) {
                $typeIds[$entry->typeKey] = $this->codes->typeId($entry->typeKey);
            }
            $typeId = $typeIds[$entry->typeKey];
            if ($typeId === null) {
                continue;
            }
            $anyType = true;
            $stored = $store->find($entry->code, $typeId);
            if ($stored === null) {
                continue;
            }
            if ($stored->isFeeMissing()) {
                $store->fillFee($stored->codeId, $entry->fee);
                $written = true;
            }
            if ($entry->superbill !== '' && $stored->superbill === '') {
                $store->fillSuperbill($stored->codeId, $entry->superbill);
                $written = true;
            }
        }
        return !$anyType ? Outcome::Skipped : ($written ? Outcome::Applied : Outcome::AlreadyPresent);
    }

    /**
     * Band codes first, then the code list codes, grouped by code type in first-seen order.
     *
     * @return array<string, list<CodeEntry>>
     */
    private function entriesByType(): array
    {
        $entries = [];
        foreach (DemoPatients::CODES as $code) {
            $entries[] = new CodeEntry(DemoPatients::CODE_TYPE_KEY, $code, 'OmniSyn demo code ' . $code, '', null, '');
        }
        if ($this->codeLists !== null) {
            $entries = [...$entries, ...$this->codeLists->dataset->tosp(), ...$this->codeLists->dataset->services()];
        }
        $byType = [];
        foreach ($entries as $entry) {
            $byType[$entry->typeKey][] = $entry;
        }
        return $byType;
    }

    private function activate(CatalogueExtras $extras, string $typeKey): Outcome
    {
        if ($this->codes->typeId($typeKey) === null) {
            return Outcome::Skipped;
        }
        return $extras->activateCodeType($typeKey) ? Outcome::Applied : Outcome::AlreadyPresent;
    }

    private function seedDiagnoses(CodeLists $lists): Outcome
    {
        if (!$lists->extras->tableExists(self::DIAGNOSIS_TABLE)) {
            return Outcome::Skipped;
        }
        $added = false;
        foreach ($lists->dataset->diagnoses() as $diagnosis) {
            if ($lists->extras->diagnosisExists($diagnosis->formattedCode)) {
                continue;
            }
            $lists->extras->insertDiagnosis($diagnosis);
            $added = true;
        }
        return $added ? Outcome::Applied : Outcome::AlreadyPresent;
    }

    private function seedCategories(CodeLists $lists): Outcome
    {
        $added = false;
        foreach ($lists->dataset->superbill() as $option) {
            if ($lists->extras->superbillExists($option->optionId)) {
                continue;
            }
            $lists->extras->insertSuperbill($option);
            $added = true;
        }
        return $added ? Outcome::Applied : Outcome::AlreadyPresent;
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
