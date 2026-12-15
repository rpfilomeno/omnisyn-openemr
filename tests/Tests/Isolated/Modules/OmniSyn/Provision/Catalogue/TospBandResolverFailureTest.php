<?php

/**
 * The band resolver never breaks a check: when it cannot read what it needs it logs the cause and knows no band, so
 * the mapper sends the codes unchanged.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Provision\Catalogue;

require_once dirname(__DIR__, 2) . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Mapping\QueryUtilsTospBandResolver;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\SpyLogger;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('omnisyn')]
final class TospBandResolverFailureTest extends TestCase
{
    #[Test]
    public function anUnreadableManifestIsLoggedAndNoBandIsKnown(): void
    {
        $logger = new SpyLogger();
        $resolver = new QueryUtilsTospBandResolver($logger, sys_get_temp_dir() . '/omnisyn-no-such-manifest.json');

        $bands = $resolver->bands(['SA701B', 'OSD-2B-POLYP'], ['CPT4']);

        $this->assertSame([], $bands);
        $this->assertCount(1, $logger->records);
        $this->assertSame('error', $logger->records[0]['level']);
        $this->assertArrayHasKey('exception', $logger->records[0]['context']);
    }

    #[Test]
    public function noCodesOrNoTypesNeedNoReadAndLogNothing(): void
    {
        $logger = new SpyLogger();
        $resolver = new QueryUtilsTospBandResolver($logger, sys_get_temp_dir() . '/omnisyn-no-such-manifest.json');

        $this->assertSame([], $resolver->bands([], ['CPT4']));
        $this->assertSame([], $resolver->bands(['SA701B'], []));
        $this->assertSame([], $logger->records);
    }
}
