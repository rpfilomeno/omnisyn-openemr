<?php

/**
 * Clerk typed values (gross amount, claim type, care setting) travel through CheckController to the validate request unchanged or not at all.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Mapping\FeeSheetMapper;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ControllerRig;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeHttpClient;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\OpenApi;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class CheckControllerPassThroughTest extends TestCase
{
    /**
     * Runs one check with the given extra posted fields and returns the decoded response plus the raw validate request body.
     * A gross amount is posted unless the fields name one, because a blank gross is held before any request (see
     * CheckControllerNeedsGrossTest).
     *
     * @param array<string, mixed> $fields
     * @return array{state: mixed, html: string, body: string, json: array<string, mixed>}
     */
    private function check(array $fields): array
    {
        $rig = new ControllerRig($this);
        $rig->h->http->enqueue($rig->putOk(), FakeHttpClient::json(200, $rig->claim('CLEARED')));

        $response = ControllerRig::decode($rig->check()->handle($rig->post([
            'source' => 'post',
            'bill' => [['code_type' => 'TOSP', 'code' => '1B', 'units' => '1']],
        ] + $fields + ['omnisyn_gross_sgd' => ControllerRig::GROSS])));

        $this->assertSame(['PUT /integration/v1/patients/' . $rig->tokens->forPid(ControllerRig::PID), 'POST /integration/v1/claims/validate'], $rig->sent(), 'a typed value never stops the check from being sent');
        $request = $rig->h->http->requests()[1];
        $json = $request->json();
        $this->assertIsArray($json);
        $html = $response['html'] ?? null;
        $this->assertIsString($html);
        return ['state' => $response['state'] ?? null, 'html' => $html, 'body' => $request->body, 'json' => $json];
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function acceptedGrossProvider(): iterable
    {
        yield 'two decimals with a trailing zero' => ['420.50', '420.5', false];
        yield 'one decimal' => ['0.30', '0.3', false];
        yield 'large with cents' => ['1234567.89', '1234567.89', false];
        yield 'whole number stays an integer' => ['420', '420', true];
        yield 'zero' => ['0', '0', true];
        yield 'zero fraction is kept as a float' => ['420.00', '420.0', false];
        yield 'the maximum' => ['100000000', '100000000', true];
        yield 'the maximum with a fraction' => ['100000000.0', '100000000.0', false];
        yield 'surrounding blanks are trimmed' => ['  12.5 ', '12.5', false];
    }

    #[Test]
    #[DataProvider('acceptedGrossProvider')]
    public function aTypedGrossAmountReachesTheValidateBodyAsTheSameJsonNumber(string $typed, string $serialised, bool $isInt): void
    {
        $result = $this->check(['omnisyn_gross_sgd' => $typed]);

        $this->assertSame(1, preg_match('/"gross_sgd":([0-9.]+)[,}]/', $result['body'], $m), 'gross_sgd is a bare JSON number in ' . $result['body']);
        $this->assertSame($serialised, $m[1]);
        $this->assertSame($isInt ? (int) $typed : (float) $typed, $result['json']['gross_sgd'] ?? null);
        $this->assertStringNotContainsString(FeeSheetMapper::NOTE_PASSTHROUGH_DROPPED, $result['html']);
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function rejectedGrossProvider(): iterable
    {
        yield 'exponent' => ['1e3'];
        yield 'negative' => ['-5'];
        yield 'plus sign' => ['+5'];
        yield 'leading dot' => ['.5'];
        yield 'trailing dot' => ['5.'];
        yield 'decimal comma' => ['12,50'];
        yield 'text' => ['abc'];
        yield 'thousands blank' => ['1 000'];
        yield 'two dots' => ['1.2.3'];
        yield 'hex' => ['0x1A'];
        yield 'just above the maximum' => ['100000001'];
        yield 'just above the maximum with a fraction' => ['100000000.01'];
        yield 'integer overflow' => ['999999999999999999999'];
        yield 'markup' => ['<b>5</b>'];
    }

    #[Test]
    #[DataProvider('rejectedGrossProvider')]
    public function anInvalidOrOutOfRangeGrossIsDroppedWithOneNoteAndNeverSent(string $typed): void
    {
        $rig = new ControllerRig($this);
        $rig->h->http->enqueue($rig->putOk(), FakeHttpClient::json(200, $rig->claim('CLEARED')));

        $response = ControllerRig::decode($rig->check()->handle($rig->post([
            'source' => 'post',
            'bill' => [['code_type' => 'TOSP', 'code' => '1B', 'units' => '1']],
            'omnisyn_claim_type' => 'ACUTE_GP',
            'omnisyn_gross_sgd' => $typed,
        ])));

        $html = $response['html'] ?? null;
        $this->assertIsString($html);
        $this->assertSame([], $rig->sent(), 'nothing is sent, so the typed text cannot reach a body');
        $this->assertSame(1, substr_count($html, FeeSheetMapper::NOTE_PASSTHROUGH_DROPPED));
        $this->assertSame('needs_gross', $response['state'] ?? null, 'the clerk is asked for a usable amount');
    }

    #[Test]
    #[DataProvider('rejectedGrossProvider')]
    public function anInvalidGrossOnAnExemptClaimTypeIsDroppedWithOneNoteAndTheCheckRuns(string $typed): void
    {
        $result = $this->check(['omnisyn_gross_sgd' => $typed, 'omnisyn_claim_type' => 'ONCOLOGY', 'omnisyn_lines' => [['type' => 'CDL_DRUG', 'amount' => '2000']]]);

        $this->assertArrayNotHasKey('gross_sgd', $result['json']);
        $this->assertStringNotContainsString('gross_sgd', $result['body']);
        $this->assertStringNotContainsString($typed, $result['body']);
        $this->assertSame(1, substr_count($result['html'], FeeSheetMapper::NOTE_PASSTHROUGH_DROPPED));
        $this->assertSame('checked', $result['state'], 'the check itself still runs');
    }

    #[Test]
    public function aBlankGrossOnAnExemptClaimTypeSendsNothingAndSaysNothing(): void
    {
        $result = $this->check(['omnisyn_gross_sgd' => '   ', 'omnisyn_claim_type' => 'ONCOLOGY', 'omnisyn_lines' => [['type' => 'CDL_DRUG', 'amount' => '2000']]]);

        $this->assertArrayNotHasKey('gross_sgd', $result['json']);
        $this->assertStringNotContainsString(FeeSheetMapper::NOTE_PASSTHROUGH_DROPPED, $result['html']);
    }

    /**
     * @return list<string>
     */
    private static function claimTypes(): array
    {
        $node = OpenApi::doc();
        foreach (['paths', '/integration/v1/claims/validate', 'post', 'requestBody', 'content', 'application/json', 'schema', 'properties', 'claim_type'] as $key) {
            $node = OpenApi::obj($node, $key)[$key] ?? null;
        }
        return OpenApi::strings(OpenApi::obj($node, 'claim_type')['enum'] ?? null, 'claim_type.enum');
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function claimTypeProvider(): iterable
    {
        foreach (self::claimTypes() as $value) {
            yield $value => [$value];
        }
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function careSettingProvider(): iterable
    {
        foreach (OpenApi::enumOf('CareSetting') as $value) {
            yield $value => [$value];
        }
    }

    #[Test]
    #[DataProvider('claimTypeProvider')]
    public function everyOpenApiClaimTypeIsPassedThrough(string $value): void
    {
        $result = $this->check(['omnisyn_claim_type' => $value]);

        $this->assertSame($value, $result['json']['claim_type'] ?? null);
        $this->assertArrayNotHasKey('care_setting', $result['json']);
        $this->assertStringNotContainsString(FeeSheetMapper::NOTE_PASSTHROUGH_DROPPED, $result['html']);
    }

    #[Test]
    #[DataProvider('careSettingProvider')]
    public function everyOpenApiCareSettingIsPassedThrough(string $value): void
    {
        $result = $this->check(['omnisyn_care_setting' => $value]);

        $this->assertSame($value, $result['json']['care_setting'] ?? null);
        $this->assertArrayNotHasKey('claim_type', $result['json']);
        $this->assertStringNotContainsString(FeeSheetMapper::NOTE_PASSTHROUGH_DROPPED, $result['html']);
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function notAnEnumValueProvider(): iterable
    {
        yield 'lower case' => ['day_surgery'];
        yield 'unknown' => ['OTHER'];
        yield 'a claim type that only looks like one' => ['SOC_OUTPATIENTS'];
        yield 'markup' => ['<script>'];
    }

    #[Test]
    #[DataProvider('notAnEnumValueProvider')]
    public function aClaimTypeOutsideTheEnumIsDroppedWithANote(string $value): void
    {
        $result = $this->check(['omnisyn_claim_type' => $value]);

        $this->assertArrayNotHasKey('claim_type', $result['json']);
        $this->assertStringNotContainsString($value, $result['body']);
        $this->assertSame(1, substr_count($result['html'], FeeSheetMapper::NOTE_PASSTHROUGH_DROPPED));
    }

    #[Test]
    public function aCareSettingPostedAsAClaimTypeIsDroppedWithANote(): void
    {
        $result = $this->check(['omnisyn_claim_type' => 'OUTPATIENT']);

        $this->assertArrayNotHasKey('claim_type', $result['json']);
        $this->assertSame(1, substr_count($result['html'], FeeSheetMapper::NOTE_PASSTHROUGH_DROPPED));
    }

    #[Test]
    public function aClaimTypePostedAsACareSettingIsDroppedWithANote(): void
    {
        $result = $this->check(['omnisyn_care_setting' => 'CDMP']);

        $this->assertArrayNotHasKey('care_setting', $result['json']);
        $this->assertSame(1, substr_count($result['html'], FeeSheetMapper::NOTE_PASSTHROUGH_DROPPED));
    }

    #[Test]
    #[DataProvider('notAnEnumValueProvider')]
    public function aCareSettingOutsideTheEnumIsDroppedWithANote(string $value): void
    {
        $result = $this->check(['omnisyn_care_setting' => $value]);

        $this->assertArrayNotHasKey('care_setting', $result['json']);
        $this->assertStringNotContainsString($value, $result['body']);
        $this->assertSame(1, substr_count($result['html'], FeeSheetMapper::NOTE_PASSTHROUGH_DROPPED));
    }

    #[Test]
    public function aValueWithSurroundingBlanksIsTrimmedBeforeTheEnumCheck(): void
    {
        $result = $this->check(['omnisyn_claim_type' => ' CDMP ', 'omnisyn_care_setting' => "\tINPATIENT\n"]);

        $this->assertSame('CDMP', $result['json']['claim_type'] ?? null);
        $this->assertSame('INPATIENT', $result['json']['care_setting'] ?? null);
    }
}
