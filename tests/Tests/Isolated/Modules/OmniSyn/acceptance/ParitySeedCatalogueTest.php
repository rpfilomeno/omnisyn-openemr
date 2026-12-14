<?php

/**
 * Plan omnisyn-preseed-clerk-parity, criteria 1 to 5, 7 and 9: the demo catalogue matches the reference demo database
 * (ages, residency, codes), and the seeder creates it, maps it and reports what it skipped.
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
use OpenEMR\Modules\OmniSyn\Mapping\PatientAttributeMapper;
use OpenEMR\Modules\OmniSyn\Patient\AgeCalculator;
use OpenEMR\Modules\OmniSyn\Patient\PatientFacts;
use OpenEMR\Modules\OmniSyn\Provision\DemoPatient;
use OpenEMR\Modules\OmniSyn\Provision\DemoPatients;
use OpenEMR\Modules\OmniSyn\Provision\DemoSeeder;
use OpenEMR\Modules\OmniSyn\Provision\Outcome;
use OpenEMR\Modules\OmniSyn\Provision\Step;
use OpenEMR\Modules\OmniSyn\Settings\SettingsRepository;
use OpenEMR\Modules\OmniSyn\Settings\SettingsRules;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeClock;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ParityReference;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\ProvisionRig;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\RecordingDemoStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
#[Group('omnisyn-acceptance')]
final class ParitySeedCatalogueTest extends TestCase
{
    private const FIELD = 'residency';

    private ProvisionRig $rig;
    private RecordingDemoStore $store;

    protected function setUp(): void
    {
        $this->rig = new ProvisionRig($this, ['SEED_DEMO' => '1']);
        $this->rig->preloadSalt();
        $this->store = new RecordingDemoStore();
    }

    private function seeder(?FakeClock $clock = null): DemoSeeder
    {
        return new DemoSeeder($this->store, $this->store, $this->rig->repository, new SettingsRules(), $clock ?? $this->rig->clock);
    }

    /**
     * @return array<string, string>
     */
    private function residencyMap(): array
    {
        return $this->rig->repository->load()->residencyMap;
    }

    /**
     * The code a stored residency text resolves to, with the same exact-then-case-insensitive lookup the mapper uses.
     *
     * @param array<string, string> $map
     */
    private static function resolve(array $map, string $text): ?string
    {
        if (isset($map[$text])) {
            return $map[$text];
        }
        foreach ($map as $key => $code) {
            if (strcasecmp((string) $key, $text) === 0) {
                return $code;
            }
        }
        return null;
    }

    // ---- 1 ---------------------------------------------------------------------------------------------------

    #[Test]
    public function theCatalogueHasTheSixteenReferencePatientsWithTheReferenceAgeAndResidency(): void
    {
        $reference = ParityReference::patients();
        $this->assertCount(16, $reference, 'the fixture itself lists sixteen patients');
        $patients = DemoPatients::all();
        $this->assertCount(16, $patients);

        $expectedPubpids = array_map(static fn(int $n): string => sprintf('SYN-P%02d', $n), range(1, 16));
        $this->assertSame($expectedPubpids, array_map(static fn(DemoPatient $p): string => $p->pubpid, $patients), 'SYN-P01 to SYN-P16 once each, in order');
        $this->assertSame($expectedPubpids, array_keys($reference));

        $this->seeder()->seed(self::FIELD);
        $map = $this->residencyMap();
        foreach ($patients as $patient) {
            $row = $reference[$patient->pubpid];
            $this->assertSame('Synthetic', $patient->firstName, $patient->pubpid);
            $this->assertSame(substr($patient->pubpid, 4), $patient->lastName, $patient->pubpid);
            $this->assertSame($row['age'], $patient->age, $patient->pubpid . ' age');
            $this->assertSame($row['residency'], self::resolve($map, $patient->residency), $patient->pubpid . ' residency code via the stored residency map');
        }
    }

    // ---- 2 ---------------------------------------------------------------------------------------------------

    #[Test]
    public function theCodeCatalogueIsTheUnionOfTheFixtureCodesAndTheUnpricedCode(): void
    {
        $expected = ParityReference::codes();
        $this->assertContains('1C', $expected, 'S29 uses 1C');
        $this->assertContains('7C', $expected, 'the UNPRICED preset uses 7C');
        $actual = DemoPatients::CODES;
        sort($actual);
        $this->assertSame($expected, $actual);
        $this->assertCount(count(DemoPatients::CODES), array_unique(DemoPatients::CODES), 'no duplicate code');
    }

    // ---- 3 ---------------------------------------------------------------------------------------------------

    /**
     * @return iterable<string, array{int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function clocksProvider(): iterable
    {
        yield 'default clock' => [1_800_000_000];
        yield 'leap day' => [(new \DateTimeImmutable('2028-02-29 12:00:00 UTC'))->getTimestamp()];
        yield 'day after february' => [(new \DateTimeImmutable('2027-03-01 12:00:00 UTC'))->getTimestamp()];
        yield 'new year' => [(new \DateTimeImmutable('2027-01-01 00:30:00 UTC'))->getTimestamp()];
    }

    #[Test]
    #[DataProvider('clocksProvider')]
    public function anEmptySiteGetsSixteenPatientsWithTheRightAgeTheirTokensAndEveryCode(int $timestamp): void
    {
        $clock = new FakeClock($timestamp);
        $report = $this->seeder($clock)->seed(self::FIELD);

        $this->assertCount(16, $this->store->created);
        $age = new AgeCalculator($clock);
        foreach (DemoPatients::all() as $patient) {
            $row = $this->store->created[$patient->pubpid] ?? null;
            $this->assertNotNull($row, $patient->pubpid);
            $this->assertSame($patient->age, $age->years($row['dob']), $patient->pubpid . ' age at the clock date');
            $this->assertSame($patient->residency, $row['residency'], $patient->pubpid);
            $this->assertSame(self::FIELD, $row['column']);
            $this->assertSame(Outcome::Applied, $report->outcome(Step::Demo, 'patient.' . $patient->pubpid));
        }

        $overrides = $this->rig->repository->load()->patientTokenOverrides;
        $this->assertCount(16, $overrides);
        foreach ($this->store->pids as $pubpid => $pid) {
            $this->assertSame($pubpid, $overrides[$pid] ?? null, 'override for ' . $pubpid);
        }

        $codes = $this->store->insertedCodes;
        sort($codes);
        $expected = DemoPatients::CODES;
        sort($expected);
        $this->assertSame($expected, $codes);
        $this->assertSame(Outcome::Applied, $report->outcome(Step::Demo, 'codes'));
    }

    #[Test]
    public function aSecondRunChangesNothingAndReportsAlreadyPresentForEveryItem(): void
    {
        $clock = new FakeClock(1_800_000_000);
        $this->seeder($clock)->seed(self::FIELD);
        $created = $this->store->created;
        $inserted = $this->store->insertedCodes;
        $writes = count($this->rig->store->calls);
        $rows = $this->rig->store->rows;

        $report = $this->seeder($clock)->seed(self::FIELD);

        $this->assertSame($created, $this->store->created, 'no patient created again');
        $this->assertSame($inserted, $this->store->insertedCodes, 'no code inserted again');
        $this->assertCount($writes, $this->rig->store->calls, 'no settings write on the second run');
        $this->assertSame($rows, $this->rig->store->rows);
        $this->assertGreaterThanOrEqual(16 + 3, count($report->entries()));
        foreach ($report->entries() as $entry) {
            $this->assertSame(Outcome::AlreadyPresent, $entry->outcome, $entry->label());
        }
        $this->assertSame([], $report->labels(Outcome::Skipped));
        $this->assertSame([], $report->labels(Outcome::Failed));
    }

    // ---- 4 ---------------------------------------------------------------------------------------------------

    #[Test]
    public function everyCatalogueResidencyTextResolvesAndAnAdminEntryIsLeftAlone(): void
    {
        $reference = ParityReference::patients();
        // The admin already maps the P08 text, wrongly on purpose; the seeder must keep it.
        $p08 = null;
        foreach (DemoPatients::all() as $patient) {
            if ($patient->pubpid === 'SYN-P08') {
                $p08 = $patient->residency;
            }
        }
        $this->assertNotNull($p08);
        $this->rig->seed(SettingsRepository::KEY_RESIDENCY_MAP, (string) json_encode([$p08 => 'SC', 'Foreigner' => 'EP']));

        $report = $this->seeder()->seed(self::FIELD);

        $map = $this->residencyMap();
        $this->assertSame('SC', $map[$p08], 'the admin entry is not replaced');
        $this->assertSame('EP', $map['Foreigner'], 'other admin entries stay');
        $this->assertSame(Outcome::Applied, $report->outcome(Step::Demo, 'residency_map'));
        foreach (DemoPatients::all() as $patient) {
            if ($patient->pubpid === 'SYN-P08') {
                continue;
            }
            $this->assertSame($reference[$patient->pubpid]['residency'], self::resolve($map, $patient->residency), $patient->pubpid);
        }
        $codes = array_values(array_unique(array_map(static fn(array $r): string => $r['residency'], array_values($reference))));
        sort($codes);
        $this->assertSame(['EP', 'MDW', 'PR', 'SC'], $codes, 'the reference uses all four residency codes');
    }

    #[Test]
    public function aCompleteResidencyMapIsNotWrittenAgain(): void
    {
        $this->seeder()->seed(self::FIELD);
        $mapWrites = static fn(array $calls): int => count(array_filter($calls, static fn(mixed $c): bool => is_array($c) && $c['key'] === SettingsRepository::KEY_RESIDENCY_MAP));
        $before = $mapWrites($this->rig->store->calls);
        $this->assertGreaterThan(0, $before, 'the first run wrote the map');

        $report = $this->seeder()->seed(self::FIELD);

        $this->assertSame($before, $mapWrites($this->rig->store->calls));
        $this->assertSame(Outcome::AlreadyPresent, $report->outcome(Step::Demo, 'residency_map'));
    }

    // ---- 5 ---------------------------------------------------------------------------------------------------

    #[Test]
    public function everySeededPatientMapsToAnAgeAndResidencyBodyWithTheCatalogueValues(): void
    {
        $reference = ParityReference::patients();
        $clock = new FakeClock((new \DateTimeImmutable('2026-12-12 12:00:00 UTC'))->getTimestamp());
        $this->seeder($clock)->seed(self::FIELD);
        $mapper = new PatientAttributeMapper(new AgeCalculator($clock), new BodyAllowList(), self::FIELD, $this->residencyMap());

        $this->assertCount(16, $this->store->created);
        foreach ($this->store->created as $pubpid => $row) {
            $result = $mapper->map(new PatientFacts($row['dob'], $row['residency']));
            $this->assertNull($result->issue, $pubpid . ' has no setup issue');
            $this->assertSame(
                ['age' => $reference[$pubpid]['age'], 'residency' => $reference[$pubpid]['residency']],
                $result->body,
                $pubpid . ' patient PUT body'
            );
        }
    }

    // ---- 7 ---------------------------------------------------------------------------------------------------

    #[Test]
    public function aPidThatAlreadyHoldsAnOverrideIsReportedSkippedAndKeepsItsToken(): void
    {
        $this->store->pids['SYN-P01'] = 50;
        $this->rig->seed(SettingsRepository::KEY_TOKEN_OVERRIDES, (string) json_encode([50 => 'OEMR-CUSTOM']));

        $report = $this->seeder()->seed(self::FIELD);

        $this->assertSame(Outcome::Skipped, $report->outcome(Step::Demo, 'token_override.SYN-P01'));
        $overrides = $this->rig->repository->load()->patientTokenOverrides;
        $this->assertSame('OEMR-CUSTOM', $overrides[50] ?? null);
        $this->assertCount(16, $overrides, 'the other fifteen got their tokens, plus the custom one');
        $skipped = array_values(array_filter($report->labels(Outcome::Skipped), static fn(string $label): bool => str_contains($label, 'token_override.')));
        $this->assertCount(1, $skipped, 'only the one token that was not added is reported: ' . implode(',', $skipped));
    }

    #[Test]
    public function aTokenAlreadyUsedByAnotherPidIsReportedSkippedAndNoOverrideIsAdded(): void
    {
        $this->rig->seed(SettingsRepository::KEY_TOKEN_OVERRIDES, (string) json_encode([999 => 'SYN-P02']));

        $report = $this->seeder()->seed(self::FIELD);

        $this->assertSame(Outcome::Skipped, $report->outcome(Step::Demo, 'token_override.SYN-P02'));
        $overrides = $this->rig->repository->load()->patientTokenOverrides;
        $this->assertSame('SYN-P02', $overrides[999] ?? null);
        $newPid = $this->store->pids['SYN-P02'];
        $this->assertArrayNotHasKey($newPid, $overrides, 'no second override for the token');
        $this->assertCount(16, $overrides);
    }

    // ---- 9 ---------------------------------------------------------------------------------------------------

    #[Test]
    public function noSecondListOfDemoPubpidsExistsOutsideTheCatalogue(): void
    {
        $src = dirname(__DIR__, 6) . '/interface/modules/custom_modules/oe-module-omnisyn/src';
        $this->assertDirectoryExists($src);
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php' || $file->getFilename() === 'DemoPatients.php') {
                continue;
            }
            $text = (string) file_get_contents($file->getPathname());
            if (preg_match('/SYN-P\d/', $text) === 1 || preg_match('/[\'"]P\d{2}[\'"]/', $text) === 1) {
                $found[] = $file->getPathname();
            }
        }
        $this->assertSame([], $found, 'a pubpid or suffix list outside DemoPatients.php');
    }
}
