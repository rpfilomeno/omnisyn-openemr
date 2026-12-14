<?php

/**
 * Loader for the parity reference fixture (acceptance/parity/reference.json): the OmniSyn demo patients, the
 * scenario payloads with their expected results, and the Screen 8 presets, copied read-only from the reference repo.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

final class ParityReference
{
    public const PATH = __DIR__ . '/../acceptance/parity/reference.json';

    /**
     * @return array<string, mixed>
     */
    public static function load(): array
    {
        $decoded = json_decode((string) file_get_contents(self::PATH), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new \UnexpectedValueException('reference.json is not an object');
        }
        $out = [];
        foreach ($decoded as $key => $value) {
            $out[(string) $key] = $value;
        }
        return $out;
    }

    /**
     * @return array<string, array{age: int, residency: string}> pubpid => reference age and residency code
     */
    public static function patients(): array
    {
        $out = [];
        foreach (self::rows('patients') as $pubpid => $row) {
            $age = $row['age'] ?? null;
            $residency = $row['residency'] ?? null;
            if (!is_int($age) || !is_string($residency)) {
                throw new \UnexpectedValueException('bad patient row ' . $pubpid);
            }
            $out[$pubpid] = ['age' => $age, 'residency' => $residency];
        }
        return $out;
    }

    /**
     * Scenarios of the reference fixture followed by the presets that have no scenario of their own.
     *
     * @return list<array{id: string, patient: string, payload: array<string, mixed>, expect: array<string, mixed>|null, class: string, missing: list<string>, liveDivergence: array<string, mixed>|null, pendingLive: bool, liveVerified: bool, partialStep: array<string, mixed>|null}>
     */
    public static function entries(): array
    {
        $out = [];
        foreach (['scenarios', 'presets'] as $section) {
            foreach (self::rows($section) as $row) {
                $id = $row['id'] ?? null;
                $patient = $row['patient'] ?? null;
                $payload = $row['payload'] ?? null;
                $expect = $row['expect'] ?? null;
                $class = $row['class'] ?? null;
                $missing = $row['missing'] ?? null;
                $divergence = $row['liveDivergence'] ?? null;
                if (!is_string($id) || !is_string($patient) || !is_array($payload) || !is_string($class) || !is_array($missing) || !($divergence === null || is_array($divergence)) || !($expect === null || is_array($expect))) {
                    throw new \UnexpectedValueException('bad entry in ' . $section);
                }
                $payloadMap = [];
                foreach ($payload as $k => $v) {
                    $payloadMap[(string) $k] = $v;
                }
                $expectMap = null;
                if ($expect !== null) {
                    $expectMap = [];
                    foreach ($expect as $k => $v) {
                        $expectMap[(string) $k] = $v;
                    }
                }
                $out[] = [
                    'id' => $id,
                    'patient' => $patient,
                    'payload' => $payloadMap,
                    'expect' => $expectMap,
                    'class' => $class,
                    'liveDivergence' => $divergence === null ? null : array_combine(array_map(strval(...), array_keys($divergence)), array_values($divergence)),
                    'missing' => array_values(array_map(strval(...), array_filter($missing, is_string(...)))),
                    'pendingLive' => ($row['pendingLive'] ?? false) === true,
                    'liveVerified' => ($row['liveVerified'] ?? false) === true,
                    'partialStep' => is_array($row['partialStep'] ?? null) ? array_combine(array_map(strval(...), array_keys($row['partialStep'])), array_values($row['partialStep'])) : null,
                ];
            }
        }
        return $out;
    }

    /**
     * Every scenario id and every Screen 8 preset id, once each.
     *
     * @return list<string>
     */
    public static function allIds(): array
    {
        $ids = [];
        foreach (self::rows('scenarios') as $row) {
            $rowId = $row['id'] ?? '';
            $ids[] = is_string($rowId) ? $rowId : '';
        }
        $presetIds = self::load()['preset_ids'] ?? [];
        if (is_array($presetIds)) {
            foreach ($presetIds as $id) {
                if (is_string($id)) {
                    $ids[] = $id;
                }
            }
        }
        return array_values(array_unique($ids));
    }

    /**
     * @return list<string>
     */
    public static function sendableKeys(): array
    {
        return self::strings('sendable_keys');
    }

    /**
     * The keys the module could send before the clerk pass-through fields (plan omnisyn-clerk-passthrough).
     *
     * @return list<string>
     */
    public static function legacySendableKeys(): array
    {
        return self::strings('legacy_sendable_keys');
    }

    public static function unpricedCode(): string
    {
        $code = self::load()['unpriced_code'] ?? null;
        if (!is_string($code)) {
            throw new \UnexpectedValueException('unpriced_code');
        }
        return $code;
    }

    /**
     * Every code of every tosp_codes in the scenarios and presets, plus the UNPRICED preset code.
     *
     * @return list<string>
     */
    public static function codes(): array
    {
        $codes = [];
        foreach (self::entries() as $entry) {
            $tosp = $entry['payload']['tosp_codes'] ?? [];
            if (is_array($tosp)) {
                foreach ($tosp as $code) {
                    if (is_string($code)) {
                        $codes[] = $code;
                    }
                }
            }
        }
        $codes[] = self::unpricedCode();
        $unique = array_values(array_unique($codes));
        sort($unique);
        return $unique;
    }

    /**
     * @return list<string>
     */
    public static function strings(string $key): array
    {
        $value = self::load()[$key] ?? [];
        $out = [];
        if (is_array($value)) {
            foreach ($value as $item) {
                if (is_string($item)) {
                    $out[] = $item;
                }
            }
        }
        return $out;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function rows(string $section): array
    {
        $value = self::load()[$section] ?? null;
        if (!is_array($value)) {
            throw new \UnexpectedValueException('missing section ' . $section);
        }
        $out = [];
        foreach ($value as $key => $row) {
            if (!is_array($row)) {
                throw new \UnexpectedValueException('bad row in ' . $section);
            }
            $map = [];
            foreach ($row as $k => $v) {
                $map[(string) $k] = $v;
            }
            $out[(string) $key] = $map;
        }
        return $out;
    }
}
