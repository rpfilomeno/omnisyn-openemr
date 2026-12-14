<?php

/**
 * Plan omnisyn-preseed-clerk-parity, criteria 10, 11, 12 and 16: what the fee-sheet mapper can reproduce of each
 * reference scenario, and the parity matrix document that says so.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance;

require_once dirname(__DIR__) . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Mapping\BodyAllowList;
use OpenEMR\Modules\OmniSyn\Mapping\DisallowedFieldException;
use OpenEMR\Modules\OmniSyn\Mapping\EncounterRefFactory;
use OpenEMR\Modules\OmniSyn\Mapping\FacilityTokenFactory;
use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetLine;
use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetMapper;
use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetSnapshot;
use OpenEMR\Modules\OmniSyn\Mapping\MappingResult;
use OpenEMR\Modules\OmniSyn\Mapping\PatientTokenFactory;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ParityReference;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Wire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class ParityMappingTest extends TestCase
{
    private const SERVICE_DATE = '2026-11-27';
    private const ENCOUNTER = 4242;
    private const FACILITY = 3;
    private const EXTRA_KEYS = ['encounter_ref', 'facility_id', 'service_date'];

    /**
     * Maps the snapshot an OpenEMR clerk would leave behind for this payload: the seeded patient, CPT4 fee-sheet lines in
     * payload order, one ICD line when the payload names a diagnosis, and the three panel values.
     *
     * @param array<string, mixed> $payload
     */
    private function mapPayload(string $token, array $payload): MappingResult
    {
        $pid = 1000 + (int) substr($token, -2);
        $lines = [];
        $tosp = $payload['tosp_codes'] ?? [];
        if (is_array($tosp)) {
            foreach ($tosp as $code) {
                $lines[] = new FeeSheetLine('CPT4', is_string($code) ? $code : '', '', 1, '');
            }
        }
        $diagnosis = $payload['primary_diagnosis'] ?? null;
        if (is_string($diagnosis)) {
            $lines[] = new FeeSheetLine('ICD10', explode(' ', $diagnosis)[0], '', 1, '');
        }
        $claimType = $payload['claim_type'] ?? null;
        $careSetting = $payload['care_setting'] ?? null;
        $gross = $payload['gross_sgd'] ?? null;
        $date = $payload['service_date'] ?? self::SERVICE_DATE;
        $snapshot = new FeeSheetSnapshot(
            $pid,
            self::ENCOUNTER,
            is_string($date) ? $date : self::SERVICE_DATE,
            self::FACILITY,
            $lines,
            is_string($claimType) ? $claimType : null,
            is_string($careSetting) ? $careSetting : null,
            is_int($gross) || is_float($gross) ? $gross : null,
        );
        $mapper = new FeeSheetMapper(
            new PatientTokenFactory(Wire::FAKE_SALT, 'default', [$pid => $token]),
            new EncounterRefFactory(Wire::FAKE_SALT, 'default'),
            new FacilityTokenFactory(Wire::FAKE_SALT, 'default'),
            new BodyAllowList(),
            ['CPT4'],
        );
        return $mapper->map($snapshot);
    }

    /**
     * @return iterable<string, array{string, string, array<string, mixed>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function reproducibleProvider(): iterable
    {
        foreach (ParityReference::entries() as $entry) {
            // Payloads that need a clerk pass-through key are covered by ClerkPassThroughEquivalenceTest.
            if (($entry['class'] === 'R' || $entry['liveDivergence'] !== null || $entry['partialStep'] !== null) && array_diff(array_keys($entry['payload']), ParityReference::legacySendableKeys()) === []) {
                yield $entry['id'] => [$entry['id'], $entry['patient'], $entry['payload']];
            }
        }
    }

    /**
     * @return iterable<string, array{string, string, array<string, mixed>, list<string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function gapProvider(): iterable
    {
        foreach (ParityReference::entries() as $entry) {
            if ($entry['class'] !== 'R' && $entry['liveDivergence'] === null && $entry['missing'] !== []) {
                yield $entry['class'] . ' ' . $entry['id'] => [$entry['id'], $entry['patient'], $entry['payload'], $entry['missing']];
            }
        }
    }

    // ---- fixture sanity --------------------------------------------------------------------------------------

    #[Test]
    public function theFixtureCoversEveryReferenceScenarioAndPresetOnceAndTheRClassIsExactlyTheSendableOnes(): void
    {
        $ids = array_map(static fn(array $entry): string => $entry['id'], ParityReference::entries());
        $this->assertCount(count($ids), array_unique($ids), 'an id appears twice in the fixture');
        $this->assertCount(57, ParityReference::allIds(), '48 scenarios and 9 presets that have no scenario of their own');
        $this->assertEqualsCanonicalizing(ParityReference::allIds(), $ids);

        $sendable = ParityReference::sendableKeys();
        $this->assertContains('claim_type', $sendable);
        $this->assertContains('screening', $sendable, 'screening is a clerk pass-through key now');
        foreach (['patient_name', 'nric', 'screening_label', 'injury_description', 'exclusion_active', 'mcaf_signed', 'pa_policy_id', 'cancer_type'] as $never) {
            $this->assertNotContains($never, $sendable, $never . ' is deferred or refused');
        }
        $this->assertSame([], array_values(array_diff(ParityReference::legacySendableKeys(), $sendable)), 'the legacy keys are still sendable');
        $this->assertCount(31, $sendable, '9 legacy keys plus the 22 include rows of the clerk pass-through plan');
        foreach (ParityReference::entries() as $entry) {
            $outside = array_values(array_diff(array_keys($entry['payload']), $sendable));
            $this->assertSame($outside, $entry['missing'], $entry['id'] . ' declared missing keys');
            if ($outside === [] && $entry['liveDivergence'] !== null) {
                $this->assertSame('P', $entry['class'], $entry['id'] . ' is sendable but diverges live, so its class is P');
                $this->assertNotSame($entry['liveDivergence']['expected'] ?? null, $entry['liveDivergence']['observed'] ?? null, $entry['id'] . ' divergence');
            } elseif ($outside === [] && $entry['partialStep'] !== null) {
                $this->assertSame('P', $entry['class'], $entry['id'] . ' has a step that cannot happen in OpenEMR, so it is P, not R');
                $reason = $entry['partialStep']['reason'] ?? null;
                $this->assertIsString($reason, $entry['id'] . ' partialStep needs a reason');
                $this->assertGreaterThan(30, strlen($reason), $entry['id'] . ' partialStep reason');
                $this->assertFalse($entry['pendingLive'], $entry['id']);
            } elseif ($outside === [] && $entry['pendingLive']) {
                $this->assertContains($entry['class'], ['P', 'G'], $entry['id'] . ' is sendable offline but not yet proven live, so it is not R (plan 2.7)');
                $this->assertFalse($entry['liveVerified'], $entry['id'] . ' cannot be both pending and verified');
            } elseif ($outside === []) {
                $this->assertSame('R', $entry['class'], $entry['id'] . ' class');
                if (array_diff(array_keys($entry['payload']), ParityReference::legacySendableKeys()) !== []) {
                    $this->assertTrue($entry['liveVerified'], $entry['id'] . ' needs a pass-through key, so it may be R only with a matching live run in the same session (plan 2.7)');
                }
            } else {
                $this->assertContains($entry['class'], ['P', 'G'], $entry['id'] . ' class');
            }
        }
    }

    // ---- 10 --------------------------------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $payload
     */
    #[Test]
    #[DataProvider('reproducibleProvider')]
    public function theMapperReproducesTheFixturePayloadOfEveryClassRScenario(string $id, string $token, array $payload): void
    {
        $result = $this->mapPayload($token, $payload);
        $body = $result->body;

        $this->assertSame([], $result->notes, $id . ' nothing was dropped');
        $this->assertSame($token, $body['patient_token'] ?? null, $id . ' patient_token');
        $this->assertSame($payload['tosp_codes'] ?? null, $body['tosp_codes'] ?? null, $id . ' tosp_codes in order');
        foreach (['claim_type', 'care_setting', 'gross_sgd'] as $key) {
            $this->assertSame($payload[$key] ?? null, $body[$key] ?? null, $id . ' ' . $key);
            $this->assertSame(array_key_exists($key, $payload), array_key_exists($key, $body), $id . ' presence of ' . $key);
        }
        $expectedKeys = array_values(array_unique([...array_keys($payload), ...self::EXTRA_KEYS]));
        $actualKeys = array_keys($body);
        sort($expectedKeys);
        sort($actualKeys);
        $this->assertSame($expectedKeys, $actualKeys, $id . ' body keys: the fixture keys plus encounter_ref, facility_id and service_date only');
        $this->assertSame($payload['service_date'] ?? self::SERVICE_DATE, $body['service_date'] ?? null, $id . ' service_date');
        $encounterRef = $body['encounter_ref'] ?? null;
        $facilityId = $body['facility_id'] ?? null;
        $this->assertIsString($encounterRef, $id);
        $this->assertIsString($facilityId, $id);
        $this->assertMatchesRegularExpression('/^ENC-[0-9a-f]{24}$/', $encounterRef, $id);
        $this->assertMatchesRegularExpression('/^FAC-[0-9a-f]{24}$/', $facilityId, $id);
    }

    // ---- 11 --------------------------------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $payload
     * @param list<string> $declaredMissing
     */
    #[Test]
    #[DataProvider('gapProvider')]
    public function theMapperCannotProduceTheKeysOfAGapOrPartialScenario(string $id, string $token, array $payload, array $declaredMissing): void
    {
        $body = $this->mapPayload($token, $payload)->body;

        $missing = array_values(array_diff(array_keys($payload), array_keys($body)));
        sort($missing);
        $declared = $declaredMissing;
        sort($declared);
        $this->assertNotSame([], $missing, $id . ' became fully sendable: update the parity matrix and the fixture class');
        $this->assertSame($declared, $missing, $id . ' the keys the mapper cannot produce changed: update the parity matrix');
    }

    // ---- 16 --------------------------------------------------------------------------------------------------

    #[Test]
    public function theS41IdentityPayloadIsExpectedToBeRefusedAndTheMapperAndAllowListCannotEmitIt(): void
    {
        $s41 = null;
        foreach (ParityReference::entries() as $entry) {
            if ($entry['id'] === 'S41') {
                $s41 = $entry;
            }
        }
        $this->assertNotNull($s41);
        $this->assertSame(422, $s41['expect']['http'] ?? null);
        $this->assertSame(['ERR-28'], $s41['expect']['err'] ?? null);
        $this->assertArrayHasKey('patient_name', $s41['payload']);
        $this->assertArrayHasKey('nric', $s41['payload']);

        $body = $this->mapPayload($s41['patient'], $s41['payload'])->body;
        $this->assertArrayNotHasKey('patient_name', $body);
        $this->assertArrayNotHasKey('nric', $body);
        $this->assertSame('SYN-P06', $body['patient_token'] ?? null);

        foreach (['patient_name', 'nric'] as $key) {
            $this->assertNotContains($key, BodyAllowList::VALIDATE);
            $this->assertNotContains($key, BodyAllowList::PATIENT);
            try {
                (new BodyAllowList())->assertValidate(['patient_token' => 'SYN-P06', $key => 'x']);
                $this->fail($key . ' passed the validate allow-list');
            } catch (DisallowedFieldException) {
                $this->addToAssertionCount(1);
            }
            try {
                (new BodyAllowList())->assertPatient([$key => 'x']);
                $this->fail($key . ' passed the patient allow-list');
            } catch (DisallowedFieldException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // ---- 12 --------------------------------------------------------------------------------------------------

    private static function docPath(): string
    {
        return dirname(__DIR__, 6) . '/interface/modules/custom_modules/oe-module-omnisyn/docs/CLERK_PARITY.md';
    }

    /**
     * @return list<list<string>> the cells of every table row that is not a separator
     */
    private static function tableRows(): array
    {
        $text = (string) file_get_contents(self::docPath());
        $rows = [];
        foreach (explode("\n", $text) as $line) {
            $line = trim($line);
            if (!str_starts_with($line, '|') || preg_match('/^\|[\s:|-]+\|?$/', $line) === 1) {
                continue;
            }
            $cells = array_map(trim(...), explode('|', trim($line, '|')));
            $rows[] = $cells;
        }
        return $rows;
    }

    private static function plain(string $cell): string
    {
        return trim(str_replace(['*', '`', '_'], '', $cell));
    }

    #[Test]
    public function theParityMatrixHasExactlyOneRowPerIdWithAClassAndTheMissingKeysForEveryNonRRow(): void
    {
        $this->assertFileExists(self::docPath());
        $rows = self::tableRows();
        $this->assertNotSame([], $rows);
        $entries = [];
        foreach (ParityReference::entries() as $entry) {
            $entries[$entry['id']] = $entry;
        }

        foreach (ParityReference::allIds() as $id) {
            $pattern = '/(?<![A-Za-z0-9-])' . preg_quote($id, '/') . '(?![A-Za-z0-9-])/';
            $hits = array_values(array_filter($rows, static fn(array $cells): bool => preg_match($pattern, self::plain($cells[0])) === 1));
            $this->assertCount(1, $hits, $id . ' must have exactly one matrix row, found ' . count($hits));
            $row = $hits[0];

            $class = null;
            foreach (array_slice($row, 1) as $cell) {
                if (preg_match('/^(R|P|G)\b/', self::plain($cell), $m) === 1) {
                    $class = $m[1];
                    break;
                }
            }
            $this->assertContains($class, ['R', 'P', 'G'], $id . ' has no class cell');
            $entry = $entries[$id];
            if ($entry['class'] === 'R') {
                $this->assertSame('R', $class, $id . ' is fully sendable, so its class is R');
                continue;
            }
            $this->assertContains($class, ['P', 'G'], $id . ' is not reproduced live, so it cannot be R');
            $rowText = implode(' | ', $row);
            if ($entry['liveDivergence'] !== null) {
                $this->assertSame('P', $class, $id . ' diverges live and is sendable, so its class is P');
                $this->assertGreaterThan(40, strlen($rowText), $id . ' must give a reason');
                continue;
            }
            if ($entry['partialStep'] !== null) {
                $this->assertSame('P', $class, $id . ' has a step outside OpenEMR, so the doc class is P');
                $this->assertGreaterThan(40, strlen($rowText), $id . ' must give a reason');
                continue;
            }
            if ($entry['missing'] === []) {
                $this->assertTrue($entry['pendingLive'], $id . ' has nothing missing and is not R, so it must be pending a live run');
                $this->assertGreaterThan(40, strlen($rowText), $id . ' must give a reason');
                continue;
            }
            $listed = [];
            foreach ($entry['missing'] as $key) {
                if (str_contains($rowText, '`' . $key . '`')) {
                    $listed[] = $key;
                }
            }
            $this->assertNotSame([], $listed, $id . ' must list at least one missing key (' . implode(', ', $entry['missing']) . ') in backticks');
            $this->assertGreaterThan(40, strlen($rowText), $id . ' must give a reason');
        }
    }

    // ---- plan omnisyn-clerk-passthrough, criterion 10 ---------------------------------------------------------

    #[Test]
    public function theClassCountsStatedInTheDocEqualTheCountsDerivedFromTheFixture(): void
    {
        $derived = ['R' => 0, 'P' => 0, 'G' => 0];
        foreach (ParityReference::entries() as $entry) {
            $derived[$entry['class']]++;
        }
        $total = array_sum($derived);

        $text = (string) file_get_contents(self::docPath());
        $this->assertSame(
            1,
            preg_match('/Of the (\d+) rows, (\d+) are R, (\d+) are P\b.*?and (\d+) are G\b/s', $text, $m),
            'the doc must state the class counts as "Of the N rows, X are R, Y are P ... and Z are G"',
        );
        $this->assertSame($total, (int) $m[1], 'total rows stated in the doc');
        $this->assertSame($derived['R'], (int) $m[2], 'R count stated in the doc');
        $this->assertSame($derived['P'], (int) $m[3], 'P count stated in the doc');
        $this->assertSame($derived['G'], (int) $m[4], 'G count stated in the doc');
    }

    #[Test]
    public function theDocIntroNamesEveryNewlySendableKey(): void
    {
        $text = (string) file_get_contents(self::docPath());
        $intro = explode("\n|", $text, 2)[0];
        $this->assertNotSame('', $intro);
        foreach (array_diff(ParityReference::sendableKeys(), ParityReference::legacySendableKeys()) as $key) {
            $this->assertStringContainsString('`' . $key . '`', $intro, 'the doc intro must list the sendable key ' . $key);
        }
    }

    #[Test]
    public function everySendableRowIsEitherLiveVerifiedOrCarriesARecordedLiveDivergence(): void
    {
        $pending = [];
        foreach (ParityReference::entries() as $entry) {
            $sendable = array_diff(array_keys($entry['payload']), ParityReference::sendableKeys()) === [];
            if ($entry['pendingLive']) {
                $pending[] = $entry['id'];
                $this->assertTrue($sendable, $entry['id'] . ' pending but not sendable');
                $this->assertSame([], $entry['missing'], $entry['id']);
            }
        }
        $this->assertSame([], $pending, 'every row was settled by the live via-module run: verified (R) or recorded divergence (P)');
        $byId = [];
        foreach (ParityReference::entries() as $entry) {
            $byId[$entry['id']] = $entry;
        }
        foreach (['S02', 'S31', 'S44'] as $id) {
            $this->assertSame('R', $byId[$id]['class'], $id . ' matched live');
            $this->assertTrue($byId[$id]['liveVerified'], $id);
        }
        $partial = ['REPLAY', 'S22', 'S26', 'S34', 'S35', 'S36', 'S37', 'S38', 'S39', 'S40', 'ERR-27'];
        foreach ($partial as $id) {
            $this->assertSame('P', $byId[$id]['class'], $id . ' has a step outside OpenEMR');
            $this->assertNotNull($byId[$id]['partialStep'], $id);
        }
        foreach (['S08', 'ERR-14', 'S01'] as $id) {
            $this->assertSame('R', $byId[$id]['class'], $id . ' stays R');
            $this->assertNull($byId[$id]['partialStep'], $id);
        }
        foreach (['S33', 'ERR-25', 'UNPRICED'] as $id) {
            $this->assertSame('P', $byId[$id]['class'], $id);
            $this->assertFalse($byId[$id]['liveVerified'], $id);
            $this->assertNotNull($byId[$id]['liveDivergence'], $id);
        }
        $this->assertNotContains('ERR-25', $pending, 'ERR-25 diverges live (REFERRED, not BLOCKED), so it is P with a recorded liveDivergence');
        foreach (['S41', 'ERR-28'] as $id) {
            $this->assertNotContains($id, $pending, $id . ' is identity by design and stays a gap');
        }
    }
}
