<?php

/**
 * Decodes response bodies strictly against the contract's required keys and enums.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Client;

use OpenEMR\Modules\OmniSyn\Client\Dto\Advisory;
use OpenEMR\Modules\OmniSyn\Client\Dto\ClaimDetail;
use OpenEMR\Modules\OmniSyn\Client\Dto\ClaimResult;
use OpenEMR\Modules\OmniSyn\Client\Dto\ClerkItem;
use OpenEMR\Modules\OmniSyn\Client\Dto\EventResult;
use OpenEMR\Modules\OmniSyn\Client\Dto\PatientPutResult;
use OpenEMR\Modules\OmniSyn\Client\Dto\PingResult;
use OpenEMR\Modules\OmniSyn\Client\Dto\Settlement;
use OpenEMR\Modules\OmniSyn\Client\Dto\Task;
use OpenEMR\Modules\OmniSyn\Client\Dto\TasksResult;
use OpenEMR\Modules\OmniSyn\Client\Dto\Unpriced;

final class ResponseDecoder
{
    private const STATUSES = ['CLEARED', 'ADVISORY', 'BLOCKED', 'REFERRED', 'STATUTORY_OVERRIDE', 'UNPRICED'];

    /**
     * @return array<string, mixed>
     * @throws ResponseDecodeException
     */
    public function parseJson(string $body): array
    {
        try {
            $data = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new ResponseDecodeException('body');
        }
        if (!is_array($data) || (array_is_list($data) && $data !== [])) {
            throw new ResponseDecodeException('body');
        }
        $out = [];
        foreach ($data as $key => $value) {
            $out[(string) $key] = $value;
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $data
     * @throws ResponseDecodeException
     */
    public function claim(array $data): ClaimResult
    {
        $status = $this->string($data, 'status');
        if (!in_array($status, self::STATUSES, true)) {
            throw new ResponseDecodeException('status');
        }
        $errCodes = [];
        foreach ($this->list($data, 'err_codes') as $code) {
            if (!is_string($code)) {
                throw new ResponseDecodeException('err_codes');
            }
            $errCodes[] = $code;
        }
        $hitl = $data['hitl_task'] ?? null;
        $unpriced = $data['unpriced'] ?? null;
        return new ClaimResult(
            status: $status,
            errCodes: $errCodes,
            siTemplate: $this->string($data, 'si_template'),
            settlement: $this->settlement($this->map($data, 'settlement')),
            asOf: $this->string($data, 'as_of'),
            provenance: $this->string($data, 'provenance'),
            claimRef: $this->string($data, 'claim_ref'),
            source: $this->string($data, 'source'),
            encounterRef: $this->nullableString($data, 'encounter_ref'),
            hitlTask: is_array($hitl) ? $this->task($this->asMap($hitl, 'hitl_task')) : null,
            unpriced: is_array($unpriced) ? $this->unpriced($this->asMap($unpriced, 'unpriced')) : null,
            advisories: array_map($this->advisory(...), $this->optionalMaps($data, 'advisories')),
            blocking: array_map($this->clerkItem(...), $this->optionalMaps($data, 'blocking')),
            corrections: array_map($this->clerkItem(...), $this->optionalMaps($data, 'corrections')),
            detail: $this->detail($data['detail'] ?? null),
        );
    }

    /**
     * `detail` is a loose, optional object: a missing key or a value of the wrong type gives null, never a fault.
     */
    private function detail(mixed $detail): ?ClaimDetail
    {
        if (!is_array($detail)) {
            return null;
        }
        $ceiling = $detail['ip_ceiling'] ?? null;
        $ceiling = is_array($ceiling) ? $ceiling : [];
        return new ClaimDetail(
            $this->looseNumber($detail['maf_applied_sgd'] ?? null),
            $this->looseNumber($detail['gross_before_maf'] ?? null),
            $this->looseString($detail['employer_plan'] ?? null),
            $this->looseString($ceiling['plan_id'] ?? null),
            $this->looseString($ceiling['plan_name'] ?? null),
        );
    }

    private function looseNumber(mixed $value): int|float|null
    {
        return is_int($value) || is_float($value) ? $value : null;
    }

    private function looseString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param array<string, mixed> $data
     * @throws ResponseDecodeException
     */
    public function tasks(array $data): TasksResult
    {
        $tasks = [];
        foreach ($this->list($data, 'tasks') as $task) {
            $tasks[] = $this->task($this->asMap($task, 'tasks'));
        }
        return new TasksResult($this->string($data, 'claim_ref'), $tasks);
    }

    /**
     * @param array<string, mixed> $data
     * @throws ResponseDecodeException
     */
    public function ping(array $data): PingResult
    {
        if (($data['ok'] ?? null) !== true) {
            throw new ResponseDecodeException('ok');
        }
        return new PingResult(
            true,
            $this->string($data, 'integration'),
            $this->string($data, 'server_time'),
            $this->string($data, 'rule_year'),
        );
    }

    /**
     * @param array<string, mixed> $data
     * @throws ResponseDecodeException
     */
    public function patient(array $data): PatientPutResult
    {
        $created = $data['created'] ?? null;
        if (!is_bool($created)) {
            throw new ResponseDecodeException('created');
        }
        return new PatientPutResult($this->string($data, 'patient_token'), $created);
    }

    /**
     * @param array<string, mixed> $data
     * @throws ResponseDecodeException
     */
    public function event(array $data): EventResult
    {
        if (($data['recorded'] ?? null) !== true) {
            throw new ResponseDecodeException('recorded');
        }
        return new EventResult(true, $this->string($data, 'event_id'));
    }

    /**
     * @param array<string, mixed> $data
     * @throws ResponseDecodeException
     */
    private function settlement(array $data): Settlement
    {
        return new Settlement(
            $this->money($data, 'corp'),
            $this->money($data, 'subsidy'),
            $this->money($data, 'ip'),
            $this->money($data, 'medisave'),
            $this->money($data, 'cash'),
            $this->money($data, 'total'),
            $this->number($data, 'known_total_sgd'),
            $this->number($data, 'prevented_leakage_sgd'),
        );
    }

    /**
     * @param array<string, mixed> $data
     * @throws ResponseDecodeException
     */
    private function task(array $data): Task
    {
        return new Task(
            $this->string($data, 'task_id'),
            $this->string($data, 'task_ref'),
            $this->string($data, 'task_type'),
            $this->string($data, 'state'),
            $this->string($data, 'reason'),
            $this->string($data, 'recommendation'),
        );
    }

    /**
     * @param array<string, mixed> $data
     * @throws ResponseDecodeException
     */
    private function unpriced(array $data): Unpriced
    {
        $missing = [];
        foreach ($this->list($data, 'missing_codes') as $code) {
            if (!is_string($code)) {
                throw new ResponseDecodeException('missing_codes');
            }
            $missing[] = $code;
        }
        return new Unpriced(
            $this->string($data, 'scheme'),
            $this->string($data, 'reason'),
            $missing,
            $this->string($data, 'fill_with'),
        );
    }

    /**
     * @param array<string, mixed> $data
     * @throws ResponseDecodeException
     */
    private function advisory(array $data): Advisory
    {
        $checklist = [];
        $items = $data['checklist'] ?? [];
        if (!is_array($items)) {
            throw new ResponseDecodeException('checklist');
        }
        foreach ($items as $item) {
            if (!is_string($item)) {
                throw new ResponseDecodeException('checklist');
            }
            $checklist[] = $item;
        }
        $recommendation = $data['recommendation'] ?? null;
        return new Advisory(
            $this->string($data, 'code'),
            $this->string($data, 'message'),
            $checklist,
            is_string($recommendation) ? $recommendation : null,
        );
    }

    /**
     * @param array<string, mixed> $data
     * @throws ResponseDecodeException
     */
    private function clerkItem(array $data): ClerkItem
    {
        $auto = $data['auto_applied'] ?? null;
        return new ClerkItem(
            $this->string($data, 'code'),
            $this->string($data, 'category'),
            $this->string($data, 'reason'),
            $this->string($data, 'recommendation'),
            $this->string($data, 'resolution'),
            is_string($auto) ? $auto : null,
            $this->number($data, 'priority'),
        );
    }

    /**
     * @param array<string, mixed> $data
     * @throws ResponseDecodeException
     */
    private function string(array $data, string $key): string
    {
        $value = $data[$key] ?? null;
        if (!is_string($value)) {
            throw new ResponseDecodeException($key);
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $data
     * @throws ResponseDecodeException
     */
    private function nullableString(array $data, string $key): ?string
    {
        if (!array_key_exists($key, $data)) {
            throw new ResponseDecodeException($key);
        }
        $value = $data[$key];
        if ($value !== null && !is_string($value)) {
            throw new ResponseDecodeException($key);
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $data
     * @throws ResponseDecodeException
     */
    private function number(array $data, string $key): int|float
    {
        $value = $data[$key] ?? null;
        if (!is_int($value) && !is_float($value)) {
            throw new ResponseDecodeException($key);
        }
        return $value;
    }

    /**
     * Money is number or null. The key must be present; null is kept as null.
     *
     * @param array<string, mixed> $data
     * @throws ResponseDecodeException
     */
    private function money(array $data, string $key): int|float|null
    {
        if (!array_key_exists($key, $data)) {
            throw new ResponseDecodeException($key);
        }
        $value = $data[$key];
        if ($value !== null && !is_int($value) && !is_float($value)) {
            throw new ResponseDecodeException($key);
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<array-key, mixed>
     * @throws ResponseDecodeException
     */
    private function list(array $data, string $key): array
    {
        $value = $data[$key] ?? null;
        if (!is_array($value)) {
            throw new ResponseDecodeException($key);
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     * @throws ResponseDecodeException
     */
    private function map(array $data, string $key): array
    {
        return $this->asMap($data[$key] ?? null, $key);
    }

    /**
     * @return array<string, mixed>
     * @throws ResponseDecodeException
     */
    private function asMap(mixed $value, string $key): array
    {
        if (!is_array($value)) {
            throw new ResponseDecodeException($key);
        }
        $out = [];
        foreach ($value as $k => $v) {
            $out[(string) $k] = $v;
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $data
     * @return list<array<string, mixed>>
     * @throws ResponseDecodeException
     */
    private function optionalMaps(array $data, string $key): array
    {
        if (!array_key_exists($key, $data)) {
            return [];
        }
        $out = [];
        foreach ($this->list($data, $key) as $item) {
            $out[] = $this->asMap($item, $key);
        }
        return $out;
    }
}
