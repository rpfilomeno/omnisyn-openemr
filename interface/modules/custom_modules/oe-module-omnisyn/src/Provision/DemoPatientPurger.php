<?php

/**
 * Finds and removes the synthetic demo patients and the rows that depend on them.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Provision;

interface DemoPatientPurger
{
    /**
     * Tables the reset deletes from (or, for documents, flags deleted), each bound to the matched pids. The README
     * lists exactly these. Tables whose name starts with a COVERED_TABLE_PREFIXES entry are covered through the forms
     * rows (id = forms.form_id).
     * oe_faxsms_queue is covered by its patient_id column: a fax assigned to a demo patient holds that patient's numbers
     * and fax image, so leaving it would keep patient-linked data behind. The purger skips the table, or the column, when
     * the FaxSMS module or its patient-column upgrade is absent.
     */
    public const COVERED_TABLES = [
        'addresses',
        'amc_misc_data',
        'amendments',
        'amendments_history',
        'ar_activity',
        'ar_session',
        'batchcom',
        'billing',
        'care_team_member',
        'care_teams',
        'categories_to_documents',
        'ccda',
        'claims',
        'clinical_plans',
        'clinical_rules',
        'clinical_rules_log',
        'contact',
        'contact_address',
        'contact_relation',
        'contact_telecom',
        'dated_reminders',
        'document_templates',
        'documents',
        'documents_legal_detail',
        'drug_sales',
        'employer_data',
        'erx_ttl_touch',
        'external_encounters',
        'external_procedures',
        'form_encounter',
        'form_vital_details',
        'forms',
        'gprelations',
        'history_data',
        'immunization_observation',
        'immunizations',
        'insurance_data',
        'issue_encounter',
        'lbf_data',
        'lbt_data',
        'lists',
        'lists_medication',
        'lists_touch',
        'medex_outgoing',
        'medex_recalls',
        'notification_log',
        'oe_faxsms_queue',
        'omnisyn_encounter_panel',
        'omnisyn_outbox',
        'omnisyn_patient_sync',
        'onetime_auth',
        'onsite_documents',
        'onsite_portal_activity',
        'onsite_signatures',
        'openemr_postcalendar_events',
        'patient_access_onsite',
        'patient_birthday_alert',
        'patient_care_experience_preferences',
        'patient_data',
        'patient_history',
        'patient_reminders',
        'patient_review_request',
        'patient_statements',
        'patient_tracker',
        'patient_tracker_element',
        'patient_treatment_intervention_preferences',
        'payments',
        'person',
        'person_patient_link',
        'pnotes',
        'prescriptions',
        'pro_assessments',
        'questionnaire_response',
        'report_itemized',
        'rule_patient_data',
        'shared_attributes',
        'task',
        'therapy_groups_participant_attendance',
        'therapy_groups_participants',
        'transactions',
        'uuid_registry',
        'voids',
    ];

    public const COVERED_TABLE_PREFIXES = ['form_'];

    /**
     * Tables that carry a patient key and are left alone. Audit logs are kept on purpose. phone_numbers.foreign_id is
     * an owner id of the legacy insurance company and pharmacy records, not a patient key, so a delete by pid could
     * remove another owner's row. procedure_order is not purged: a demo patient with orders
     * makes the reset refuse. era_auto_post_claim only references a claim.
     */
    public const NOT_COVERED_TABLES = [
        'api_log',
        'audit_master',
        'direct_message_log',
        'era_auto_post_claim',
        'extended_log',
        'log',
        'log_comment_encrypt',
        'notes',
        'omnisyn_circuit',
        'payment_processing_audit',
        'phone_numbers',
        'procedure_order',
    ];

    /**
     * Visit form types core deletes through extra tables this reset does not handle; a demo patient with one makes the
     * reset refuse.
     */
    public const UNSUPPORTED_FORM_DIRS = ['eye_mag', 'physical_exam', 'procedure_order'];

    /**
     * Pids of the demo patients: pubpid, first name and last name all equal a catalogue entry, byte for byte.
     *
     * @return list<int>
     */
    public function demoPatientPids(): array;

    /**
     * Whether a catalogue pubpid is held by a record that is not a demo patient (another name, or another letter case).
     */
    public function hasPubpidConflict(): bool;

    /**
     * @param list<int> $pids
     * @return bool whether a patient has an unsupported visit form or any procedure order
     */
    public function hasUnsupportedForms(array $pids): bool;

    /**
     * @param list<int> $pids
     * @return list<array{pid: int, encounter: int}> every visit of these patients
     */
    public function encounters(array $pids): array;

    /**
     * @param list<int> $pids
     * @return list<int> the pids that still have a patient_data row
     */
    public function pidsPresent(array $pids): array;

    /**
     * Removes the patients and their dependent rows, every statement bound to the given pids. Throws when a pid is not
     * a demo patient. Opens no transaction.
     *
     * @param list<int> $pids
     * @return array<string, int> table name => rows deleted or flagged
     */
    public function purge(array $pids): array;
}
