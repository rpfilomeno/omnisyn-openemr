<?php

/**
 * GrossRequirement: which mapped bodies need a gross amount.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Mapping\GrossRequirement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class GrossRequirementTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>, bool}>
     */
    public static function bodies(): iterable
    {
        yield 'blank claim type is not exempt' => [[], true];
        yield 'acute gp' => [['claim_type' => 'ACUTE_GP'], true];
        yield 'oncology is exempt' => [['claim_type' => 'ONCOLOGY'], false];
        yield 'scheme CDL is exempt' => [['scheme' => 'CDL'], false];
        yield 'oncology with workplace accident' => [['claim_type' => 'ONCOLOGY', 'accident_flag' => 'WORKPLACE'], true];
        yield 'oncology with non workplace accident' => [['claim_type' => 'ONCOLOGY', 'accident_flag' => 'NON_WORKPLACE'], false];
        yield 'CDL with chronicity of another scheme is exempt' => [['scheme' => 'CDL', 'cdmp_chronicity' => 'SINGLE'], false];
        yield 'oncology with CDMP and chronicity' => [['claim_type' => 'ONCOLOGY', 'scheme' => 'CDMP', 'cdmp_chronicity' => 'COMPLEX'], true];
        yield 'oncology with CDMP and no chronicity' => [['claim_type' => 'ONCOLOGY', 'scheme' => 'CDMP'], false];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[Test]
    #[DataProvider('bodies')]
    public function requiredOnlyWhereTheEnginePricesFromAGross(array $body, bool $required): void
    {
        self::assertSame($required, (new GrossRequirement())->isRequired($body));
    }

    #[Test]
    public function zeroIsAGrossAndNeverMissing(): void
    {
        $rule = new GrossRequirement();
        self::assertFalse($rule->isMissing(['claim_type' => 'ACUTE_GP', 'gross_sgd' => 0]));
        self::assertFalse($rule->isMissing(['claim_type' => 'ACUTE_GP', 'gross_sgd' => 0.0]));
        self::assertTrue($rule->isMissing(['claim_type' => 'ACUTE_GP']));
        self::assertFalse($rule->isMissing(['claim_type' => 'ONCOLOGY']));
    }
}
