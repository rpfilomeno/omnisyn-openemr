<?php

/**
 * docs/MAPPING.md must account for every key of the validate and patient PUT schemas.
 *
 * Covers plan acceptance criterion 26: each schema key is mentioned once per body that has it,
 * and keys the mapper has no source for say "omitted" on their row.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';

use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\OpenApi;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class MappingDocTest extends TestCase
{
    private const VALIDATE_MAPPED = ['patient_token', 'encounter_ref', 'service_date', 'facility_id', 'tosp_codes'];
    private const VALIDATE_CONDITIONAL = ['primary_diagnosis', 'care_setting', 'claim_type', 'gross_sgd'];
    private const PUT_MAPPED = ['age', 'residency'];
    /** The "include" rows of plan omnisyn-clerk-passthrough, section 2.1: keys a clerk can enter, so they are no longer "sent as omitted". */
    private const VALIDATE_PASSTHROUGH = ['screening', 'exclusion', 'panel_specialist', 'named_doctor', 'at_enrolled_clinic', 'scheme', 'cdmp_chronicity', 'service_class', 'accident_flag', 'accident_status', 'referral', 'service', 'scan_type', 'service_type', 'accident_ref', 'admission_token', 'days_since_accident', 'mc_days', 'light_duty_days', 'other_payer_paid_sgd', 'approved_log_sgd', 'line_items'];

    /**
     * @return list<string> the lines of MAPPING.md
     */
    private function lines(): array
    {
        $path = dirname(__DIR__, 5) . '/interface/modules/custom_modules/oe-module-omnisyn/docs/MAPPING.md';
        $this->assertFileExists($path);
        return explode("\n", (string) file_get_contents($path));
    }

    /**
     * @param list<string> $lines
     * @return list<string> the lines that mention the key in backticks
     */
    private static function mentions(array $lines, string $key): array
    {
        return array_values(array_filter($lines, static fn (string $l): bool => str_contains($l, '`' . $key . '`')));
    }

    #[Test]
    public function everySchemaKeyIsMentionedOncePerBodyThatHasIt(): void
    {
        $lines = $this->lines();
        $validate = OpenApi::topLevelKeys(OpenApi::VALIDATE);
        $put = OpenApi::topLevelKeys(OpenApi::PATIENT);
        foreach (array_unique([...$validate, ...$put]) as $key) {
            $expected = (in_array($key, $validate, true) ? 1 : 0) + (in_array($key, $put, true) ? 1 : 0);
            $this->assertCount($expected, self::mentions($lines, $key), 'MAPPING.md must mention `' . $key . '` exactly ' . $expected . ' time(s)');
        }
    }

    #[Test]
    public function keysWithNoSourceAreMarkedSentAsOmitted(): void
    {
        $lines = $this->lines();
        $validate = OpenApi::topLevelKeys(OpenApi::VALIDATE);
        $noSource = array_diff($validate, self::VALIDATE_MAPPED, self::VALIDATE_CONDITIONAL, self::VALIDATE_PASSTHROUGH);
        foreach ([...self::VALIDATE_MAPPED, ...self::VALIDATE_CONDITIONAL, ...self::VALIDATE_PASSTHROUGH] as $sourced) {
            $this->assertContains($sourced, $validate, $sourced . ' is a contract validate key');
        }
        $expectedCount = count($validate) - count(self::VALIDATE_MAPPED) - count(self::VALIDATE_CONDITIONAL) - count(self::VALIDATE_PASSTHROUGH);
        $this->assertGreaterThan(0, $expectedCount);
        $this->assertCount($expectedCount, $noSource, 'every contract key without a source is a deferred or refused key');
        foreach ($noSource as $key) {
            foreach (self::mentions($lines, $key) as $line) {
                $this->assertStringContainsStringIgnoringCase('omitted', $line, '`' . $key . '` has no source and must say so');
            }
        }
        $putNoSource = array_diff(OpenApi::topLevelKeys(OpenApi::PATIENT), self::PUT_MAPPED);
        foreach ($putNoSource as $key) {
            $this->assertNotSame([], self::mentions($lines, $key));
        }
    }

    #[Test]
    public function everyIncludedPassThroughKeyHasExactlyOneValidateRowThatNamesItsRuleAndNoLongerSaysOmitted(): void
    {
        $lines = $this->lines();
        $validate = OpenApi::topLevelKeys(OpenApi::VALIDATE);
        foreach (self::VALIDATE_PASSTHROUGH as $key) {
            $this->assertContains($key, $validate, $key . ' is a contract key');
            $rows = array_values(array_filter(self::mentions($lines, $key), static fn (string $l): bool => str_contains($l, '| validate |')));
            $this->assertCount(1, $rows, 'exactly one validate row for `' . $key . '`');
            $this->assertStringNotContainsStringIgnoringCase('sent as omitted', $rows[0], '`' . $key . '` can be entered, so its row names the rule');
            $this->assertGreaterThan(40, strlen($rows[0]), '`' . $key . '` row names its rule');
        }
    }

    #[Test]
    public function deferredAndRefusedKeysStillSayTheyAreSentAsOmitted(): void
    {
        $lines = $this->lines();
        $deferred = ['valid_referral', 'diagnosis_on_chronic_list', 'claim_as_chronic', 'use_public_scheme', 'payer_order', 'benefit_type', 'symptom_code', 'procedure_intent', 'condition_type', 'accident_date', 'first_visit_date', 'accident_confirmed', 'mom_ireport_ref', 'employer_log_ref', 'episode_token', 'cancer_type', 'active_primaries', 'maf_applied_sgd', 'cdl_drawn_month', 'cancer_services_drawn_year', 'pa_policy_id', 'secondary_pa_policy_id', 'mcaf_signed', 'exclusion_active'];
        foreach ($deferred as $key) {
            $rows = self::mentions($lines, $key);
            $this->assertNotSame([], $rows, $key);
            foreach ($rows as $line) {
                $this->assertStringContainsStringIgnoringCase('sent as omitted', $line, '`' . $key . '` is deferred and must still say so');
            }
        }
    }

    #[Test]
    public function sourcedKeysDoNotClaimToBeOmitted(): void
    {
        $lines = $this->lines();
        foreach (self::VALIDATE_MAPPED as $key) {
            foreach (self::mentions($lines, $key) as $line) {
                $this->assertStringNotContainsStringIgnoringCase('sent as omitted', $line, '`' . $key . '` is mapped');
            }
        }
    }

    #[Test]
    public function theGapsThatNeedAUserDecisionAreNamed(): void
    {
        $text = implode("\n", $this->lines());
        $this->assertStringContainsStringIgnoringCase('residency', $text);
        $this->assertStringContainsString('gross_sgd', $text);
        $this->assertStringContainsString('line_items', $text);
        $this->assertStringContainsString('primary_diagnosis', $text);
    }

    #[Test]
    public function theDocNamesTheThreeAllowedReferencePrefixes(): void
    {
        $text = implode("\n", $this->lines());
        foreach (['PA-ACC-', 'WICA-', 'OMN-EP-ADM-'] as $prefix) {
            $this->assertStringContainsString('`' . $prefix . '`', $text, 'MAPPING.md must name the allowed prefix ' . $prefix);
        }
    }
}
