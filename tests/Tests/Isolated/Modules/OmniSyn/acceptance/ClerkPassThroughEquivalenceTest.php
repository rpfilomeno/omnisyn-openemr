<?php

/**
 * Plan omnisyn-clerk-passthrough, criteria 1 and 2: the set of keys a clerk can enter, and offline equivalence of the
 * module-built body with every class P and G reference payload through the real parser, snapshot factory and mapper.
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
use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetMapper;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ClerkChain;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ClerkPost;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ParityReference;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class ClerkPassThroughEquivalenceTest extends TestCase
{
    /**
     * The "include" rows of plan section 2.1 with one valid typed sample and the JSON value the body must carry.
     */
    private const INCLUDED = [
        'screening' => ['true', true],
        'exclusion' => ['false', false],
        'panel_specialist' => ['true', true],
        'named_doctor' => ['true', true],
        'at_enrolled_clinic' => ['false', false],
        'scheme' => ['CDMP', 'CDMP'],
        'cdmp_chronicity' => ['COMPLEX', 'COMPLEX'],
        'service_class' => ['SPECIALIST', 'SPECIALIST'],
        'accident_flag' => ['NON_WORKPLACE', 'NON_WORKPLACE'],
        'accident_status' => ['CONFIRMED', 'CONFIRMED'],
        'referral' => ['POLYCLINIC', 'POLYCLINIC'],
        'service' => ['SCAN', 'SCAN'],
        'scan_type' => ['PLAIN_XRAY', 'PLAIN_XRAY'],
        'service_type' => ['CONSULT', 'CONSULT'],
        'accident_ref' => ['WICA-P06-WRIST', 'WICA-P06-WRIST'],
        'admission_token' => ['OMN-EP-ADM-2026-001', 'OMN-EP-ADM-2026-001'],
        'days_since_accident' => ['0.5', 0.5],
        'mc_days' => ['5', 5],
        'light_duty_days' => ['7', 7],
        'other_payer_paid_sgd' => ['5200', 5200],
        'approved_log_sgd' => ['4800', 4800],
    ];

    /** Module-owned keys: never in the clerk catalog and never overwritable by it. */
    private const MODULE_OWNED = ['patient_token', 'encounter_ref', 'facility_id', 'tosp_codes', 'primary_diagnosis', 'service_date', 'claim_type', 'care_setting', 'gross_sgd'];

    /**
     * @return iterable<string, array{string, string, array<string, mixed>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function scenarioProvider(): iterable
    {
        foreach (ParityReference::entries() as $entry) {
            if ($entry['class'] === 'R' && !$entry['liveVerified'] || in_array($entry['id'], ClerkPost::IDENTITY_IDS, true)) {
                continue;
            }
            yield $entry['class'] . ' ' . $entry['id'] => [$entry['id'], $entry['patient'], $entry['payload']];
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[Test]
    #[DataProvider('scenarioProvider')]
    public function theModuleBuiltBodyEqualsTheFixturePayloadUpToTheDeclaredExceptions(string $id, string $token, array $payload): void
    {
        $result = ClerkChain::run(ClerkPost::fromPayload($payload), $token);

        $this->assertSame([], $result['notes'], $id . ' nothing the clerk typed was dropped');
        $body = $result['body'];
        $encounterRef = $body['encounter_ref'] ?? null;
        $facilityId = $body['facility_id'] ?? null;
        $this->assertIsString($encounterRef, $id);
        $this->assertIsString($facilityId, $id);
        $this->assertMatchesRegularExpression('/^ENC-[0-9a-f]{24}$/', $encounterRef, $id);
        $this->assertMatchesRegularExpression('/^FAC-[0-9a-f]{24}$/', $facilityId, $id);
        unset($body['service_date'], $body['facility_id'], $body['encounter_ref']);
        $this->assertSame(
            ClerkPost::canonical(ClerkPost::expectedBody($id, $payload)),
            ClerkPost::canonical($body),
            $id . ': keys, exact values and types',
        );
    }

    #[Test]
    public function aFixtureServiceDateIsTheEncounterDateOfThatScenario(): void
    {
        $byId = [];
        foreach (ParityReference::entries() as $entry) {
            $byId[$entry['id']] = $entry;
        }
        foreach (['S29' => '2026-11-27', 'S33' => '2026-11-22'] as $id => $date) {
            $payload = $byId[$id]['payload'];
            $this->assertSame($date, $payload['service_date'] ?? null);
            $body = ClerkChain::run(ClerkPost::fromPayload($payload), $byId[$id]['patient'], $date)['body'];
            $this->assertSame($date, $body['service_date'] ?? null, $id);
        }
    }

    #[Test]
    public function theTypesOfTheTrickyValuesAreKept(): void
    {
        $byId = [];
        foreach (ParityReference::entries() as $entry) {
            $byId[$entry['id']] = $entry;
        }
        $s10 = ClerkChain::run(ClerkPost::fromPayload($byId['S10']['payload']), 'SYN-P03')['body'];
        $this->assertFalse($s10['at_enrolled_clinic'] ?? null, 'false stays false');
        $s11 = ClerkChain::run(ClerkPost::fromPayload($byId['S11']['payload']), 'SYN-P03')['body'];
        $this->assertSame(420, $s11['gross_sgd'] ?? null);
        $s46 = ClerkChain::run(ClerkPost::fromPayload($byId['S46']['payload']), 'SYN-P05')['body'];
        $this->assertSame(0.5, $s46['days_since_accident'] ?? null, 'a decimal stays a float');
        $s45 = ClerkChain::run(ClerkPost::fromPayload($byId['S45']['payload']), 'SYN-P01')['body'];
        $this->assertSame(1, $s45['days_since_accident'] ?? null, 'a whole number stays an int');
        $s31 = ClerkChain::run(ClerkPost::fromPayload($byId['S31']['payload']), 'SYN-P14')['body'];
        $this->assertSame(ClerkPost::canonical([['type' => 'CDL_DRUG', 'amount' => 2000], ['type' => 'CDL_DRUG', 'amount' => 800], ['type' => 'SERVICE', 'amount' => 700]]), ClerkPost::canonical($s31['line_items'] ?? null));
        $items = $s31['line_items'] ?? null;
        $this->assertIsArray($items);
        $first = $items[0] ?? null;
        $this->assertIsArray($first);
        $this->assertSame(2000, $first['amount'] ?? null, '2000 stays an int');
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function includedKeyProvider(): iterable
    {
        foreach (array_keys(self::INCLUDED) as $key) {
            yield $key => [$key];
        }
    }

    #[Test]
    #[DataProvider('includedKeyProvider')]
    public function everyIncludedKeyIsEnterableAndReachesTheBodyExactlyAsTyped(string $key): void
    {
        [$typed, $expected] = self::INCLUDED[$key];
        $result = ClerkChain::run(['omnisyn_extra' => [$key => $typed]]);

        $this->assertArrayHasKey($key, $result['body']);
        $this->assertSame($expected, $result['body'][$key]);
        $this->assertSame([], $result['notes']);
    }

    #[Test]
    public function theOncologyLineRowsAreEnterable(): void
    {
        $result = ClerkChain::run(['omnisyn_lines' => [['type' => 'SERVICE', 'amount' => '700.5', 'code' => 'ONC-1', 'drug_code' => 'DRG-9']]]);

        $this->assertSame(ClerkPost::canonical([['type' => 'SERVICE', 'amount' => 700.5, 'code' => 'ONC-1', 'drug_code' => 'DRG-9']]), ClerkPost::canonical($result['body']['line_items'] ?? null));
        $this->assertSame([], $result['notes']);
    }

    /**
     * Every contract validate key outside the include list of plan section 2.1 is not enterable: the typed value never
     * reaches the body, one note each, and the check is not stopped.
     *
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function notEnterableKeyProvider(): iterable
    {
        $keys = array_values(array_diff([...BodyAllowList::VALIDATE, 'as_of', 'patient_name', 'nric', 'screening_label', 'injury_description'], self::MODULE_OWNED, array_keys(self::INCLUDED), ['line_items']));
        foreach ($keys as $key) {
            yield $key => [$key];
        }
    }

    #[Test]
    #[DataProvider('notEnterableKeyProvider')]
    public function aKeyOutsideTheIncludeListCannotBeEnteredWhateverItsValueLooksLike(string $key): void
    {
        foreach (['true', 'false', 'TOK-1', '1', '0.5', 'CHRONIC', '2026-11-01', 'Some text'] as $typed) {
            $result = ClerkChain::run(['omnisyn_extra' => [$key => $typed]]);
            $this->assertArrayNotHasKey($key, $result['body'], $key . '=' . $typed);
            $this->assertSame([FeeSheetMapper::NOTE_PASSTHROUGH_DROPPED], $result['notes'], $key . '=' . $typed);
        }
    }

    #[Test]
    public function theNotEnterableListIsTheDeferredAndRefusedKeysOfThePlan(): void
    {
        $deferred = ['valid_referral', 'diagnosis_on_chronic_list', 'claim_as_chronic', 'use_public_scheme', 'payer_order', 'benefit_type', 'symptom_code', 'procedure_intent', 'condition_type', 'accident_date', 'first_visit_date', 'accident_confirmed', 'mom_ireport_ref', 'employer_log_ref', 'episode_token', 'cancer_type', 'active_primaries', 'maf_applied_sgd', 'cdl_drawn_month', 'cancer_services_drawn_year', 'pa_policy_id', 'secondary_pa_policy_id', 'mcaf_signed', 'exclusion_active'];
        $refused = ['screening_label', 'injury_description', 'patient_name', 'nric', 'as_of'];
        $provided = [];
        foreach (self::notEnterableKeyProvider() as $args) {
            $provided[] = $args[0];
        }
        foreach ([...$deferred, ...$refused] as $key) {
            $this->assertContains($key, $provided, $key . ' stays not enterable');
        }
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function moduleOwnedKeyProvider(): iterable
    {
        foreach (self::MODULE_OWNED as $key) {
            yield $key => [$key];
        }
    }

    #[Test]
    #[DataProvider('moduleOwnedKeyProvider')]
    public function aModuleOwnedKeyCanNeverBeOverwrittenThroughTheClerkArray(string $key): void
    {
        $post = ClerkPost::fromPayload(['patient_token' => 'SYN-P01', 'tosp_codes' => ['1B'], 'claim_type' => 'DAY_SURGERY', 'care_setting' => 'DAY_SURGERY', 'gross_sgd' => 2200, 'primary_diagnosis' => 'K80.2']);
        $baseline = ClerkChain::run($post)['body'];
        $post['omnisyn_extra'][$key] = 'ATTACK-1';
        $attacked = ClerkChain::run($post)['body'];

        $this->assertSame($baseline, $attacked, $key . ' keeps the module value');
    }
}
