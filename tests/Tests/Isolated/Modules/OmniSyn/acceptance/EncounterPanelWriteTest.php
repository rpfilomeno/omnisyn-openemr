<?php

/**
 * Plan omnisyn-saved-sheet-toolbar, criteria 9 to 13: what the check endpoint remembers per encounter. Only a Check
 * that reached OmniSync and got an answer of any status stores the posted claim type and care setting, for the
 * session's patient and encounter, with the acting user and the injected clock. The controller, the presenter and
 * the Twig template are the real ones; the HTTP client and the repository are fakes.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Acceptance;

require_once dirname(__DIR__) . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Patient\PatientFacts;
use OpenEMR\Modules\OmniSyn\Web\ResultPresenter;
use OpenEMR\Modules\OmniSyn\Web\SessionUser;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ControllerRig;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeDbalException;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeHttpClient;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\PanelRig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class EncounterPanelWriteTest extends TestCase
{
    private const KEY = ControllerRig::PID . ':' . ControllerRig::ENCOUNTER;
    private const CLAIM_A = ResultPresenter::CLAIM_TYPES[2];
    private const CARE_A = ResultPresenter::CARE_SETTINGS[2];
    private const CLAIM_B = ResultPresenter::CLAIM_TYPES[0];
    private const CARE_B = ResultPresenter::CARE_SETTINGS[1];

    /**
     * @return array<string, mixed>
     */
    private static function fields(?string $claim, ?string $care): array
    {
        return ['omnisyn_claim_type' => $claim ?? '', 'omnisyn_care_setting' => $care ?? ''];
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function statusProvider(): iterable
    {
        yield 'CLEARED' => ['CLEARED'];
        yield 'ADVISORY' => ['ADVISORY'];
        yield 'BLOCKED' => ['BLOCKED'];
    }

    #[Test]
    #[DataProvider('statusProvider')]
    public function aCheckedOutcomeOfAnyStatusStoresOneRowWithTheUserAndTheClockTime(string $status): void
    {
        $rig = new PanelRig($this);
        $rig->rig->h->http->enqueue($rig->rig->putOk(), FakeHttpClient::json(200, $rig->rig->claim($status)));

        $body = ControllerRig::decode($rig->controller()->handle($rig->check(self::fields(self::CLAIM_A, self::CARE_A))));

        $this->assertSame('checked', $body['state']);
        $this->assertSame([self::KEY], array_keys($rig->panels->rows));
        $row = $rig->panels->rows[self::KEY];
        $this->assertSame(ControllerRig::PID, $row['pid']);
        $this->assertSame(ControllerRig::ENCOUNTER, $row['encounter']);
        $this->assertSame(self::CLAIM_A, $row['claimType']);
        $this->assertSame(self::CARE_A, $row['careSetting']);
        $this->assertSame('42', $row['userId']);
        $this->assertSame($rig->rig->h->clock->timestamp(), $row['at']->getTimestamp());
    }

    #[Test]
    public function aSecondCheckWithOtherValuesUpdatesTheSameRow(): void
    {
        $rig = new PanelRig($this);
        $controller = $rig->controller();
        $rig->rig->h->http->enqueue(
            $rig->rig->putOk(),
            FakeHttpClient::json(200, $rig->rig->claim('CLEARED')),
            FakeHttpClient::json(200, $rig->rig->claim('ADVISORY')),
        );

        $controller->handle($rig->check(self::fields(self::CLAIM_A, self::CARE_A)));
        $rig->rig->h->clock->advance(90);
        $rig->rig->gate->user = new SessionUser(77, 'clinic_user');
        $second = ControllerRig::decode($controller->handle($rig->check(self::fields(self::CLAIM_B, self::CARE_B))));

        $this->assertSame('checked', $second['state']);
        $this->assertSame([self::KEY], array_keys($rig->panels->rows), 'still one row');
        $row = $rig->panels->rows[self::KEY];
        $this->assertSame(self::CLAIM_B, $row['claimType']);
        $this->assertSame(self::CARE_B, $row['careSetting']);
        $this->assertSame('77', $row['userId']);
        $this->assertSame(1_800_000_090, $row['at']->getTimestamp());
    }

    /**
     * Plants a row, runs the scenario and asserts the row is still the planted one and nothing was written.
     */
    private function assertNothingWritten(PanelRig $rig, \Closure $run): void
    {
        $rig->panels->plant(ControllerRig::PID, ControllerRig::ENCOUNTER, self::CLAIM_B, self::CARE_B);
        $before = $rig->panels->rows;

        $run($rig);

        $this->assertSame(0, $rig->panels->rememberCalls, 'remember() was not called');
        $this->assertEquals($before, $rig->panels->rows, 'the stored row is unchanged');
    }

    #[Test]
    public function aSkippedOutcomeWritesNothing(): void
    {
        $rig = new PanelRig($this);
        $rig->rig->h->http->enqueue($rig->rig->putOk(), FakeHttpClient::json(500, ['message' => 'boom']), ControllerRig::eventOk());

        $this->assertNothingWritten($rig, function (PanelRig $rig): void {
            $body = ControllerRig::decode($rig->controller()->handle($rig->check(self::fields(self::CLAIM_A, self::CARE_A))));
            $this->assertSame('skipped', $body['state']);
        });
    }

    #[Test]
    public function aMissingResidencyWritesNothing(): void
    {
        $rig = new PanelRig($this);
        $rig->rig->facts->facts = new PatientFacts('1970-01-01', null);

        $this->assertNothingWritten($rig, function (PanelRig $rig): void {
            $body = ControllerRig::decode($rig->controller()->handle($rig->check(self::fields(self::CLAIM_A, self::CARE_A))));
            $this->assertSame('residency', $body['state']);
        });
    }

    #[Test]
    public function anUnreadablePatientWritesNothing(): void
    {
        $rig = new PanelRig($this);
        $rig->rig->facts->facts = null;

        $this->assertNothingWritten($rig, function (PanelRig $rig): void {
            $body = ControllerRig::decode($rig->controller()->handle($rig->check(self::fields(self::CLAIM_A, self::CARE_A))));
            $this->assertSame('setup', $body['state']);
        });
    }

    #[Test]
    public function noEncounterInTheSessionWritesNothing(): void
    {
        $rig = new PanelRig($this);
        $rig->rig->gate->encounter = 0;

        $this->assertNothingWritten($rig, function (PanelRig $rig): void {
            $body = ControllerRig::decode($rig->controller()->handle($rig->check(self::fields(self::CLAIM_A, self::CARE_A))));
            $this->assertSame('setup', $body['state']);
        });
    }

    #[Test]
    public function anUnmappedUserWritesNothing(): void
    {
        $rig = new PanelRig($this);
        $rig->rig->gate->user = new SessionUser(9, 'nobody');

        $this->assertNothingWritten($rig, function (PanelRig $rig): void {
            $body = ControllerRig::decode($rig->controller()->handle($rig->check(self::fields(self::CLAIM_A, self::CARE_A))));
            $this->assertSame('unavailable', $body['state']);
        });
    }

    #[Test]
    public function anUnconfiguredModuleWritesNothing(): void
    {
        $rig = new PanelRig($this, true, false);

        $this->assertNothingWritten($rig, function (PanelRig $rig): void {
            $body = ControllerRig::decode($rig->controller()->handle($rig->check(self::fields(self::CLAIM_A, self::CARE_A))));
            $this->assertSame('setup', $body['state']);
        });
    }

    #[Test]
    public function aDeniedRequestWritesNothing(): void
    {
        $rig = new PanelRig($this);
        $rig->rig->gate->mayCheck = false;

        $this->assertNothingWritten($rig, function (PanelRig $rig): void {
            $response = $rig->controller()->handle($rig->check(self::fields(self::CLAIM_A, self::CARE_A)));
            $this->assertSame(403, $response->getStatusCode());
        });
    }

    #[Test]
    public function aRequestWithoutACsrfTokenWritesNothing(): void
    {
        $rig = new PanelRig($this);

        $this->assertNothingWritten($rig, function (PanelRig $rig): void {
            $response = $rig->controller()->handle($rig->rig->post(self::fields(self::CLAIM_A, self::CARE_A) + ['source' => 'saved'], false));
            $this->assertSame(403, $response->getStatusCode());
        });
    }

    #[Test]
    public function theInitActionWritesNothingEvenWithValuesPosted(): void
    {
        $rig = new PanelRig($this);
        $rig->saveLine('10.00');

        $this->assertNothingWritten($rig, function (PanelRig $rig): void {
            $body = ControllerRig::decode($rig->controller()->handle($rig->rig->post(['action' => 'init'] + self::fields(self::CLAIM_A, self::CARE_A))));
            $this->assertSame('init', $body['state']);
        });
    }

    /**
     * @return iterable<string, array{?string, ?string, ?string, ?string}> posted claim, posted care, stored claim, stored care
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function postedValueProvider(): iterable
    {
        yield 'both valid' => ['ONCOLOGY', 'INPATIENT', 'ONCOLOGY', 'INPATIENT'];
        yield 'unknown claim type, valid care setting' => ['NOPE', 'OUTPATIENT', null, 'OUTPATIENT'];
        yield 'valid claim type, unknown care setting' => ['COB', 'NOPE', 'COB', null];
        yield 'lower case is unknown' => ['oncology', 'inpatient', null, null];
        yield 'markup is unknown' => ['"><script>', 'INPATIENT', null, 'INPATIENT'];
        yield 'empty claim type, valid care setting' => ['', 'DAY_SURGERY', null, 'DAY_SURGERY'];
        yield 'valid claim type, empty care setting' => ['CDMP', '', 'CDMP', null];
        yield 'both unknown' => ['NOPE', 'NOPE', null, null];
        yield 'both empty' => ['', '', null, null];
        yield 'both absent' => [null, null, null, null];
    }

    #[Test]
    #[DataProvider('postedValueProvider')]
    public function postedValuesAreParsedAgainstTheKnownListsAndBothEmptyDeletesTheRow(?string $claim, ?string $care, ?string $storedClaim, ?string $storedCare): void
    {
        $rig = new PanelRig($this);
        $rig->panels->plant(ControllerRig::PID, ControllerRig::ENCOUNTER, self::CLAIM_B, self::CARE_B);
        $rig->rig->h->http->enqueue($rig->rig->putOk(), FakeHttpClient::json(200, $rig->rig->claim('CLEARED')));
        $fields = $claim === null && $care === null ? [] : self::fields($claim, $care);

        $body = ControllerRig::decode($rig->controller()->handle($rig->check($fields)));

        $this->assertSame('checked', $body['state']);
        if ($storedClaim === null && $storedCare === null) {
            $this->assertSame([], $rig->panels->rows, 'no valid value: the row of the last Check is deleted');
            return;
        }
        $this->assertSame([self::KEY], array_keys($rig->panels->rows));
        $this->assertSame($storedClaim, $rig->panels->rows[self::KEY]['claimType']);
        $this->assertSame($storedCare, $rig->panels->rows[self::KEY]['careSetting']);
    }

    #[Test]
    public function bothEmptyWithNoExistingRowStoresNothing(): void
    {
        $rig = new PanelRig($this);
        $rig->rig->h->http->enqueue($rig->rig->putOk(), FakeHttpClient::json(200, $rig->rig->claim('CLEARED')));

        $rig->controller()->handle($rig->check(self::fields(null, null)));

        $this->assertSame([], $rig->panels->rows);
    }

    #[Test]
    public function postedPidAndEncounterAreIgnoredForTheStoredRow(): void
    {
        $rig = new PanelRig($this);
        $rig->rig->h->http->enqueue($rig->rig->putOk(), FakeHttpClient::json(200, $rig->rig->claim('CLEARED')));

        $rig->controller()->handle($rig->check(self::fields(self::CLAIM_A, self::CARE_A) + ['pid' => '999', 'encounter' => '888', 'omnisyn_pid' => '999']));

        $this->assertSame([self::KEY], array_keys($rig->panels->rows));
        $this->assertSame(ControllerRig::PID, $rig->panels->rows[self::KEY]['pid']);
        $this->assertSame(ControllerRig::ENCOUNTER, $rig->panels->rows[self::KEY]['encounter']);
    }

    #[Test]
    public function aFailedDatabaseWriteDoesNotChangeTheCheckResponseAndIsLoggedOnceWithContext(): void
    {
        $failing = new PanelRig($this);
        $failure = new FakeDbalException('table omnisyn_encounter_panel is missing');
        $failing->panels->failRemember = $failure;
        $failing->rig->h->http->enqueue($failing->rig->putOk(), FakeHttpClient::json(200, $failing->rig->claim('ADVISORY')));
        $healthy = new PanelRig($this);
        $healthy->rig->h->http->enqueue($healthy->rig->putOk(), FakeHttpClient::json(200, $healthy->rig->claim('ADVISORY')));

        $withFailure = $failing->controller()->handle($failing->check(self::fields(self::CLAIM_A, self::CARE_A)));
        $without = $healthy->controller()->handle($healthy->check(self::fields(self::CLAIM_A, self::CARE_A)));

        $this->assertSame($without->getStatusCode(), $withFailure->getStatusCode());
        $this->assertSame($without->getContent(), $withFailure->getContent(), 'the response is identical to the one without a failure');
        $this->assertSame(1, $failing->panels->rememberCalls);
        $this->assertCount(1, $failing->logger->records, 'exactly one log record');
        $record = $failing->logger->records[0];
        $this->assertNotSame('', $record['message']);
        $this->assertStringNotContainsString('omnisyn_encounter_panel', $record['message'], 'the exception text is in the context, not in the message');
        $this->assertSame(ControllerRig::PID, $record['context']['pid'] ?? null);
        $this->assertSame(ControllerRig::ENCOUNTER, $record['context']['encounter'] ?? null);
        $this->assertSame($failure, $record['context']['exception'] ?? null);
        $this->assertStringNotContainsString('omnisyn_encounter_panel', (string) $withFailure->getContent());
        $this->assertSame([], $healthy->logger->records, 'a healthy write logs nothing');
    }

    #[Test]
    public function aTypeErrorFromTheRepositoryIsNotSwallowed(): void
    {
        $rig = new PanelRig($this);
        $rig->panels->failRemember = new \TypeError('defect');
        $rig->rig->h->http->enqueue($rig->rig->putOk(), FakeHttpClient::json(200, $rig->rig->claim('CLEARED')));

        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('defect');
        $rig->controller()->handle($rig->check(self::fields(self::CLAIM_A, self::CARE_A)));
    }

    #[Test]
    public function aLogicErrorFromTheRepositoryIsNotSwallowed(): void
    {
        $rig = new PanelRig($this);
        $rig->panels->failRemember = new \LogicException('coding error');
        $rig->rig->h->http->enqueue($rig->rig->putOk(), FakeHttpClient::json(200, $rig->rig->claim('CLEARED')));

        $this->expectException(\LogicException::class);
        $rig->controller()->handle($rig->check(self::fields(self::CLAIM_A, self::CARE_A)));
    }

    #[Test]
    public function aFailedReadOnInitLeavesAToolbarThatBehavesAsIfNothingWasStored(): void
    {
        $rig = new PanelRig($this);
        $rig->saveLine('100.10')->saveLine('200.20', '2B');
        $rig->panels->plant(ControllerRig::PID, ControllerRig::ENCOUNTER, self::CLAIM_A, self::CARE_A);
        $rig->panels->failFind = new FakeDbalException('table is missing');

        $payload = $rig->init();

        $this->assertSame('init', $payload['state']);
        $html = $payload['html'];
        $this->assertIsString($html);
        $this->assertStringContainsString('value="300.30"', $html);
        $this->assertStringNotContainsString('disabled', $html, 'no stored value: both selects stay editable');
        $this->assertCount(1, $rig->logger->records, 'the failed read is logged once');
        $this->assertSame(ControllerRig::PID, $rig->logger->records[0]['context']['pid'] ?? null);
        $this->assertSame(ControllerRig::ENCOUNTER, $rig->logger->records[0]['context']['encounter'] ?? null);
        $this->assertSame($rig->panels->failFind, $rig->logger->records[0]['context']['exception'] ?? null);
    }
}
