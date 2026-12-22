<?php

/**
 * The demo scenarios the fee sheet dropdown offers, parsed once from the module's data file.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Demo;

use OpenEMR\Modules\OmniSyn\Mapping\ClerkFieldCatalog;
use OpenEMR\Modules\OmniSyn\Web\ResultPresenter;
use Psr\Log\LoggerInterface;

final readonly class DemoScenarios
{
    /**
     * @param list<DemoScenario> $scenarios
     */
    public function __construct(private array $scenarios)
    {
    }

    /**
     * A missing or unreadable file gives no scenarios and one log entry: the dropdown is a demo aid, never a fault.
     */
    public static function fromFile(string $path, LoggerInterface $logger): self
    {
        $json = is_readable($path) ? file_get_contents($path) : false;
        if (!is_string($json)) {
            $logger->warning('OmniSyn demo scenarios file cannot be read', ['path' => $path]);
            return new self([]);
        }
        return self::fromJson($json, $logger);
    }

    /**
     * A scenario that does not fit the toolbar is dropped with one log entry each; the rest still load.
     */
    public static function fromJson(string $json, LoggerInterface $logger): self
    {
        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $logger->warning('OmniSyn demo scenarios file is not valid JSON', ['exception' => $e]);
            return new self([]);
        }
        if (!is_array($data) || !isset($data['scenarios']) || !is_array($data['scenarios'])) {
            $logger->warning('OmniSyn demo scenarios file has no scenario list');
            return new self([]);
        }
        $provider = isset($data['demoProvider']) && is_string($data['demoProvider']) ? $data['demoProvider'] : '';
        $scenarios = [];
        foreach ($data['scenarios'] as $entry) {
            $parsed = is_array($entry) ? self::parseScenario($entry, $provider) : 'entry is not an object';
            if ($parsed instanceof DemoScenario) {
                $scenarios[] = $parsed;
                continue;
            }
            $logger->warning('OmniSyn demo scenario dropped', [
                'scenario' => is_array($entry) && is_string($entry['id'] ?? null) ? $entry['id'] : '',
                'reason' => $parsed,
            ]);
        }
        return new self($scenarios);
    }

    /**
     * @return list<DemoScenario> the scenarios of one patient, in file order
     */
    public function forPatient(string $pubpid): array
    {
        return array_values(array_filter(
            $this->scenarios,
            static fn(DemoScenario $scenario): bool => $scenario->patient === $pubpid,
        ));
    }

    /**
     * @param array<array-key, mixed> $entry
     * @return DemoScenario|string the scenario, or the reason it was dropped
     */
    private static function parseScenario(array $entry, string $provider): DemoScenario|string
    {
        $id = $entry['id'] ?? null;
        $title = $entry['title'] ?? null;
        $patient = $entry['patient'] ?? null;
        if (!is_string($id) || $id === '' || !is_string($title) || !is_string($patient) || $patient === '') {
            return 'id, title or patient missing';
        }
        $codes = self::parseCodes($entry['codes'] ?? null);
        if ($codes === null) {
            return 'codes missing or malformed';
        }
        $panel = $entry['panel'] ?? [];
        if (!is_array($panel)) {
            return 'panel malformed';
        }
        $claimType = self::optionalString($panel['claimType'] ?? null);
        $careSetting = self::optionalString($panel['careSetting'] ?? null);
        $gross = self::optionalString($panel['gross'] ?? null);
        if ($claimType === false || $careSetting === false || $gross === false) {
            return 'panel value is not text';
        }
        if ($claimType !== null && !in_array($claimType, ResultPresenter::CLAIM_TYPES, true)) {
            return 'unknown claim type';
        }
        if ($careSetting !== null && !in_array($careSetting, ResultPresenter::CARE_SETTINGS, true)) {
            return 'unknown care setting';
        }
        $extra = self::parseExtra($entry['extra'] ?? []);
        if ($extra === null) {
            return 'unknown or malformed extra field';
        }
        $lines = self::parseLines($entry['oncologyLines'] ?? []);
        if ($lines === null) {
            return 'oncology line malformed';
        }
        $date = self::optionalString($entry['encounterDate'] ?? null);
        if ($date === false) {
            return 'encounter date is not text';
        }
        return new DemoScenario(
            $id,
            $title,
            $patient,
            $codes,
            $claimType,
            $careSetting,
            $gross,
            $extra,
            $lines,
            $date,
            ($entry['afterBackoffice'] ?? false) === true,
            $provider,
        );
    }

    /**
     * Null when absent, false when present but not text.
     */
    private static function optionalString(mixed $value): string|false|null
    {
        if ($value === null) {
            return null;
        }
        return is_string($value) ? $value : false;
    }

    /**
     * @return list<DemoScenarioCode>|null
     */
    private static function parseCodes(mixed $value): ?array
    {
        if (!is_array($value) || $value === []) {
            return null;
        }
        $codes = [];
        foreach ($value as $row) {
            if (!is_array($row) || !is_string($row['type'] ?? null) || !is_string($row['code'] ?? null)) {
                return null;
            }
            $fee = '';
            if (array_key_exists('fee', $row)) {
                if (!is_string($row['fee']) || !self::isLineFee($row['fee'])) {
                    return null;
                }
                $fee = $row['fee'];
            }
            $codes[] = new DemoScenarioCode($row['type'], $row['code'], ($row['siteLocal'] ?? false) === true, '', $fee);
        }
        return $codes;
    }

    /**
     * A line fee is a plain decimal text with at most two decimals, above zero.
     */
    private static function isLineFee(string $value): bool
    {
        return preg_match('/^\d+(\.\d{1,2})?$/', $value) === 1
            && preg_match('/[1-9]/', $value) === 1;
    }

    /**
     * @return array<string, string>|null
     */
    private static function parseExtra(mixed $value): ?array
    {
        if (!is_array($value)) {
            return null;
        }
        $extra = [];
        foreach ($value as $key => $text) {
            if (!is_string($key) || !is_string($text) || ClerkFieldCatalog::find($key) === null) {
                return null;
            }
            $extra[$key] = $text;
        }
        return $extra;
    }

    /**
     * @return list<array{type: string, amount: string}>|null
     */
    private static function parseLines(mixed $value): ?array
    {
        if (!is_array($value)) {
            return null;
        }
        $lines = [];
        foreach ($value as $row) {
            if (
                !is_array($row)
                || !is_string($row['type'] ?? null)
                || !is_string($row['amount'] ?? null)
                || !in_array($row['type'], ClerkFieldCatalog::LINE_ITEM_TYPES, true)
            ) {
                return null;
            }
            $lines[] = ['type' => $row['type'], 'amount' => $row['amount']];
        }
        return $lines;
    }
}
