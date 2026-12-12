<?php

/**
 * Patient attribute mapping (age and residency allow-list) and the residency gate of the patient sync.
 *
 * No PUT and no later validate may happen unless both age and residency can be sourced.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Auth\ActingRole;
use OpenEMR\Modules\OmniSyn\Auth\ActingUser;
use OpenEMR\Modules\OmniSyn\Client\Dto\PatientPutResult;
use OpenEMR\Modules\OmniSyn\Client\Dto\Skipped;
use OpenEMR\Modules\OmniSyn\Client\IdempotencyKeyFactory;
use OpenEMR\Modules\OmniSyn\Client\OmniSynClientInterface;
use OpenEMR\Modules\OmniSyn\Client\SkipReason;
use OpenEMR\Modules\OmniSyn\Mapping\BodyAllowList;
use OpenEMR\Modules\OmniSyn\Mapping\PatientAttributeMapper;
use OpenEMR\Modules\OmniSyn\Mapping\PatientTokenFactory;
use OpenEMR\Modules\OmniSyn\Patient\AgeCalculator;
use OpenEMR\Modules\OmniSyn\Patient\PatientFacts;
use OpenEMR\Modules\OmniSyn\Patient\PatientFactsReaderInterface;
use OpenEMR\Modules\OmniSyn\Patient\PatientSyncRepositoryInterface;
use OpenEMR\Modules\OmniSyn\Patient\PatientSyncService;
use OpenEMR\Modules\OmniSyn\Patient\SetupIssue;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeClock;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\OpenApi;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\Wire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class PatientSyncTest extends TestCase
{
    private const PID = 4242;

    /**
     * @param array<string, string> $map
     */
    private function mapper(?string $fieldId = 'residency', array $map = ['Singaporean' => 'SC', 'PR' => 'PR']): PatientAttributeMapper
    {
        // The fake clock reads 2027-01-15 08:00:00 UTC.
        return new PatientAttributeMapper(new AgeCalculator(new FakeClock(1_800_000_000)), new BodyAllowList(), $fieldId, $map);
    }

    /**
     * @return iterable<string, array{?string, int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function ageProvider(): iterable
    {
        yield 'birthday today' => ['1972-01-15', 55];
        yield 'birthday tomorrow' => ['1972-01-16', 54];
        yield 'birthday yesterday' => ['1972-01-14', 55];
        yield 'newborn born today' => ['2027-01-15', 0];
        yield 'time part ignored' => ['1990-06-30 23:59:59', 36];
        yield 'age exactly 120' => ['1907-01-15', 120];
    }

    #[Test]
    #[DataProvider('ageProvider')]
    public function theAgeIsWholeYearsOnTheInjectedClock(string $dob, int $expected): void
    {
        $result = $this->mapper()->map(new PatientFacts($dob, 'Singaporean'));
        $this->assertNull($result->issue);
        $this->assertSame(['age' => $expected, 'residency' => 'SC'], $result->body);
    }

    /**
     * @return iterable<string, array{?string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function badDobProvider(): iterable
    {
        yield 'no date of birth' => [null];
        yield 'not a date' => ['not-a-date'];
        yield 'impossible date' => ['1990-02-30'];
        yield 'in the future' => ['2027-01-16'];
        yield 'older than 120' => ['1906-01-14'];
    }

    #[Test]
    #[DataProvider('badDobProvider')]
    public function anAgeThatCannotBeSourcedIsASetupIssueNeverAGuess(?string $dob): void
    {
        $result = $this->mapper()->map(new PatientFacts($dob, 'Singaporean'));
        $this->assertNull($result->body);
        $this->assertSame(SetupIssue::AgeUnavailable, $result->issue);
    }

    /**
     * @return iterable<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function residencyProvider(): iterable
    {
        yield 'mapped exactly' => ['Singaporean', 'SC'];
        yield 'mapped case-insensitively' => ['singaporean', 'SC'];
        yield 'mapped with surrounding spaces' => ['  PR  ', 'PR'];
    }

    #[Test]
    #[DataProvider('residencyProvider')]
    public function residencyIsMappedOnlyThroughTheAdminMap(string $raw, string $expected): void
    {
        $result = $this->mapper()->map(new PatientFacts('1972-01-15', $raw));
        $this->assertSame(['age' => 55, 'residency' => $expected], $result->body);
        $this->assertSame([], array_diff(array_keys($result->body ?? []), OpenApi::topLevelKeys(OpenApi::PATIENT)));
    }

    #[Test]
    public function theBodyHoldsExactlyAgeAndResidencyAndNothingElse(): void
    {
        $result = $this->mapper()->map(new PatientFacts('1972-01-15', 'Singaporean'));
        $this->assertSame(['age', 'residency'], array_keys($result->body ?? []));
        $this->assertSame([], OpenApi::violations(OpenApi::PATIENT, $result->body ?? []));
    }

    #[Test]
    public function aMissingResidencyFieldSettingIsASetupIssue(): void
    {
        $result = $this->mapper(null)->map(new PatientFacts('1972-01-15', 'Singaporean'));
        $this->assertNull($result->body);
        $this->assertSame(SetupIssue::ResidencyFieldUnset, $result->issue);
    }

    #[Test]
    public function aBlankResidencyValueIsNotRecorded(): void
    {
        foreach ([null, '', '   '] as $raw) {
            $result = $this->mapper()->map(new PatientFacts('1972-01-15', $raw));
            $this->assertNull($result->body);
            $this->assertSame(SetupIssue::ResidencyNotRecorded, $result->issue);
        }
    }

    #[Test]
    public function aValueOutsideTheMapOrMappedToAnInvalidResidencyIsUnmapped(): void
    {
        $unknown = $this->mapper()->map(new PatientFacts('1972-01-15', 'Martian'));
        $this->assertNull($unknown->body);
        $this->assertSame(SetupIssue::ResidencyUnmapped, $unknown->issue);

        $invalidTarget = $this->mapper('residency', ['Martian' => 'XX'])->map(new PatientFacts('1972-01-15', 'Martian'));
        $this->assertNull($invalidTarget->body);
        $this->assertSame(SetupIssue::ResidencyUnmapped, $invalidTarget->issue);
    }

    private function service(PatientFactsReaderInterface $reader, OmniSynClientInterface $client, PatientSyncRepositoryInterface $state, ?string $fieldId = 'residency'): PatientSyncService
    {
        return new PatientSyncService(
            $reader,
            $this->mapper($fieldId),
            new PatientTokenFactory(Wire::FAKE_SALT, 'default'),
            $state,
            $client,
            new IdempotencyKeyFactory(),
            $fieldId,
        );
    }

    private function user(): ActingUser
    {
        return new ActingUser('42', ActingRole::ClinicClerk, Wire::FACILITY_TOKEN);
    }

    private function reader(?PatientFacts $facts): PatientFactsReaderInterface
    {
        $reader = $this->createStub(PatientFactsReaderInterface::class);
        $reader->method('read')->willReturn($facts);
        return $reader;
    }

    /**
     * @return iterable<string, array{?PatientFacts, ?string, SetupIssue}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function gateProvider(): iterable
    {
        yield 'patient not found' => [null, 'residency', SetupIssue::PatientNotFound];
        yield 'residency field not configured' => [new PatientFacts('1972-01-15', 'Singaporean'), null, SetupIssue::ResidencyFieldUnset];
        yield 'residency not recorded' => [new PatientFacts('1972-01-15', null), 'residency', SetupIssue::ResidencyNotRecorded];
        yield 'residency unmapped' => [new PatientFacts('1972-01-15', 'Martian'), 'residency', SetupIssue::ResidencyUnmapped];
        yield 'age unavailable' => [new PatientFacts(null, 'Singaporean'), 'residency', SetupIssue::AgeUnavailable];
    }

    #[Test]
    #[DataProvider('gateProvider')]
    public function noPutIsSentAndNothingIsStoredWhenTheSetupIsIncomplete(?PatientFacts $facts, ?string $fieldId, SetupIssue $expected): void
    {
        $client = $this->createMock(OmniSynClientInterface::class);
        $client->expects($this->never())->method('putPatient');
        $client->expects($this->never())->method('validate');
        $state = $this->createMock(PatientSyncRepositoryInterface::class);
        $state->expects($this->never())->method('store');

        $outcome = $this->service($this->reader($facts), $client, $state, $fieldId)->ensure($this->user(), self::PID);

        $this->assertFalse($outcome->isReady());
        $this->assertSame($expected, $outcome->issue);
        $this->assertNull($outcome->patientToken);
        $this->assertNull($outcome->skipped);
    }

    #[Test]
    public function aCompleteSetupPutsTheTwoAttributesOnceAndStoresTheHash(): void
    {
        $expectedToken = (new PatientTokenFactory(Wire::FAKE_SALT, 'default'))->forPid(self::PID);
        $client = $this->createMock(OmniSynClientInterface::class);
        $client->expects($this->once())->method('putPatient')
            ->with($this->isInstanceOf(ActingUser::class), $expectedToken, ['age' => 55, 'residency' => 'SC'])
            ->willReturn(new PatientPutResult($expectedToken, true));
        $state = $this->createMock(PatientSyncRepositoryInterface::class);
        $state->method('storedHash')->willReturn(null);
        $state->expects($this->once())->method('store')->with(self::PID, $expectedToken, $this->matchesRegularExpression('/^[0-9a-f]{64}$/'));

        $outcome = $this->service($this->reader(new PatientFacts('1972-01-15', 'Singaporean')), $client, $state)->ensure($this->user(), self::PID);

        $this->assertTrue($outcome->isReady());
        $this->assertSame($expectedToken, $outcome->patientToken);
        $this->assertMatchesRegularExpression(OpenApi::regex('PatientToken'), $expectedToken);
    }

    #[Test]
    public function anUnchangedPatientIsNotPutAgainUnlessForced(): void
    {
        $facts = new PatientFacts('1972-01-15', 'Singaporean');
        $token = (new PatientTokenFactory(Wire::FAKE_SALT, 'default'))->forPid(self::PID);
        $hash = hash('sha256', $token . '|' . (new IdempotencyKeyFactory())->canonicalJson(['age' => 55, 'residency' => 'SC']));

        $client = $this->createMock(OmniSynClientInterface::class);
        $client->expects($this->once())->method('putPatient')->willReturn(new PatientPutResult($token, false));
        $state = $this->createStub(PatientSyncRepositoryInterface::class);
        $state->method('storedHash')->willReturn($hash);

        $service = $this->service($this->reader($facts), $client, $state);
        $this->assertSame($token, $service->ensure($this->user(), self::PID)->patientToken, 'unchanged: ready with no PUT');
        $this->assertSame($token, $service->ensure($this->user(), self::PID, true)->patientToken, 'forced: one PUT');
    }

    #[Test]
    public function aSkippedPutIsReportedAndNothingIsStored(): void
    {
        $client = $this->createStub(OmniSynClientInterface::class);
        $client->method('putPatient')->willReturn(new Skipped(SkipReason::Timeout));
        $state = $this->createMock(PatientSyncRepositoryInterface::class);
        $state->method('storedHash')->willReturn(null);
        $state->expects($this->never())->method('store');

        $outcome = $this->service($this->reader(new PatientFacts('1972-01-15', 'Singaporean')), $client, $state)->ensure($this->user(), self::PID);

        $this->assertFalse($outcome->isReady());
        $this->assertSame(SkipReason::Timeout, $outcome->skipped?->reason);
        $this->assertNull($outcome->issue);
    }
}
