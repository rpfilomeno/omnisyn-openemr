<?php

/**
 * TOSP band translation in FeeSheetMapper: a fee-sheet line whose code the resolver knows is sent as its band; anything
 * else is sent exactly as before.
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
use OpenEMR\Modules\OmniSyn\Mapping\EncounterRefFactory;
use OpenEMR\Modules\OmniSyn\Mapping\FacilityTokenFactory;
use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetLine;
use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetMapper;
use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetSnapshot;
use OpenEMR\Modules\OmniSyn\Mapping\PatientTokenFactory;
use OpenEMR\Modules\OmniSyn\Mapping\TospBandResolver;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\SpyBandResolver;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Wire;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class CodeListBandMappingTest extends TestCase
{
    private static function resolver(): SpyBandResolver
    {
        return new SpyBandResolver(['SA701B' => '3A', 'OSD-2B-POLYP' => '2B', 'SB802H' => '5A']);
    }

    /**
     * @param list<array{0: string, 1: string}> $lines [code type, code]
     * @param list<string> $types
     */
    private function map(array $lines, ?TospBandResolver $resolver, array $types = ['CPT4']): \OpenEMR\Modules\OmniSyn\Mapping\MappingResult
    {
        $built = [];
        foreach ($lines as [$type, $code]) {
            $built[] = new FeeSheetLine($type, $code, '', 1, '');
        }
        $mapper = new FeeSheetMapper(
            new PatientTokenFactory(Wire::FAKE_SALT, 'default', [7 => 'OEMR-0123456789abcdef01234567']),
            new EncounterRefFactory(Wire::FAKE_SALT, 'default'),
            new FacilityTokenFactory(Wire::FAKE_SALT, 'default'),
            new BodyAllowList(),
            $types,
            $resolver,
        );
        return $mapper->map(new FeeSheetSnapshot(7, 100, '2026-11-27', 5, $built));
    }

    /**
     * @param list<array{0: string, 1: string}> $lines
     * @param list<string> $types
     * @return list<string>
     */
    private function sent(array $lines, ?TospBandResolver $resolver, array $types = ['CPT4']): array
    {
        $body = $this->map($lines, $resolver, $types)->body;
        $codes = $body['tosp_codes'] ?? [];
        $this->assertIsArray($codes);
        return array_values(array_map(static fn(mixed $code): string => is_string($code) ? $code : '?', $codes));
    }

    #[Test]
    public function catalogueLinesAreSentAsBandsInLineOrderAndOtherCodesUnchanged(): void
    {
        $lines = [['CPT4', 'SA701B'], ['CPT4', 'OSD-2B-POLYP'], ['CPT4', '1B'], ['CPT4', '99213'], ['HCPCS', 'OS-WI-CONS']];

        $this->assertSame(['3A', '2B', '1B', '99213'], $this->sent($lines, self::resolver()));
    }

    #[Test]
    public function anHcpcsServiceLineIsNeverInTospCodesAndTheResolverIsNeverAskedAboutIt(): void
    {
        $resolver = self::resolver();

        $sent = $this->sent([['HCPCS', 'OS-WI-CONS'], ['CPT4', 'SA701B']], $resolver);

        $this->assertSame(['3A'], $sent);
        $this->assertSame([[['SA701B'], ['CPT4']]], $resolver->calls);
    }

    #[Test]
    public function aLineWithOnlyHcpcsCodesSendsNoTospCodesAndDoesNotCallTheResolver(): void
    {
        $resolver = self::resolver();

        $body = $this->map([['HCPCS', 'OS-WI-CONS']], $resolver)->body;

        $this->assertArrayNotHasKey('tosp_codes', $body);
        $this->assertSame([], $resolver->calls);
    }

    #[Test]
    public function theLookupIsCaseInsensitiveOnTheCodeAndTheSentValueIsTheBand(): void
    {
        $this->assertSame(['3A'], $this->sent([['cpt4', 'sa701b']], self::resolver()));
    }

    #[Test]
    public function aRepeatedCodeIsTranslatedEachTime(): void
    {
        $this->assertSame(['3A', '3A', '2B'], $this->sent([['CPT4', 'SA701B'], ['CPT4', 'SA701B'], ['CPT4', 'OSD-2B-POLYP']], self::resolver()));
    }

    #[Test]
    public function aResolverThatFindsNothingGivesTheSameBodyAsNoResolverForEveryInput(): void
    {
        $inputs = [
            [],
            [['CPT4', '99213']],
            [['CPT4', '1B'], ['CPT4', '2C'], ['CPT4', 'MSP']],
            [['HCPCS', 'OS-WI-CONS'], ['CPT4', '99213']],
            [['CPT4', 'bad code!'], ['CPT4', '99214']],
            [['ICD10', 'K80.20'], ['CPT4', '3A']],
            [['CPT4', 'SA701B'], ['CPT4', 'OSD-2B-POLYP']],
        ];
        foreach ($inputs as $i => $lines) {
            $none = $this->map($lines, null);
            $empty = $this->map($lines, new SpyBandResolver([]));
            $this->assertSame(json_encode($none->body, JSON_THROW_ON_ERROR), json_encode($empty->body, JSON_THROW_ON_ERROR), 'input ' . $i);
            $this->assertSame($none->notes, $empty->notes, 'input ' . $i);
        }
    }

    #[Test]
    public function aBodyWithoutCatalogueCodesIsByteIdenticalWithAResolverThatKnowsOtherCodes(): void
    {
        $lines = [['CPT4', '99213'], ['CPT4', '1B'], ['HCPCS', 'OS-WI-CONS']];

        $with = $this->map($lines, self::resolver());
        $without = $this->map($lines, null);

        $this->assertSame(json_encode($without->body, JSON_THROW_ON_ERROR), json_encode($with->body, JSON_THROW_ON_ERROR));
        $this->assertSame(['99213', '1B'], $this->sent($lines, self::resolver()));
    }

    #[Test]
    public function aBandIsNeverInventedForACodeTheResolverDoesNotKnow(): void
    {
        $this->assertSame(['ZZ999'], $this->sent([['CPT4', 'ZZ999']], self::resolver()));
    }

    #[Test]
    public function aCodeThatFailsTheFormatIsStillDroppedAndNeverSentToTheResolver(): void
    {
        $resolver = self::resolver();

        $result = $this->map([['CPT4', 'SA701B'], ['CPT4', 'not valid!']], $resolver);

        $this->assertSame(['3A'], $result->body['tosp_codes']);
        $this->assertSame([FeeSheetMapper::NOTE_CODE_DROPPED], $result->notes);
        $this->assertSame([[['SA701B'], ['CPT4']]], $resolver->calls);
    }

    #[Test]
    public function moreThanTwentyCodesStillSendsNoneAndTheResolverIsNotAsked(): void
    {
        $lines = [];
        for ($i = 0; $i < 21; $i++) {
            $lines[] = ['CPT4', 'SA701B'];
        }
        $resolver = self::resolver();

        $result = $this->map($lines, $resolver);

        $this->assertArrayNotHasKey('tosp_codes', $result->body);
        $this->assertSame([FeeSheetMapper::NOTE_TOO_MANY_CODES], $result->notes);
        $this->assertSame([], $resolver->calls);
    }

    #[Test]
    public function theResolverIsToldTheConfiguredTypesInUpperCase(): void
    {
        $resolver = self::resolver();

        $this->sent([['cpt4', 'SA701B'], ['icd10', 'K80.20']], $resolver, ['cpt4']);

        $this->assertSame([[['SA701B'], ['CPT4']]], $resolver->calls);
    }

    #[Test]
    public function noConfiguredTospTypeSendsNothingAndAsksNothing(): void
    {
        $resolver = self::resolver();

        $body = $this->map([['CPT4', 'SA701B']], $resolver, [])->body;

        $this->assertArrayNotHasKey('tosp_codes', $body);
        $this->assertSame([], $resolver->calls);
    }

    #[Test]
    public function theBodyStillPassesTheAllowListWithBands(): void
    {
        $body = $this->map([['CPT4', 'SA701B'], ['CPT4', 'OSD-2B-POLYP']], self::resolver())->body;

        (new BodyAllowList())->assertValidate($body);
        $this->assertSame(['3A', '2B'], $body['tosp_codes']);
    }
}
