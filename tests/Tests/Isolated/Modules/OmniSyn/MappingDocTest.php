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
        $noSource = array_diff($validate, self::VALIDATE_MAPPED, self::VALIDATE_CONDITIONAL);
        $this->assertGreaterThan(40, count($noSource));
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
}
