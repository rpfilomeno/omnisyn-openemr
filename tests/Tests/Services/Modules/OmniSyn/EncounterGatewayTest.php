<?php

/**
 * EncounterGateway against real form_encounter rows (synthetic encounters only).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\OmniSyn;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\OmniSyn\Mapping\EncounterGateway;
use OpenEMR\Modules\OmniSyn\Mapping\EncounterHeader;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

#[Group('omnisyn')]
#[Group('omnisyn-db')]
final class EncounterGatewayTest extends OmniSynDbTestCase
{
    /** Marks the fixture encounters (reason), so cleanup removes only those. */
    private const MARKER = 'omnisyn-db-test-encounter';
    private const PID = 9_200_001;
    private const OTHER_PID = 9_200_002;
    private const ENCOUNTER = 9_300_001;
    private const OTHER_ENCOUNTER = 9_300_002;

    private EncounterGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        $this->deleteOwnRows();
        $this->gateway = new EncounterGateway();
    }

    protected function tearDown(): void
    {
        $this->deleteOwnRows();
        parent::tearDown();
    }

    private function deleteOwnRows(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM form_encounter WHERE reason = ?', [self::MARKER]);
    }

    private function insertEncounter(int $pid, int $encounter, string $date, ?int $facilityId): void
    {
        if ($facilityId === null) {
            QueryUtils::sqlInsert(
                'INSERT INTO form_encounter (date, reason, pid, encounter, provider_id) VALUES (?, ?, ?, ?, 1)',
                [$date, self::MARKER, $pid, $encounter]
            );
            return;
        }
        QueryUtils::sqlInsert(
            'INSERT INTO form_encounter (date, reason, pid, encounter, provider_id, facility_id) VALUES (?, ?, ?, ?, 1, ?)',
            [$date, self::MARKER, $pid, $encounter, $facilityId]
        );
    }

    #[Test]
    public function theHeaderCarriesTheServiceDateOnlyAndTheFacilityId(): void
    {
        $this->insertEncounter(self::PID, self::ENCOUNTER, '2027-03-04 10:11:12', 7);

        $header = $this->gateway->header(self::PID, self::ENCOUNTER);

        $this->assertInstanceOf(EncounterHeader::class, $header);
        $this->assertSame('2027-03-04', $header->serviceDate, 'no time of day');
        $this->assertSame(7, $header->facilityId);
    }

    #[Test]
    public function aFacilityThatWasNeverSetReadsAsZero(): void
    {
        $this->insertEncounter(self::PID, self::ENCOUNTER, '2027-03-04 00:00:00', null);

        $header = $this->gateway->header(self::PID, self::ENCOUNTER);

        $this->assertInstanceOf(EncounterHeader::class, $header);
        $this->assertSame(0, $header->facilityId);
    }

    #[Test]
    public function anUnknownEncounterHasNoHeader(): void
    {
        $this->assertNull($this->gateway->header(self::PID, self::ENCOUNTER));
    }

    #[Test]
    public function theEncounterMustBelongToTheGivenPatient(): void
    {
        $this->insertEncounter(self::PID, self::ENCOUNTER, '2027-03-04 10:00:00', 3);

        $this->assertNull($this->gateway->header(self::OTHER_PID, self::ENCOUNTER), 'someone else\'s encounter number');
        $this->assertNull($this->gateway->header(self::PID, self::OTHER_ENCOUNTER), 'another encounter number');
    }

    #[Test]
    public function eachEncounterOfAPatientHasItsOwnHeader(): void
    {
        $this->insertEncounter(self::PID, self::ENCOUNTER, '2027-03-04 10:00:00', 3);
        $this->insertEncounter(self::PID, self::OTHER_ENCOUNTER, '2027-04-05 09:00:00', 4);

        $first = $this->gateway->header(self::PID, self::ENCOUNTER);
        $second = $this->gateway->header(self::PID, self::OTHER_ENCOUNTER);

        $this->assertEquals(new EncounterHeader('2027-03-04', 3), $first);
        $this->assertEquals(new EncounterHeader('2027-04-05', 4), $second);
    }
}
