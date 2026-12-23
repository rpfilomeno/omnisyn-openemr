<?php

/**
 * The optional `detail` object of a claim response (plan omnisyn-panel-design-match, criterion 12): it is decoded
 * leniently. A missing key or a value of the wrong type gives null for that field and never throws; a body that misses
 * a required top-level key still throws ResponseDecodeException.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';
require_once __DIR__ . '/acceptance/panel-design/PanelFixtures.php';

use OpenEMR\Modules\OmniSyn\Client\Dto\ClaimResult;
use OpenEMR\Modules\OmniSyn\Client\ResponseDecodeException;
use OpenEMR\Modules\OmniSyn\Client\ResponseDecoder;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance\PanelDesign\PanelFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class ResponseDecoderDetailTest extends TestCase
{
    /**
     * @param array<string, mixed> $body
     */
    private static function claim(array $body): ClaimResult
    {
        return (new ResponseDecoder())->claim($body);
    }

    /**
     * @return array{maf: int|float|null, gross: int|float|null, employer: ?string, planId: ?string, planName: ?string}
     */
    private static function fields(ClaimResult $result): array
    {
        $detail = $result->detail;
        return [
            'maf' => $detail?->mafAppliedSgd,
            'gross' => $detail?->grossBeforeMafSgd,
            'employer' => $detail?->employerPlan,
            'planId' => $detail?->ipPlanId,
            'planName' => $detail?->ipPlanName,
        ];
    }

    private const NONE = ['maf' => null, 'gross' => null, 'employer' => null, 'planId' => null, 'planName' => null];

    #[Test]
    public function theRecordedS31DetailDecodesToItsValues(): void
    {
        $fields = self::fields(self::claim(PanelFixtures::s31()));

        $this->assertSame(1120, $fields['maf']);
        $this->assertSame(3500, $fields['gross']);
        $this->assertSame('IP-AIA-BLITE', $fields['planId']);
        $this->assertSame('HealthShield Gold Max B Lite', $fields['planName']);
        $this->assertNull($fields['employer']);
    }

    #[Test]
    public function theEmployerPlanAndMoneyAreKeptAsReturnedWithoutRounding(): void
    {
        $fields = self::fields(self::claim(PanelFixtures::s31(['detail' => ['maf_applied_sgd' => 1120.5, 'gross_before_maf' => 3500.25, 'employer_plan' => 'CORP-MNC-01']])));

        $this->assertSame(1120.5, $fields['maf']);
        $this->assertSame(3500.25, $fields['gross']);
        $this->assertSame('CORP-MNC-01', $fields['employer']);
        $this->assertNull($fields['planId']);
        $this->assertNull($fields['planName']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function lenientProvider(): iterable
    {
        yield 'maf is a string' => [['maf_applied_sgd' => '1120', 'gross_before_maf' => 3500], ['gross' => 3500]];
        yield 'maf is a bool' => [['maf_applied_sgd' => true, 'gross_before_maf' => 3500], ['gross' => 3500]];
        yield 'maf is a list' => [['maf_applied_sgd' => [1120], 'gross_before_maf' => 3500], ['gross' => 3500]];
        yield 'gross is a string' => [['maf_applied_sgd' => 1120, 'gross_before_maf' => '3500'], ['maf' => 1120]];
        yield 'gross is null' => [['maf_applied_sgd' => 1120, 'gross_before_maf' => null], ['maf' => 1120]];
        yield 'maf is null' => [['maf_applied_sgd' => null, 'gross_before_maf' => 3500], ['gross' => 3500]];
        yield 'employer plan is an int' => [['employer_plan' => 7, 'maf_applied_sgd' => 5], ['maf' => 5]];
        yield 'employer plan is a list' => [['employer_plan' => ['x'], 'maf_applied_sgd' => 5], ['maf' => 5]];
        yield 'ip ceiling is a list' => [['ip_ceiling' => ['IP-AIA-BLITE', 'HealthShield'], 'maf_applied_sgd' => 5], ['maf' => 5]];
        yield 'ip ceiling is a string' => [['ip_ceiling' => 'IP-AIA-BLITE', 'maf_applied_sgd' => 5], ['maf' => 5]];
        yield 'ip ceiling is null' => [['ip_ceiling' => null, 'maf_applied_sgd' => 5], ['maf' => 5]];
        yield 'plan id is an int, name survives' => [['ip_ceiling' => ['plan_id' => 12, 'plan_name' => 'Gold']], ['planName' => 'Gold']];
        yield 'plan name is an object, id survives' => [['ip_ceiling' => ['plan_id' => 'IP-1', 'plan_name' => ['a' => 1]]], ['planId' => 'IP-1']];
        yield 'empty detail' => [[], []];
        yield 'unknown keys only' => [['something_new' => ['a' => 1]], []];
    }

    /**
     * @param array<string, mixed> $detail
     * @param array<string, mixed> $expected only the fields that must survive; every other field is null
     */
    #[Test]
    #[DataProvider('lenientProvider')]
    public function aSurpriseInTheDetailGivesNullForTheAffectedFieldAndNeverThrows(array $detail, array $expected): void
    {
        $result = self::claim(PanelFixtures::s31(['detail' => $detail]));

        $this->assertSame(array_replace(self::NONE, $expected), self::fields($result));
        $this->assertSame('SI-09', $result->siTemplate, 'the rest of the check is unaffected');
        $this->assertSame('ADVISORY', $result->status);
    }

    /**
     * @return iterable<string, array{mixed}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function wholeDetailProvider(): iterable
    {
        yield 'null' => [null];
        yield 'string' => ['detail'];
        yield 'int' => [5];
        yield 'bool' => [false];
        yield 'list' => [[1, 2, 3]];
    }

    #[Test]
    #[DataProvider('wholeDetailProvider')]
    public function aDetailThatIsNotAnObjectGivesNoFieldsAndNeverThrows(mixed $detail): void
    {
        $result = self::claim(PanelFixtures::s31(['detail' => $detail]));

        $this->assertSame(self::NONE, self::fields($result));
        $this->assertSame(2380, $result->settlement->total);
    }

    #[Test]
    public function aMissingDetailKeyGivesNoFieldsAndNeverThrows(): void
    {
        $body = PanelFixtures::s31();
        unset($body['detail']);
        $result = self::claim($body);

        $this->assertSame(self::NONE, self::fields($result));
        $this->assertSame(2000, $result->settlement->corp);
    }

    #[Test]
    public function theTrailingParameterKeepsTheOldConstructorCallValid(): void
    {
        $result = new ClaimResult(
            'CLEARED',
            [],
            'SI-01',
            new \OpenEMR\Modules\OmniSyn\Client\Dto\Settlement(1, 0, 0, 0, 0, 1, 1, 0),
            '2026-11-27',
            'p',
            'CLM-1',
            'OPENEMR',
            null,
            null,
            null,
            [],
            [],
            [],
        );

        $this->assertNull($result->detail);
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function requiredKeyProvider(): iterable
    {
        foreach (['status', 'err_codes', 'si_template', 'settlement', 'as_of', 'provenance', 'claim_ref', 'source', 'encounter_ref'] as $key) {
            yield $key => [$key];
        }
    }

    #[Test]
    #[DataProvider('requiredKeyProvider')]
    public function aBodyMissingARequiredKeyStillThrowsEvenWithAGoodDetail(string $key): void
    {
        $body = PanelFixtures::s31();
        unset($body[$key]);

        $this->expectException(ResponseDecodeException::class);
        $this->expectExceptionMessage($key);
        self::claim($body);
    }

    #[Test]
    public function aWrongTypedRequiredKeyStillThrows(): void
    {
        $this->expectException(ResponseDecodeException::class);
        self::claim(PanelFixtures::s31(['si_template' => 9]));
    }

    #[Test]
    public function aMissingMoneyKeyInTheSettlementStillThrowsWhileTheDetailIsLenient(): void
    {
        $body = PanelFixtures::s31();
        $this->assertIsArray($body['settlement']);
        unset($body['settlement']['total']);

        $this->expectException(ResponseDecodeException::class);
        self::claim($body);
    }
}
