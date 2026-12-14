<?php

/**
 * Closed allow-lists of body keys, copied from docs/omnisyn/openapi.json (v0.1.0).
 * Generated from the contract; a key outside these lists is never sent.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Mapping;

final class BodyAllowList
{
    /**
     * Keys of the claims/validate request body.
     *
     * @var list<string>
     */
    public const VALIDATE = [
        'patient_token',
        'claim_type',
        'care_setting',
        'gross_sgd',
        'service_date',
        'admission_token',
        'primary_diagnosis',
        'facility_id',
        'episode_token',
        'tosp_codes',
        'scheme',
        'cdmp_chronicity',
        'diagnosis_on_chronic_list',
        'at_enrolled_clinic',
        'line_items',
        'cancer_type',
        'active_primaries',
        'maf_applied_sgd',
        'cdl_drawn_month',
        'cancer_services_drawn_year',
        'service_class',
        'other_payer_paid_sgd',
        'accident_flag',
        'accident_ref',
        'accident_date',
        'accident_status',
        'accident_confirmed',
        'condition_type',
        'first_visit_date',
        'days_since_accident',
        'mc_days',
        'light_duty_days',
        'mom_ireport_ref',
        'employer_log_ref',
        'named_doctor',
        'valid_referral',
        'referral',
        'screening',
        'symptom_code',
        'procedure_intent',
        'exclusion',
        'exclusion_active',
        'mcaf_signed',
        'approved_log_sgd',
        'payer_order',
        'use_public_scheme',
        'scan_type',
        'service',
        'service_type',
        'benefit_type',
        'panel_specialist',
        'panel_provider',
        'pa_policy_id',
        'secondary_pa_policy_id',
        'claim_as_chronic',
        'encounter_ref',
    ];

    /**
     * Keys of one claims/validate line item.
     *
     * @var list<string>
     */
    public const LINE_ITEM = [
        'type',
        'drug_name',
        'drug_code',
        'code',
        'cancer_type',
        'indication',
        'amount',
    ];

    /**
     * Keys of one line item the module may send: the contract keys minus the free text ones
     * (drug_name, cancer_type, indication).
     *
     * @var list<string>
     */
    public const SENDABLE_LINE_ITEM = [
        'type',
        'amount',
        'code',
        'drug_code',
    ];

    /**
     * Keys of the patients PUT request body.
     *
     * @var list<string>
     */
    public const PATIENT = [
        'age',
        'residency',
        'gen_tier',
        'pchi_band',
        'chas_tier',
        'hsg_enrolled',
        'medisave_active',
        'medisave_balance',
        'cdmp_used_ytd',
        'scan_used_ytd',
        'flexi_used_ytd',
        'chas_used_ytd',
        'guardian_msv',
        'employer_plan',
        'corp_blocked',
        'personal_policy',
        'policy_start',
        'exclusion_active',
        'pa_policy_id',
        'pa_policy_secondary_id',
        'last_same_procedure_date',
        'active_primaries',
        'msv_month_used',
        'msv_month_start',
    ];

    /**
     * Keys of the events request body.
     *
     * @var list<string>
     */
    public const EVENT = [
        'kind',
        'encounter_ref',
        'reason',
        'occurred_at',
    ];

    /**
     * @param array<array-key, mixed> $body
     * @throws DisallowedFieldException when a key is outside the closed list
     */
    public function assertValidate(array $body): void
    {
        $this->assertKeys($body, self::VALIDATE, 'validate');
        $items = $body['line_items'] ?? [];
        if (!is_array($items)) {
            throw new DisallowedFieldException('line_items');
        }
        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new DisallowedFieldException('line_items[]');
            }
            $this->assertKeys($item, self::SENDABLE_LINE_ITEM, 'validate.line_items');
        }
    }

    /**
     * @param array<array-key, mixed> $body
     * @throws DisallowedFieldException
     */
    public function assertPatient(array $body): void
    {
        $this->assertKeys($body, self::PATIENT, 'patient');
    }

    /**
     * @param array<array-key, mixed> $body
     * @throws DisallowedFieldException
     */
    public function assertEvent(array $body): void
    {
        $this->assertKeys($body, self::EVENT, 'event');
    }

    /**
     * @param array<array-key, mixed> $body
     * @param list<string> $allowed
     * @throws DisallowedFieldException
     */
    private function assertKeys(array $body, array $allowed, string $where): void
    {
        foreach (array_keys($body) as $key) {
            if (!is_string($key) || !in_array($key, $allowed, true)) {
                throw new DisallowedFieldException($where);
            }
        }
    }
}
