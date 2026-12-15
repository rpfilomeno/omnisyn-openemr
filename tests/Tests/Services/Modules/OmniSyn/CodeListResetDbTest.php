<?php

/**
 * Reset demo against the real database with the code lists (plan criterion 10): the reset re-runs the same seeding
 * step, never deletes or changes a code row, restores what was deleted by hand, and "codes added" counts code rows.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\OmniSyn;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\OmniSyn\Provision\DemoResetStatus;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

#[Group('omnisyn')]
#[Group('omnisyn-db')]
#[Group('omnisyn-acceptance')]
final class CodeListResetDbTest extends DemoResetDbTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // The tests start from "no code lists": setUp saved whatever the database held, tearDown puts it back.
        $this->removeSeededCodeLists();
    }

    /**
     * @return array{codes: list<array<string, mixed>>, prices: list<array<string, mixed>>, icd10: list<array<string, mixed>>, superbill: list<array<string, mixed>>}
     *     every row of the tables a reset must leave alone as far as the code lists go
     */
    private static function codeTables(): array
    {
        return [
            'codes' => self::fetchRows('SELECT * FROM codes ORDER BY id'),
            'prices' => self::fetchRows('SELECT * FROM prices ORDER BY pr_id, pr_level, pr_selector'),
            'icd10' => self::fetchRows('SELECT * FROM icd10_dx_order_code WHERE formatted_dx_code IN (' . implode(', ', array_fill(0, 50, '?')) . ') ORDER BY formatted_dx_code, revision', self::catalogueDiagnosisCodes()),
            'superbill' => self::fetchRows("SELECT * FROM list_options WHERE list_id = 'superbill' ORDER BY option_id"),
        ];
    }

    private static function cpt4(): int
    {
        return self::asInt(QueryUtils::fetchSingleValue("SELECT ct_id FROM code_types WHERE ct_key = 'CPT4'", 'ct_id'));
    }

    #[Test]
    public function aResetOnASeededSiteChangesNoCodeRowAndAddsZero(): void
    {
        $this->provisionDemo();
        $before = self::codeTables();
        $this->assertCount(11 + 2120 + 23, array_filter($before['codes'], fn(array $row): bool => in_array($row['code'], $this->seededCodes(), true)));

        $outcome = $this->resetDemo();

        $this->assertSame(DemoResetStatus::Done, $outcome->status);
        $this->assertSame(0, $this->resultOf($outcome)->codesAdded);
        $this->assertSame($before, self::codeTables(), 'no code, price, diagnosis or category row was added, changed or deleted');
    }

    #[Test]
    public function aResetOnASiteWithOnlyTheBandCodesAddsTheListsAndCountsEveryRow(): void
    {
        $this->provisionDemo();
        // The site has the eleven band codes but not the lists: the state of a site seeded before this change.
        $codes = $this->catalogueCodes();
        $ids = array_map(self::asInt(...), QueryUtils::fetchTableColumn('SELECT id FROM codes WHERE code IN (' . implode(', ', array_fill(0, count($codes), '?')) . ')', 'id', $codes));
        foreach (array_chunk($ids, 500) as $chunk) {
            QueryUtils::sqlStatementThrowException('DELETE FROM prices WHERE pr_id IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')', array_map(strval(...), $chunk));
        }
        QueryUtils::sqlStatementThrowException('DELETE FROM codes WHERE code IN (' . implode(', ', array_fill(0, count($codes), '?')) . ')', $codes);

        $outcome = $this->resetDemo();

        $this->assertSame(2120 + 23, $this->resultOf($outcome)->codesAdded);
        $this->assertSame(2120, self::asInt(QueryUtils::fetchSingleValue('SELECT COUNT(*) AS n FROM codes WHERE code_type = ? AND code IN (' . implode(', ', array_fill(0, 2143, '?')) . ')', 'n', [self::cpt4(), ...$codes])));
        $this->assertSame(41, self::asInt(QueryUtils::fetchSingleValue(
            'SELECT COUNT(*) AS n FROM prices p JOIN codes c ON c.id = p.pr_id WHERE c.code IN (' . implode(', ', array_fill(0, count($codes), '?')) . ')',
            'n',
            $codes
        )), 'the restored fee-bearing codes are priced again');
    }

    #[Test]
    public function aCatalogueCodeDeletedByHandIsRestoredAndCounted(): void
    {
        $this->provisionDemo();
        $cpt4 = self::cpt4();
        QueryUtils::sqlStatementThrowException("DELETE FROM codes WHERE code = 'SA701B' AND code_type = ?", [$cpt4]);
        QueryUtils::sqlStatementThrowException("DELETE FROM codes WHERE code = '3A' AND code_type = ?", [$cpt4]);
        $id = self::asInt(QueryUtils::fetchSingleValue("SELECT id FROM codes WHERE code = 'OSD-2B-POLYP'", 'id'));
        QueryUtils::sqlStatementThrowException('DELETE FROM prices WHERE pr_id = ?', [(string) $id]);
        QueryUtils::sqlStatementThrowException('DELETE FROM codes WHERE id = ?', [$id]);

        $outcome = $this->resetDemo();

        $this->assertSame(3, $this->resultOf($outcome)->codesAdded, 'SA701B, the band code 3A and OSD-2B-POLYP');
        $this->assertCount(1, self::fetchRows("SELECT id FROM codes WHERE code = 'SA701B' AND code_type = ?", [$cpt4]));
        $this->assertCount(1, self::fetchRows("SELECT id FROM codes WHERE code = '3A' AND code_type = ?", [$cpt4]));
        $restored = self::fetchRows("SELECT id, code_text, fee FROM codes WHERE code = 'OSD-2B-POLYP'");
        $this->assertCount(1, $restored);
        $this->assertEquals('6200.00', $restored[0]['fee']);
        $this->assertSame(1, self::asInt(QueryUtils::fetchSingleValue('SELECT COUNT(*) AS n FROM prices WHERE pr_id = ?', 'n', [self::asString($restored[0]['id'])])), 'its price is written again');
        $this->assertSame(0, $this->resultOf($this->resetDemo())->codesAdded, 'and a further reset adds nothing');
    }

    #[Test]
    public function aRowTheAdminEditedIsNotChangedByAReset(): void
    {
        $this->provisionDemo();
        QueryUtils::sqlStatementThrowException("UPDATE codes SET code_text = 'Admin text', fee = 1.23 WHERE code = 'SA701B'");
        QueryUtils::sqlStatementThrowException("UPDATE codes SET code_text = 'Mine' WHERE code = '1B'");
        QueryUtils::sqlStatementThrowException("UPDATE list_options SET title = 'Mine' WHERE list_id = 'superbill' AND option_id = 'omn_tosp'");
        QueryUtils::sqlStatementThrowException("UPDATE icd10_dx_order_code SET short_desc = 'Mine' WHERE formatted_dx_code = 'K80.20'");
        $before = self::codeTables();

        $this->resetDemo();

        $this->assertSame($before, self::codeTables());
        $this->assertSame('Admin text', self::fetchRows("SELECT code_text FROM codes WHERE code = 'SA701B'")[0]['code_text']);
    }

    #[Test]
    public function theCodeStepDoesNotTouchTheTablesTheResetPurges(): void
    {
        $this->provisionDemo();
        $patients = self::demoPidsByPubpid();
        $this->assertNotSame([], $patients);

        $this->resetDemo();

        $this->assertCount(count($patients), self::demoPidsByPubpid(), 'the demo patients are created again');
        $this->assertCount(2154, array_filter(self::codeTables()['codes'], fn(array $row): bool => in_array($row['code'], $this->seededCodes(), true)));
    }
}
