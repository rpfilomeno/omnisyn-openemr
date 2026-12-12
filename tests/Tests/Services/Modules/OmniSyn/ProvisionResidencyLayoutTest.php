<?php

/**
 * Provisioning step 3 against the real database: the residency column on patient_data and its demographics
 * layout row, created once, never edited, and read back through PatientFactsReader.
 *
 * Covers plan acceptance criteria 16 to 19.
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
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

#[Group('omnisyn')]
#[Group('omnisyn-db')]
#[Group('omnisyn-acceptance')]
final class ProvisionResidencyLayoutTest extends ProvisionDbTestCase
{
    private const PID = 9_400_021;

    /**
     * @return array<string, mixed>
     */
    private function columnDefinition(): array
    {
        $rows = self::fetchRows("SHOW COLUMNS FROM patient_data LIKE '" . self::FIELD . "'");
        $this->assertCount(1, $rows, 'the column exists');
        return $rows[0];
    }

    private function runWithEnv(): void
    {
        $this->setEnv(self::trio());
        QueryUtils::clearSchemaCache();
        self::provisioner()->run();
    }

    #[Test]
    public function aStockDatabaseGainsTheColumnAndExactlyOneDemographicsLayoutRow(): void
    {
        $this->stockLayout();
        $languageGroup = QueryUtils::fetchSingleValue("SELECT group_id FROM layout_options WHERE form_id = 'DEM' AND field_id = 'language'", 'group_id');
        $this->assertIsString($languageGroup, 'precondition: the stock DEM language field exists');
        $this->assertFalse($this->columnExists());

        $this->runWithEnv();

        $this->assertStringStartsWith('text', strtolower(self::asString($this->columnDefinition()['Type'])), 'added as TEXT, as the layout editor does');
        $rows = self::layoutRows();
        $this->assertCount(1, $rows, 'exactly one DEM citizenship layout row');
        $row = $rows[0];
        $this->assertSame(2, self::asInt($row['data_type']), 'text field');
        $this->assertSame($languageGroup, self::asString($row['group_id']), 'same group as the core language field');
        $this->assertSame('Citizenship', $row['title']);
        $this->assertSame(1, self::asInt($row['uor']));
        $this->assertSame('F', $row['source']);
        $others = QueryUtils::fetchTableColumn(
            "SELECT seq FROM layout_options WHERE form_id = 'DEM' AND group_id = ? AND field_id <> ?",
            'seq',
            [$languageGroup, self::FIELD]
        );
        $this->assertNotSame([], $others);
        $this->assertGreaterThan(max(array_map(self::asInt(...), $others)), self::asInt($row['seq']), 'seq above every other field of the group');
    }

    #[Test]
    public function aSecondRunLeavesBothTablesUnchanged(): void
    {
        $this->stockLayout();
        $this->runWithEnv();
        $layout = self::dump(['layout_options']);
        $definition = $this->columnDefinition();
        $columns = self::fetchRows('SHOW COLUMNS FROM patient_data');

        $this->runWithEnv();

        $this->assertSame($layout, self::dump(['layout_options']));
        $this->assertSame($definition, $this->columnDefinition());
        $this->assertSame($columns, self::fetchRows('SHOW COLUMNS FROM patient_data'));
        $this->assertCount(1, self::layoutRows(), 'still one layout row');
    }

    #[Test]
    public function aPresentColumnWithoutALayoutRowOnlyGetsTheRow(): void
    {
        $this->stockLayout();
        $this->addColumn();
        $columns = self::fetchRows('SHOW COLUMNS FROM patient_data');

        $this->runWithEnv();

        $this->assertSame($columns, self::fetchRows('SHOW COLUMNS FROM patient_data'), 'the column is untouched');
        $this->assertCount(1, self::layoutRows(), 'the row was added');
    }

    #[Test]
    public function aPresentLayoutRowWithoutTheColumnOnlyGetsTheColumn(): void
    {
        $this->stockLayout();
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO layout_options (form_id, field_id, group_id, title, seq, data_type, uor, fld_length, max_length, source) VALUES ('DEM', ?, '2', 'Admin Title', 9999, 1, 2, 20, 63, 'F')",
            [self::FIELD]
        );
        $before = self::layoutRows();
        $this->assertCount(1, $before);

        $this->runWithEnv();

        $this->assertTrue($this->columnExists(), 'the column was added');
        $this->assertSame($before, self::layoutRows(), 'the existing layout row is not edited');
    }

    #[Test]
    public function aStoredFieldIdThatDiffersFromTheEnvironmentOneChangesNothingInStepThree(): void
    {
        $this->stockLayout();
        $this->setEnv(self::trio(['RESIDENCY_FIELD' => self::FIELD]));
        QueryUtils::sqlStatementThrowException('DELETE FROM omnisyn_settings');
        self::writeSetting('residency_field_id', 'nationality');
        $layoutBefore = self::dump(['layout_options']);
        $columnsBefore = self::fetchRows('SHOW COLUMNS FROM patient_data');
        QueryUtils::clearSchemaCache();

        self::provisioner()->run();

        $this->assertSame('nationality', self::setting('residency_field_id'), 'the stored value is kept');
        $this->assertFalse($this->columnExists(), 'no citizenship column');
        $this->assertSame([], self::layoutRows(), 'no citizenship layout row');
        $this->assertSame($layoutBefore, self::dump(['layout_options']), 'layout_options unchanged');
        $this->assertSame($columnsBefore, self::fetchRows('SHOW COLUMNS FROM patient_data'), 'patient_data unchanged');
    }

    #[Test]
    public function theFactsReaderReturnsTheValueStoredInTheProvisionedColumn(): void
    {
        $this->stockLayout();
        $this->runWithEnv();
        QueryUtils::clearSchemaCache();
        $uuid = (new UuidRegistry(['table_name' => 'patient_data']))->createUuid();
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO patient_data (pid, uuid, pubpid, fname, lname, DOB, sex, `' . self::FIELD . '`) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [self::PID, $uuid, 'omnisyn-db-layout-test', 'Synthetic', 'Fixture', '1980-05-06', 'Female', 'Permanent Resident']
        );

        $facts = (new PatientFactsReader())->read(self::PID, self::FIELD);

        $this->assertEquals(new PatientFacts('1980-05-06', 'Permanent Resident'), $facts);
    }
}
