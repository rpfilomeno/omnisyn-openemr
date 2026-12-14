<?php

/**
 * The demo catalogue: sixteen patients, the codes and the residency texts.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Seed;

require_once __DIR__ . '/../Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Provision\DemoPatients;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class DemoCatalogueTest extends TestCase
{
    public function testCatalogueHoldsSixteenPatientsWithUniquePubpids(): void
    {
        $pubpids = DemoPatients::pubpids();

        self::assertCount(16, $pubpids);
        self::assertSame($pubpids, array_values(array_unique($pubpids)));
        foreach ($pubpids as $index => $pubpid) {
            self::assertSame(sprintf('SYN-P%02d', $index + 1), $pubpid);
        }
    }

    public function testEveryPatientResidencyTextResolvesToACode(): void
    {
        $map = DemoPatients::residencyMap();

        foreach (DemoPatients::all() as $patient) {
            self::assertArrayHasKey($patient->residency, $map);
            self::assertSame(DemoPatients::FIRST_NAME, $patient->firstName);
            self::assertSame(DemoPatients::PUBPID_PREFIX . $patient->lastName, $patient->pubpid);
        }
        self::assertSame('EP', $map['Employment Pass']);
        self::assertSame('MDW', $map['Migrant Domestic Worker']);
    }

    public function testCodesIncludeTheNewBands(): void
    {
        self::assertContains('1C', DemoPatients::CODES);
        self::assertContains('7C', DemoPatients::CODES);
        self::assertSame(DemoPatients::CODES, array_values(array_unique(DemoPatients::CODES)));
    }
}
