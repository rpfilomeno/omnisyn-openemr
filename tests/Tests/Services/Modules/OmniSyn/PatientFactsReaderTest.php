<?php

/**
 * PatientFactsReader against a real patient_data row (a synthetic patient, deleted afterwards).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\OmniSyn;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Modules\OmniSyn\Patient\PatientFacts;
use OpenEMR\Modules\OmniSyn\Patient\PatientFactsReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

#[Group('omnisyn')]
#[Group('omnisyn-db')]
final class PatientFactsReaderTest extends OmniSynDbTestCase
{
    /** Marks the fixture patient (pubpid), so cleanup removes only that row. */
    private const PUBPID = 'omnisyn-db-test-patient';
    private const PID = 9_400_001;

    private PatientFactsReader $reader;

    protected function setUp(): void
    {
        parent::setUp();
        $this->deleteOwnRows();
        $this->reader = new PatientFactsReader();
    }

    protected function tearDown(): void
    {
        $this->deleteOwnRows();
        parent::tearDown();
    }

    private function deleteOwnRows(): void
    {
        $uuids = QueryUtils::fetchTableColumn('SELECT uuid FROM patient_data WHERE pubpid = ?', 'uuid', [self::PUBPID]);
        foreach ($uuids as $uuid) {
            QueryUtils::sqlStatementThrowException(
                "DELETE FROM uuid_registry WHERE table_name = 'patient_data' AND uuid = ?",
                [$uuid]
            );
        }
        QueryUtils::sqlStatementThrowException('DELETE FROM patient_data WHERE pubpid = ?', [self::PUBPID]);
    }

    private function insertPatient(?string $dob, string $religion): void
    {
        $uuid = (new UuidRegistry(['table_name' => 'patient_data']))->createUuid();
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO patient_data (pid, uuid, pubpid, fname, lname, DOB, sex, religion) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [self::PID, $uuid, self::PUBPID, 'Omnisyn', 'Fixture', $dob, 'Female', $religion]
        );
    }

    #[Test]
    public function theDateOfBirthIsReadAsStoredAndResidencyIsNullWithoutAField(): void
    {
        $this->insertPatient('1971-02-03', 'Elsewhere');

        $facts = $this->reader->read(self::PID, null);

        $this->assertEquals(new PatientFacts('1971-02-03', null), $facts);
    }

    #[Test]
    public function theChosenColumnIsReadAsTheResidencyValue(): void
    {
        $this->insertPatient('1971-02-03', 'Citizen');

        $facts = $this->reader->read(self::PID, 'religion');

        $this->assertEquals(new PatientFacts('1971-02-03', 'Citizen'), $facts);
    }

    #[Test]
    public function aMissingDateOfBirthReadsAsNull(): void
    {
        $this->insertPatient(null, 'Citizen');

        $facts = $this->reader->read(self::PID, 'religion');

        $this->assertInstanceOf(PatientFacts::class, $facts);
        $this->assertNull($facts->dateOfBirth);
        $this->assertSame('Citizen', $facts->residencyValue);
    }

    #[Test]
    public function anUnknownPatientReadsAsNull(): void
    {
        $this->assertNull($this->reader->read(self::PID, 'religion'));
        $this->assertNull($this->reader->read(self::PID, null));
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function unusableFieldIdsProvider(): iterable
    {
        yield 'not a column' => ['no_such_column'];
        yield 'empty' => [''];
        yield 'with a space' => ['religion '];
        yield 'with a comma' => ['religion,fname'];
        yield 'injection' => ['religion FROM patient_data; DROP TABLE omnisyn_patient_sync; --'];
        yield 'subquery' => ['(SELECT 1)'];
        yield 'trailing newline' => ["religion\n"];
        yield 'quoted' => ['`religion`'];
        yield 'another table\'s column' => ['users.username'];
    }

    #[Test]
    #[DataProvider('unusableFieldIdsProvider')]
    public function aFieldThatIsNotARealPatientColumnIsNeverSelected(string $fieldId): void
    {
        $this->insertPatient('1971-02-03', 'Secret');

        $facts = $this->reader->read(self::PID, $fieldId);

        $this->assertEquals(new PatientFacts('1971-02-03', null), $facts);
        $this->assertTrue(QueryUtils::existsTable('omnisyn_patient_sync'), 'nothing in the field id was executed');
    }
}
