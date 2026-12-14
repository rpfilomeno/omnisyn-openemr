<?php

/**
 * Runs posted fee-sheet fields through the module's real chain, the way CheckController does it without HTTP:
 * FeeSheetPostParser (inside SnapshotFactory), ClerkFieldParser, SnapshotFactory, FeeSheetMapper and BodyAllowList.
 * The gross amount rule is the controller's, copied from its documented behaviour (whole number or decimal, no sign).
 *
 * Needs no PHPUnit, so the parity emitter can run it in a bare container.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use OpenEMR\Modules\OmniSyn\Mapping\BodyAllowList;
use OpenEMR\Modules\OmniSyn\Mapping\ClerkFieldParser;
use OpenEMR\Modules\OmniSyn\Mapping\EncounterHeader;
use OpenEMR\Modules\OmniSyn\Mapping\EncounterRefFactory;
use OpenEMR\Modules\OmniSyn\Mapping\FacilityTokenFactory;
use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetMapper;
use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetPostParser;
use OpenEMR\Modules\OmniSyn\Mapping\PatientTokenFactory;
use OpenEMR\Modules\OmniSyn\Mapping\SnapshotFactory;

final class ClerkChain
{
    public const SALT = 'unit-test-fake-salt-not-real';
    public const PID = 1001;
    public const ENCOUNTER = 4242;
    public const FACILITY = 3;
    public const SERVICE_DATE = '2026-11-27';

    /**
     * @param array<string, mixed> $post posted fields: bill, omnisyn_claim_type, omnisyn_care_setting, omnisyn_gross_sgd, omnisyn_extra, omnisyn_lines
     * @return array{body: array<string, mixed>, notes: list<string>}
     */
    public static function run(array $post, string $patientToken = 'SYN-P01', string $serviceDate = self::SERVICE_DATE, bool $withClerk = true): array
    {
        $notes = [];
        $gross = self::gross(self::str($post['omnisyn_gross_sgd'] ?? ''), $notes);
        $clerk = null;
        if ($withClerk) {
            $parsed = (new ClerkFieldParser())->parse(self::arr($post['omnisyn_extra'] ?? []), self::arr($post['omnisyn_lines'] ?? []));
            $clerk = $parsed->fields;
            $notes = array_merge($notes, $parsed->notes);
        }
        $claimType = self::optional($post['omnisyn_claim_type'] ?? null);
        $careSetting = self::optional($post['omnisyn_care_setting'] ?? null);
        $gateway = (new FakeEncounterGateway())->add(self::PID, self::ENCOUNTER, new EncounterHeader($serviceDate, self::FACILITY));
        $factory = new SnapshotFactory($gateway, new FeeSheetPostParser());
        $snapshot = $withClerk
            ? $factory->fromPost(self::PID, self::ENCOUNTER, self::arr($post['bill'] ?? []), $claimType, $careSetting, $gross, $clerk)
            : $factory->fromPost(self::PID, self::ENCOUNTER, self::arr($post['bill'] ?? []), $claimType, $careSetting, $gross);
        if ($snapshot === null) {
            throw new \UnexpectedValueException('no snapshot');
        }
        $mapper = new FeeSheetMapper(
            new PatientTokenFactory(self::SALT, 'default', [self::PID => $patientToken]),
            new EncounterRefFactory(self::SALT, 'default'),
            new FacilityTokenFactory(self::SALT, 'default'),
            new BodyAllowList(),
            ['CPT4'],
        );
        $mapped = $mapper->map($snapshot);
        return ['body' => $mapped->body, 'notes' => array_merge($notes, $mapped->notes)];
    }

    /**
     * The controller's rule for the gross amount: whole number to int, decimal to float, anything else dropped with a note.
     *
     * @param list<string> $notes
     */
    private static function gross(string $text, array &$notes): int|float|null
    {
        $text = trim($text);
        if ($text === '') {
            return null;
        }
        if (preg_match('/^\d+$/D', $text) === 1) {
            return (int) $text;
        }
        if (preg_match('/^\d+\.\d+$/D', $text) === 1) {
            return (float) $text;
        }
        $notes[] = FeeSheetMapper::NOTE_PASSTHROUGH_DROPPED;
        return null;
    }

    private static function optional(mixed $value): ?string
    {
        $text = is_string($value) ? trim($value) : '';
        return $text === '' ? null : $text;
    }

    private static function str(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function arr(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }
}
