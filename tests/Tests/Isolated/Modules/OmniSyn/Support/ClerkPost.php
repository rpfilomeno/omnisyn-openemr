<?php

/**
 * Turns a reference payload into the posted fields a clerk would leave behind (plan omnisyn-clerk-passthrough, section 2.4
 * wire names), and states the body the module is expected to build from them (criterion 2 rules).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

final class ClerkPost
{
    /** Keys that are not posted through omnisyn_extra: module-owned keys and the three existing panel controls. */
    private const NOT_EXTRA = ['patient_token', 'tosp_codes', 'primary_diagnosis', 'service_date', 'claim_type', 'care_setting', 'gross_sgd', 'line_items'];

    /** Line item keys the module must never send (free text). */
    public const REFUSED_LINE_KEYS = ['drug_name', 'cancer_type', 'indication'];

    /** Scenarios whose payload is identity by design and is never reproduced. */
    public const IDENTITY_IDS = ['S41', 'ERR-28'];

    /**
     * The typed text of a payload value: booleans as true/false, numbers as plain decimal text.
     */
    public static function text(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value)) {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        }
        if (is_string($value)) {
            return $value;
        }
        throw new \InvalidArgumentException('payload value has no typed text');
    }

    /**
     * @param array<string, mixed> $payload a reference payload
     * @return array{bill: list<array<string, string>>, omnisyn_claim_type?: string, omnisyn_care_setting?: string, omnisyn_gross_sgd?: string, omnisyn_extra: array<string, string>, omnisyn_lines: list<array<string, string>>}
     */
    public static function fromPayload(array $payload): array
    {
        $bill = [];
        $tosp = $payload['tosp_codes'] ?? [];
        if (is_array($tosp)) {
            foreach ($tosp as $code) {
                $bill[] = ['code_type' => 'CPT4', 'code' => is_string($code) ? $code : '', 'units' => '1'];
            }
        }
        $diagnosis = $payload['primary_diagnosis'] ?? null;
        if (is_string($diagnosis)) {
            $bill[] = ['code_type' => 'ICD10', 'code' => explode(' ', $diagnosis)[0], 'units' => '1'];
        }
        $post = ['bill' => $bill, 'omnisyn_extra' => [], 'omnisyn_lines' => []];
        foreach (['claim_type' => 'omnisyn_claim_type', 'care_setting' => 'omnisyn_care_setting'] as $key => $field) {
            if (isset($payload[$key]) && is_string($payload[$key])) {
                $post[$field] = $payload[$key];
            }
        }
        if (isset($payload['gross_sgd'])) {
            $post['omnisyn_gross_sgd'] = self::text($payload['gross_sgd']);
        }
        foreach ($payload as $key => $value) {
            if (!in_array($key, self::NOT_EXTRA, true)) {
                $post['omnisyn_extra'][$key] = self::text($value);
            }
        }
        $items = $payload['line_items'] ?? [];
        if (is_array($items)) {
            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $row = [];
                foreach (['type', 'amount', 'code', 'drug_code'] as $key) {
                    if (isset($item[$key])) {
                        $row[$key] = self::text($item[$key]);
                    }
                }
                $post['omnisyn_lines'][] = $row;
            }
        }
        return $post;
    }

    /**
     * The payload the body must equal, minus service_date, facility_id and encounter_ref, with the plan's declared exceptions
     * only: S31 without line drug_name and cancer_type; S33 and S35 primary_diagnosis is the code part.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public static function expectedBody(string $id, array $payload): array
    {
        unset($payload['service_date']);
        if ($id === 'S31' && is_array($payload['line_items'] ?? null)) {
            $items = [];
            foreach ($payload['line_items'] as $item) {
                if (is_array($item)) {
                    foreach (self::REFUSED_LINE_KEYS as $key) {
                        unset($item[$key]);
                    }
                }
                $items[] = $item;
            }
            $payload['line_items'] = $items;
        }
        if (($id === 'S33' || $id === 'S35') && is_string($payload['primary_diagnosis'] ?? null)) {
            $payload['primary_diagnosis'] = explode(' ', $payload['primary_diagnosis'])[0];
        }
        return $payload;
    }

    /**
     * Object keys sorted recursively, list order kept, for exact-value comparison that ignores key order.
     */
    public static function canonical(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $out = [];
        foreach ($value as $k => $v) {
            $out[$k] = self::canonical($v);
        }
        if (!array_is_list($out)) {
            ksort($out);
        }
        return $out;
    }
}
