<?php

/**
 * Removes the synthetic demo patients and the rows that depend on them. The table list follows the patient branch of
 * interface/patient_file/deleter.php, with hard deletes for the synthetic rows; that script is procedural, prints and
 * dies, so it cannot be called from here.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

use OpenEMR\Common\Database\QueryUtils;

final class QueryUtilsDemoPatientPurger implements DemoPatientPurger
{
    /** Tables whose rows are all deleted by one patient key column, table => column. */
    private const BY_PATIENT_KEY = [
        'billing' => 'pid',
        'pnotes' => 'pid',
        'prescriptions' => 'patient_id',
        'claims' => 'patient_id',
        'payments' => 'pid',
        'ar_activity' => 'pid',
        'immunizations' => 'patient_id',
        'issue_encounter' => 'pid',
        'transactions' => 'pid',
        'employer_data' => 'pid',
        'history_data' => 'pid',
        'insurance_data' => 'pid',
        'patient_history' => 'pid',
        'patient_review_request' => 'pid',
        'patient_statements' => 'pid',
        'lists_touch' => 'pid',
        'shared_attributes' => 'pid',
        'amc_misc_data' => 'pid',
        'amendments' => 'pid',
        'ar_session' => 'patient_id',
        'batchcom' => 'patient_id',
        'care_teams' => 'pid',
        'ccda' => 'pid',
        'clinical_plans' => 'pid',
        'clinical_rules' => 'pid',
        'clinical_rules_log' => 'pid',
        'dated_reminders' => 'pid',
        'document_templates' => 'pid',
        'erx_ttl_touch' => 'patient_id',
        'notification_log' => 'pid',
        'onetime_auth' => 'pid',
        'onsite_documents' => 'pid',
        'onsite_portal_activity' => 'patient_id',
        'onsite_signatures' => 'pid',
        'patient_access_onsite' => 'pid',
        'patient_birthday_alert' => 'pid',
        'patient_care_experience_preferences' => 'patient_id',
        'patient_reminders' => 'pid',
        'patient_tracker' => 'pid',
        'patient_treatment_intervention_preferences' => 'patient_id',
        'pro_assessments' => 'patient_id',
        'questionnaire_response' => 'patient_id',
        'report_itemized' => 'pid',
        'rule_patient_data' => 'pid',
        'task' => 'patient_id',
        'therapy_groups_participant_attendance' => 'pid',
        'therapy_groups_participants' => 'pid',
        'voids' => 'patient_id',
        'external_encounters' => 'ee_pid',
        'external_procedures' => 'ep_pid',
        'documents_legal_detail' => 'dld_pid',
        'immunization_observation' => 'imo_pid',
        'medex_outgoing' => 'msg_pid',
        'medex_recalls' => 'r_pid',
        'oe_faxsms_queue' => 'patient_id',
    ];
    /**
     * Child rows that carry no patient key of their own, deleted before their parent rows:
     * child table => [child column, parent table, parent column, parent patient key column].
     */
    private const CHILD_TABLES = [
        'amendments_history' => ['amendment_id', 'amendments', 'amendment_id', 'pid'],
        'care_team_member' => ['care_team_id', 'care_teams', 'id', 'pid'],
        'patient_tracker_element' => ['pt_tracker_id', 'patient_tracker', 'id', 'pid'],
        'lbt_data' => ['form_id', 'transactions', 'id', 'pid'],
        // person_patient_link.patient_id is patient_data.id (the row id), not the pid.
        'person_patient_link' => ['patient_id', 'patient_data', 'id', 'pid'],
    ];
    /** @var array<string, bool> per run cache of table and column presence, keyed by "table" or "table.column" */
    private array $present = [];

    /** Visit rows that have their own tables handled below, not as form_<formdir> tables. */
    private const VISIT_FORM_DIRS = ['newpatient', 'newGroupEncounter'];

    public function demoPatientPids(): array
    {
        [$identity, $binds] = $this->identityCondition();
        $rows = QueryUtils::fetchRecords(
            $this->fill(
                <<<'SQL'
                SELECT pid FROM patient_data
                WHERE __IDENTITY__
                ORDER BY pid
                SQL,
                ['__IDENTITY__' => $identity]
            ),
            $binds
        );
        return $this->intList($rows, 'pid');
    }

    public function hasPubpidConflict(): bool
    {
        $pubpids = DemoPatients::pubpids();
        $in = $this->placeholders($pubpids);
        $any = QueryUtils::fetchSingleValue(
            $this->fill(
                <<<'SQL'
                SELECT COUNT(*) AS n FROM patient_data
                WHERE pubpid IN (__PIDS__)
                SQL,
                ['__PIDS__' => $in]
            ),
            'n',
            $pubpids
        );
        [$identity, $binds] = $this->identityCondition();
        $demo = QueryUtils::fetchSingleValue(
            $this->fill(
                <<<'SQL'
                SELECT COUNT(*) AS n FROM patient_data
                WHERE __IDENTITY__
                SQL,
                ['__IDENTITY__' => $identity]
            ),
            'n',
            $binds
        );
        return $this->number($any) !== $this->number($demo);
    }

    public function hasUnsupportedForms(array $pids): bool
    {
        if ($pids === []) {
            return false;
        }
        $in = $this->placeholders($pids);
        $dirs = $this->placeholders(self::UNSUPPORTED_FORM_DIRS);
        $count = QueryUtils::fetchSingleValue(
            $this->fill(
                <<<'SQL'
                SELECT COUNT(*) AS n FROM forms
                WHERE pid IN (__PIDS__) AND formdir IN (__DIRS__)
                SQL,
                ['__PIDS__' => $in, '__DIRS__' => $dirs]
            ),
            'n',
            [...$pids, ...self::UNSUPPORTED_FORM_DIRS]
        );
        $orders = QueryUtils::fetchSingleValue(
            $this->fill(
                <<<'SQL'
                SELECT COUNT(*) AS n FROM procedure_order
                WHERE patient_id IN (__PIDS__)
                SQL,
                ['__PIDS__' => $in]
            ),
            'n',
            $pids
        );
        return $this->number($count) + $this->number($orders) > 0;
    }

    public function encounters(array $pids): array
    {
        if ($pids === []) {
            return [];
        }
        $in = $this->placeholders($pids);
        $rows = QueryUtils::fetchRecords(
            $this->fill(
                <<<'SQL'
                SELECT pid, encounter FROM form_encounter
                WHERE pid IN (__PIDS__)
                UNION
                SELECT pid, encounter FROM forms
                WHERE pid IN (__PIDS__) AND encounter IS NOT NULL
                SQL,
                ['__PIDS__' => $in]
            ),
            [...$pids, ...$pids]
        );
        $pairs = [];
        foreach ($rows as $row) {
            if (is_numeric($row['pid'] ?? null) && is_numeric($row['encounter'] ?? null)) {
                $pairs[] = ['pid' => (int) $row['pid'], 'encounter' => (int) $row['encounter']];
            }
        }
        return $pairs;
    }

    public function pidsPresent(array $pids): array
    {
        if ($pids === []) {
            return [];
        }
        $in = $this->placeholders($pids);
        $rows = QueryUtils::fetchRecords(
            $this->fill(
                <<<'SQL'
                SELECT DISTINCT pid FROM patient_data
                WHERE pid IN (__PIDS__)
                SQL,
                ['__PIDS__' => $in]
            ),
            $pids
        );
        return $this->intList($rows, 'pid');
    }

    public function purge(array $pids): array
    {
        if ($pids === []) {
            return [];
        }
        $this->assertDemoPatients($pids);
        $counts = [];
        $in = $this->placeholders($pids);

        // Resolved first: the checks need the demo contacts and links that are deleted below.
        $personIds = $this->exclusivePersonIds($pids);
        $personUuids = $this->personUuids($personIds);
        $this->purgeFormData($pids, $counts);
        $this->purgeContacts('patient_data', $pids, $counts);
        $this->purgeContacts('person', $personIds, $counts);
        foreach (self::CHILD_TABLES as $table => [$column, $parent, $parentColumn, $parentKey]) {
            if (
                !$this->columnExists($table, $column)
                || !$this->columnExists($parent, $parentColumn)
                || !$this->columnExists($parent, $parentKey)
            ) {
                continue;
            }
            // Every name is a literal of this class; the pids are bound.
            $this->deleteRows(
                $counts,
                $table,
                '`' . $column . '` IN (SELECT `' . $parentColumn . '` FROM `' . $parent . '` WHERE `' . $parentKey . '` IN (' . $in . '))',
                $pids
            );
        }
        foreach (self::BY_PATIENT_KEY as $table => $column) {
            if (!$this->columnExists($table, $column)) {
                continue;
            }
            $this->deleteRows($counts, $table, '`' . $column . '` IN (' . $in . ')', $pids);
        }
        $this->purgeDrugSales($pids, $counts);
        // pc_pid is text and holds the plain number OpenEMR writes for an integer pid.
        $calendar = array_map(static fn(int $pid): string => (string) $pid, $pids);
        $this->deleteRows($counts, 'openemr_postcalendar_events', '`pc_pid` IN (' . $this->placeholders($calendar) . ')', $calendar);
        $this->purgeLists($pids, $counts);
        $this->purgeDocuments($pids, $counts);
        if ($personIds !== []) {
            $this->deleteRows($counts, 'person', '`id` IN (' . $this->placeholders($personIds) . ')', $personIds);
            foreach ($personUuids as $uuid) {
                $this->deleteRows($counts, 'uuid_registry', '`table_name` = ? AND `uuid` = ?', ['person', $uuid]);
            }
        }

        $uuids = $this->registryUuids($pids);
        $this->deleteRows($counts, 'forms', '`pid` IN (' . $in . ')', $pids);
        $this->deleteRows($counts, 'form_encounter', '`pid` IN (' . $in . ')', $pids);
        $this->deleteRows($counts, 'patient_data', '`pid` IN (' . $in . ')', $pids);
        foreach ($uuids as $table => $values) {
            foreach ($values as $uuid) {
                $this->deleteRows($counts, 'uuid_registry', '`table_name` = ? AND `uuid` = ?', [$table, $uuid]);
            }
        }
        return $counts;
    }

    /**
     * @param list<int> $pids
     */
    private function assertDemoPatients(array $pids): void
    {
        [$identity, $binds] = $this->identityCondition();
        $in = $this->placeholders($pids);
        $matched = QueryUtils::fetchSingleValue(
            $this->fill(
                <<<'SQL'
                SELECT COUNT(DISTINCT pid) AS n FROM patient_data
                WHERE pid IN (__PIDS__) AND (__IDENTITY__)
                SQL,
                ['__PIDS__' => $in, '__IDENTITY__' => $identity]
            ),
            'n',
            [...$pids, ...$binds]
        );
        $present = count($this->pidsPresent($pids));
        if ($this->number($matched) !== $present) {
            throw new \RuntimeException('A record to delete is not a demo patient.');
        }
    }

    /**
     * @param list<int> $pids
     * @param array<string, int> $counts
     */
    private function purgeFormData(array $pids, array &$counts): void
    {
        $in = $this->placeholders($pids);
        $forms = QueryUtils::fetchRecords(
            $this->fill(
                <<<'SQL'
                SELECT formdir, form_id FROM forms
                WHERE pid IN (__PIDS__)
                SQL,
                ['__PIDS__' => $in]
            ),
            $pids
        );
        /** @var array<string, list<int>> $byDir form directory => form_id values of the demo forms */
        $byDir = [];
        foreach ($forms as $form) {
            $formdir = $form['formdir'] ?? null;
            $formId = $form['form_id'] ?? null;
            if (!is_string($formdir) || !is_numeric($formId) || in_array($formdir, self::VISIT_FORM_DIRS, true)) {
                continue;
            }
            if (str_starts_with($formdir, 'LBF')) {
                $this->deleteRows($counts, 'lbf_data', '`form_id` = ?', [(int) $formId]);
                continue;
            }
            // Only a plain lower case form name that has its own table; the name never reaches SQL otherwise.
            if (preg_match('/^[a-z0-9_]+$/D', $formdir) !== 1 || !$this->tableExists('form_' . $formdir)) {
                continue;
            }
            if ($formdir === 'vitals') {
                $this->purgeVitalDetails((int) $formId, $pids, $counts);
            }
            $byDir[$formdir][] = (int) $formId;
        }
        foreach ($byDir as $formdir => $formIds) {
            $this->purgeFormTable('form_' . $formdir, array_values(array_unique($formIds)), $pids, $counts);
        }
    }

    /**
     * Core deletes form_<dir> rows by id = forms.form_id. Tables such as form_clinical_notes and form_observation use
     * form_id as a group key with several rows per visit form, so those rows are deleted by form_id as well. A table
     * that has a pid column is only touched for the demo pids, so an id that merely equals a form_id cannot remove
     * another patient's row; a table with a form_id but no pid column is deleted by form_id only.
     *
     * @param list<int> $formIds
     * @param list<int> $pids
     * @param array<string, int> $counts
     */
    private function purgeFormTable(string $table, array $formIds, array $pids, array &$counts): void
    {
        $ids = $this->placeholders($formIds);
        $guard = '';
        $binds = [];
        if ($this->columnExists($table, 'pid')) {
            $guard = ' AND `pid` IN (' . $this->placeholders($pids) . ')';
            $binds = $pids;
        }
        $hasGroupKey = $this->columnExists($table, 'form_id');
        if ($hasGroupKey) {
            $this->deleteRows($counts, $table, '`form_id` IN (' . $ids . ')' . $guard, [...$formIds, ...$binds]);
        }
        if (!$hasGroupKey || $guard !== '') {
            $this->deleteRows($counts, $table, '`id` IN (' . $ids . ')' . $guard, [...$formIds, ...$binds]);
        }
    }

    /**
     * The contact rows of an owner kind (contact.foreign_id is the pid for foreign_table_name patient_data, the person
     * id for person) with their addresses, telecoms and relations, and the relations other contacts have to the owner.
     * $table is one of two literals of this class.
     *
     * @param 'patient_data'|'person' $table
     * @param list<int> $ids
     * @param array<string, int> $counts
     */
    private function purgeContacts(string $table, array $ids, array &$counts): void
    {
        if ($ids === [] || !$this->columnExists('contact', 'foreign_table_name') || !$this->columnExists('contact', 'foreign_id')) {
            return;
        }
        $in = $this->placeholders($ids);
        $owner = '`foreign_table_name` = \'' . $table . '\' AND `foreign_id` IN (' . $in . ')';
        $own = '`contact_id` IN (SELECT `id` FROM `contact` WHERE ' . $owner . ')';
        if ($this->columnExists('contact_address', 'contact_id') && $this->columnExists('addresses', 'id')) {
            // An address row is only removed when no other contact still uses it.
            $this->deleteRows(
                $counts,
                'addresses',
                '`id` IN (SELECT `address_id` FROM `contact_address` WHERE ' . $own . ')'
                . ' AND `id` NOT IN (SELECT `address_id` FROM `contact_address` WHERE NOT (' . $own . '))',
                [...$ids, ...$ids]
            );
            $this->deleteRows($counts, 'contact_address', $own, $ids);
        }
        if ($this->columnExists('contact_telecom', 'contact_id')) {
            $this->deleteRows($counts, 'contact_telecom', $own, $ids);
        }
        if ($this->columnExists('contact_relation', 'contact_id') && $this->columnExists('contact_relation', 'target_id')) {
            $this->deleteRows(
                $counts,
                'contact_relation',
                '(' . $own . ') OR (`target_table` = \'' . $table . '\' AND `target_id` IN (' . $in . '))',
                [...$ids, ...$ids]
            );
        }
        $this->deleteRows($counts, 'contact', $owner, $ids);
    }

    /**
     * Core's getOrCreatePersonForPatient makes one person per patient, linked by person_patient_link.patient_id =
     * patient_data.id. A person is only removed when every link it has is to a demo patient and no contact that is
     * neither a demo patient's nor its own relates to it.
     *
     * @param list<int> $pids
     * @return list<int>
     */
    private function exclusivePersonIds(array $pids): array
    {
        if (
            !$this->tableExists('person')
            || !$this->columnExists('person_patient_link', 'person_id')
            || !$this->columnExists('person_patient_link', 'patient_id')
        ) {
            return [];
        }
        $in = $this->placeholders($pids);
        $demoRows = '(SELECT `id` FROM `patient_data` WHERE `pid` IN (' . $in . '))';
        $candidates = $this->intList(QueryUtils::fetchRecords(
            'SELECT DISTINCT `person_id` FROM `person_patient_link` WHERE `patient_id` IN ' . $demoRows
            . ' AND `person_id` NOT IN (SELECT `person_id` FROM `person_patient_link` WHERE `patient_id` NOT IN ' . $demoRows . ')',
            [...$pids, ...$pids]
        ), 'person_id');
        if ($candidates === [] || !$this->columnExists('contact_relation', 'target_id') || !$this->columnExists('contact', 'foreign_id')) {
            return $candidates;
        }
        $cand = $this->placeholders($candidates);
        $shared = $this->intList(QueryUtils::fetchRecords(
            'SELECT DISTINCT cr.`target_id` AS person_id FROM `contact_relation` cr JOIN `contact` c ON c.`id` = cr.`contact_id`'
            . ' WHERE cr.`target_table` = \'person\' AND cr.`target_id` IN (' . $cand . ')'
            . ' AND NOT (c.`foreign_table_name` = \'patient_data\' AND c.`foreign_id` IN (' . $in . '))'
            . ' AND NOT (c.`foreign_table_name` = \'person\' AND c.`foreign_id` IN (' . $cand . '))',
            [...$candidates, ...$pids, ...$candidates]
        ), 'person_id');
        return array_values(array_diff($candidates, $shared));
    }

    /**
     * @param list<int> $personIds
     * @return list<string> binary uuids
     */
    private function personUuids(array $personIds): array
    {
        if ($personIds === [] || !$this->columnExists('person', 'uuid')) {
            return [];
        }
        $out = [];
        foreach (QueryUtils::fetchRecords('SELECT `uuid` FROM `person` WHERE `id` IN (' . $this->placeholders($personIds) . ') AND `uuid` IS NOT NULL', $personIds) as $row) {
            $uuid = $row['uuid'] ?? null;
            if (is_string($uuid) && $uuid !== '') {
                $out[] = $uuid;
            }
        }
        return $out;
    }

    /**
     * form_vital_details.form_id is form_vitals.id and the table has no patient key, so it goes before its parent
     * rows, which are deleted with the other form data.
     *
     * @param list<int> $pids
     * @param array<string, int> $counts
     */
    private function purgeVitalDetails(int $formId, array $pids, array &$counts): void
    {
        if (!$this->columnExists('form_vital_details', 'form_id') || !$this->tableExists('form_vitals')) {
            return;
        }
        $guard = '';
        $binds = [$formId];
        if ($this->columnExists('form_vitals', 'pid')) {
            $guard = ' AND `form_id` IN (SELECT `id` FROM `form_vitals` WHERE `pid` IN (' . $this->placeholders($pids) . '))';
            $binds = [$formId, ...$pids];
        }
        $this->deleteRows($counts, 'form_vital_details', '`form_id` = ?' . $guard, $binds);
    }

    /**
     * Puts stock back, as core does, then deletes the sales.
     *
     * @param list<int> $pids
     * @param array<string, int> $counts
     */
    private function purgeDrugSales(array $pids, array &$counts): void
    {
        $in = $this->placeholders($pids);
        QueryUtils::sqlStatementThrowException(
            $this->fill(
                <<<'SQL'
                UPDATE drug_sales AS ds, drug_inventory AS di
                SET di.on_hand = di.on_hand + ds.quantity
                WHERE ds.pid IN (__PIDS__) AND ds.encounter != 0 AND di.inventory_id = ds.inventory_id
                SQL,
                ['__PIDS__' => $in]
            ),
            $pids
        );
        $this->deleteRows($counts, 'drug_sales', '`pid` IN (' . $in . ')', $pids);
    }

    /**
     * @param list<int> $pids
     * @param array<string, int> $counts
     */
    private function purgeLists(array $pids, array &$counts): void
    {
        $in = $this->placeholders($pids);
        $ids = $this->intList(QueryUtils::fetchRecords(
            $this->fill(
                <<<'SQL'
                SELECT id FROM lists
                WHERE pid IN (__PIDS__)
                SQL,
                ['__PIDS__' => $in]
            ),
            $pids
        ), 'id');
        if ($ids !== []) {
            $this->deleteRows($counts, 'lists_medication', '`list_id` IN (' . $this->placeholders($ids) . ')', $ids);
        }
        $this->deleteRows($counts, 'lists', '`pid` IN (' . $in . ')', $pids);
    }

    /**
     * Documents are flagged deleted, not removed, and the files stay on disk, as core does for ONC. The row's
     * foreign_id is set to 0 so a patient that is later given the same pid does not inherit it.
     *
     * @param list<int> $pids
     * @param array<string, int> $counts
     */
    private function purgeDocuments(array $pids, array &$counts): void
    {
        $in = $this->placeholders($pids);
        $ids = $this->intList(QueryUtils::fetchRecords(
            $this->fill(
                <<<'SQL'
                SELECT id FROM documents
                WHERE foreign_id IN (__PIDS__)
                SQL,
                ['__PIDS__' => $in]
            ),
            $pids
        ), 'id');
        if ($ids === []) {
            return;
        }
        $docIn = $this->placeholders($ids);
        QueryUtils::sqlStatementThrowException(
            $this->fill(
                <<<'SQL'
                UPDATE documents SET deleted = 1, foreign_id = 0
                WHERE id IN (__IDS__) AND foreign_id IN (__PIDS__)
                SQL,
                ['__IDS__' => $docIn, '__PIDS__' => $in]
            ),
            [...$ids, ...$pids]
        );
        $counts['documents'] = ($counts['documents'] ?? 0) + count($ids);
        $this->deleteRows($counts, 'categories_to_documents', '`document_id` IN (' . $docIn . ')', $ids);
        $this->deleteRows($counts, 'gprelations', '`type1` = 1 AND `id1` IN (' . $docIn . ')', $ids);
    }

    /**
     * @param list<int> $pids
     * @return array<string, list<string>> registry table name => uuids (binary) of the rows about to be deleted
     */
    private function registryUuids(array $pids): array
    {
        $in = $this->placeholders($pids);
        $out = ['patient_data' => [], 'form_encounter' => []];
        foreach (array_keys($out) as $table) {
            $rows = QueryUtils::fetchRecords('SELECT uuid FROM `' . $table . '` WHERE pid IN (' . $in . ') AND uuid IS NOT NULL', $pids);
            foreach ($rows as $row) {
                $uuid = $row['uuid'] ?? null;
                if (is_string($uuid) && $uuid !== '') {
                    $out[$table][] = $uuid;
                }
            }
        }
        return $out;
    }

    /**
     * @param array<string, int> $counts
     * @param list<int|string> $binds
     */
    private function deleteRows(array &$counts, string $table, string $where, array $binds): void
    {
        // $table is only ever a literal from this class (BY_PATIENT_KEY keys or fixed names) or 'form_' plus a formdir
        // that matched ^[a-z0-9_]+$ and was found in information_schema.tables. $where is built from fixed column
        // names and generated '?' placeholders; every value is bound. No request value reaches either string.
        $n = $this->number(QueryUtils::fetchSingleValue('SELECT COUNT(*) AS n FROM `' . $table . '` WHERE ' . $where, 'n', $binds));
        if ($n === 0) {
            return;
        }
        QueryUtils::sqlStatementThrowException('DELETE FROM `' . $table . '` WHERE ' . $where, $binds);
        $counts[$table] = ($counts[$table] ?? 0) + $n;
    }

    private function columnExists(string $table, string $column): bool
    {
        return $this->present[$table . '.' . $column] ??= $this->number(QueryUtils::fetchSingleValue(
            <<<'SQL'
            SELECT COUNT(*) AS n FROM information_schema.columns
            WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?
            SQL,
            'n',
            [$table, $column]
        )) > 0;
    }

    private function tableExists(string $table): bool
    {
        return $this->present[$table] ??= $this->tableInSchema($table);
    }

    private function tableInSchema(string $table): bool
    {
        $found = QueryUtils::fetchSingleValue(
            <<<'SQL'
            SELECT COUNT(*) AS n FROM information_schema.tables
            WHERE table_schema = DATABASE() AND table_name = ?
            SQL,
            'n',
            [$table]
        );
        return $this->number($found) > 0;
    }

    /**
     * @return array{string, list<string>} the SQL condition and its binds; byte-for-byte equality on all three fields
     */
    private function identityCondition(): array
    {
        $parts = [];
        $binds = [];
        foreach (DemoPatients::all() as $patient) {
            $parts[] = '(BINARY pubpid = ? AND BINARY fname = ? AND BINARY lname = ?)';
            array_push($binds, $patient->pubpid, $patient->firstName, $patient->lastName);
        }
        return [implode(' OR ', $parts), $binds];
    }

    /**
     * @param list<int|string> $values
     */
    private function placeholders(array $values): string
    {
        return implode(', ', array_fill(0, count($values), '?'));
    }

    /**
     * @param list<array<mixed>> $rows
     * @return list<int>
     */
    private function intList(array $rows, string $column): array
    {
        $out = [];
        foreach ($rows as $row) {
            $value = $row[$column] ?? null;
            if (is_numeric($value)) {
                $out[] = (int) $value;
            }
        }
        return $out;
    }

    /**
     * Fills the list markers of a statement; the values are only generated placeholder lists, never data.
     *
     * @param array<string, string> $lists marker => comma separated placeholders or condition text
     */
    private function fill(string $sql, array $lists): string
    {
        return strtr($sql, $lists);
    }

    private function number(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
