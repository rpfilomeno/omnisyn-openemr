<?php

/**
 * Settings page: the stale outbox line renders only when events have waited more than 24 hours.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Web\SettingsController;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\FakeAccessGate;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\InMemoryOutboxRepository;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\InMemorySettingsRepository;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\StubTwig;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

#[Group('isolated')]
#[Group('omnisyn')]
final class SettingsStaleIndicatorTest extends TestCase
{
    private function html(int $stale): string
    {
        $outbox = new InMemoryOutboxRepository();
        $outbox->staleOverDay = $stale;
        $controller = new SettingsController(
            new FakeAccessGate(),
            new InMemorySettingsRepository(),
            $outbox,
            StubTwig::create(),
            static fn (): array => ['Clerks'],
            'asset-v1',
        );
        return (string) $controller->handle(Request::create('/settings.php', 'GET'))->getContent();
    }

    #[Test]
    public function noStaleEventsMeansNoStaleLine(): void
    {
        $html = $this->html(0);

        $this->assertStringContainsString('Events waiting to be recorded: 0', $html);
        $this->assertStringNotContainsString('Waiting more than 24 hours', $html);
    }

    #[Test]
    public function staleEventsAreCountedOnTheirOwnLine(): void
    {
        $html = $this->html(3);

        $this->assertStringContainsString('Waiting more than 24 hours: 3', $html);
    }

    #[Test]
    public function aSingleStaleEventStillShowsTheLine(): void
    {
        $this->assertStringContainsString('Waiting more than 24 hours: 1', $this->html(1));
    }
}
