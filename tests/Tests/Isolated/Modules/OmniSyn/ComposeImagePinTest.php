<?php

/**
 * Plan omnisyn-walkthrough-clean-db, criteria 11 and 24: the module compose file pins the OpenEMR image by digest and every
 * OpenEMR service uses that one anchor, so a later edit of the image reference fails here.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

#[Group('isolated')]
#[Group('omnisyn')]
final class ComposeImagePinTest extends TestCase
{
    private const PINNED = 'openemr/openemr:latest@sha256:fa1d6442fed487c39fcb381246c487df7a49f1a3153f9cb5b1de9db392315615';

    private static function path(): string
    {
        return dirname(__DIR__, 5) . '/interface/modules/custom_modules/oe-module-omnisyn/docker/docker-compose.yml';
    }

    private static function raw(): string
    {
        $text = file_get_contents(self::path());
        self::assertIsString($text);
        return $text;
    }

    /**
     * @return array<string, mixed>
     */
    private static function parsed(): array
    {
        $data = Yaml::parse(self::raw());
        self::assertIsArray($data);
        /** @var array<string, mixed> $data */
        return $data;
    }

    #[Test]
    public function theImageAnchorIsTheExactPinnedReference(): void
    {
        $this->assertSame(self::PINNED, self::parsed()['x-openemr-image'] ?? null);
        $this->assertSame(
            1,
            preg_match('/^x-openemr-image: &openemr-image ' . preg_quote(self::PINNED, '/') . '$/m', self::raw()),
        );
    }

    #[Test]
    public function theImageCommentDoesNotClaimTheProductionPinWhileTheDigestsDiffer(): void
    {
        $production = file_get_contents(dirname(__DIR__, 5) . '/docker/production/docker-compose.yml');
        $this->assertIsString($production);
        $this->assertSame(
            1,
            preg_match('/^\s*image: openemr\/openemr:latest@sha256:([0-9a-f]{64})$/m', $production, $prod),
        );
        $this->assertSame(1, preg_match('/@sha256:([0-9a-f]{64})$/', self::PINNED, $module));
        if ($prod[1] === $module[1]) {
            // same digest: the comment may say the image is the production one
            $this->assertSame($prod[1], $module[1]);
            return;
        }
        $lines = explode("\n", self::raw());
        $anchorAt = null;
        foreach ($lines as $i => $line) {
            if (str_starts_with($line, 'x-openemr-image:')) {
                $anchorAt = $i;
                break;
            }
        }
        $this->assertNotNull($anchorAt);
        $block = [];
        for ($i = $anchorAt - 1; $i >= 0 && str_starts_with($lines[$i], '#'); $i--) {
            array_unshift($block, $lines[$i]);
        }
        $comment = implode("\n", $block);
        $this->assertStringContainsString('docker/production/docker-compose.yml', $comment);
        $this->assertStringNotContainsString('pins', $comment);
        if (str_contains(self::PINNED, 'sha256:fa1d6442')) {
            $this->assertStringContainsString('8.6.0', $comment);
        }
    }

    #[Test]
    public function theReadmeDeployingSectionDoesNotClaimTheProductionPinWhileTheDigestsDiffer(): void
    {
        $production = file_get_contents(dirname(__DIR__, 5) . '/docker/production/docker-compose.yml');
        $this->assertIsString($production);
        $this->assertSame(
            1,
            preg_match('/^\s*image: openemr\/openemr:latest@sha256:([0-9a-f]{64})$/m', $production, $prod),
        );
        $this->assertSame(1, preg_match('/@sha256:([0-9a-f]{64})$/', self::PINNED, $module));
        if ($prod[1] === $module[1]) {
            $this->assertSame($prod[1], $module[1]);
            return;
        }
        $readme = file_get_contents(dirname(self::path(), 2) . '/README.md');
        $this->assertIsString($readme);
        $this->assertSame(1, preg_match('/^## Deploying with Docker$(.*?)(?=^## |\z)/ms', $readme, $section));
        $this->assertStringNotContainsString('lacks only', $section[1]);
        $this->assertSame(0, preg_match('/\bpins\b/i', $section[1]), 'README says the production compose file "pins" the image');
    }

    #[Test]
    public function everyOpenEmrServiceUsesTheAnchor(): void
    {
        $services = self::parsed()['services'] ?? null;
        $this->assertIsArray($services);
        foreach (['openemr', 'omnisyn-provision'] as $name) {
            $this->assertIsArray($services[$name] ?? null, $name);
            $this->assertSame(self::PINNED, $services[$name]['image'] ?? null, $name);
        }
        // the two services reference the anchor itself, not a copy of the digest
        $this->assertSame(2, preg_match_all('/^    image: \*openemr-image$/m', self::raw()));
    }

    #[Test]
    public function noServiceNamesTheOpenEmrImageOutsideTheAnchor(): void
    {
        $services = self::parsed()['services'] ?? null;
        $this->assertIsArray($services);
        foreach ($services as $name => $service) {
            $this->assertIsArray($service);
            $image = $service['image'] ?? '';
            $this->assertIsString($image);
            if (str_starts_with($image, 'openemr/openemr')) {
                $this->assertSame(self::PINNED, $image, (string) $name);
            }
        }
        $this->assertSame(1, substr_count(self::raw(), 'openemr/openemr:latest@sha256:'));
    }
}
