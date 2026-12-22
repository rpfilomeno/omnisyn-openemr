<?php

/**
 * Plan omnisyn-asset-cache-bust, criteria 1 to 8: the content hash that goes into an asset URL.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn;

require_once __DIR__ . '/Support/autoload.php';

use OpenEMR\Modules\OmniSyn\Assets\AssetVersioner;
use OpenEMR\Tests\Isolated\Modules\OmniSyn\Support\SpyLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[Group('isolated')]
#[Group('omnisyn')]
final class AssetVersionerTest extends TestCase
{
    private const URL = '/openemr/interface/modules/custom_modules/oe-module-omnisyn/public/js/x.js';

    private string $scratch = '';

    protected function setUp(): void
    {
        $this->scratch = dirname(__DIR__, 5) . '/tmp/tester/versioner-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        if ($this->scratch === '' || !is_dir($this->scratch)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->scratch, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            if (!$item instanceof \SplFileInfo) {
                continue;
            }
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->scratch);
    }

    private static function prefix(string $content): string
    {
        return substr(hash('sha256', $content), 0, 12);
    }

    /**
     * @param array<string, ?string> $files relative path => content (null: unreadable)
     */
    private function versioner(array $files, ?SpyLogger $logger = null, int &$reads = 0): AssetVersioner
    {
        $reads = 0;
        $counter = &$reads;
        return new AssetVersioner(
            '/nonexistent/public',
            $logger ?? new SpyLogger(),
            static function (string $path) use ($files, &$counter): ?string {
                $counter++;
                // The plan does not say whether the reader gets the relative or the absolute path: accept both.
                foreach ($files as $relative => $content) {
                    if ($path === $relative || str_ends_with($path, '/' . $relative)) {
                        return $content;
                    }
                }
                return null;
            },
        );
    }

    #[Test]
    public function theUrlGetsTheFirstTwelveHexCharactersOfTheSha256(): void
    {
        $url = $this->versioner(['js/x.js' => 'A'])->versionedUrl(self::URL, 'js/x.js');
        $this->assertSame(self::URL . '?h=' . self::prefix('A'), $url);
        $this->assertMatchesRegularExpression('/\?h=[0-9a-f]{12}$/', $url);
    }

    #[Test]
    public function theHashForIsTheSamePrefix(): void
    {
        $this->assertSame(self::prefix('A'), $this->versioner(['js/x.js' => 'A'])->hashFor('js/x.js'));
    }

    #[Test]
    public function sameContentOnTwoInstancesGivesTheSameUrl(): void
    {
        $one = $this->versioner(['js/x.js' => 'same'])->versionedUrl(self::URL, 'js/x.js');
        $two = $this->versioner(['js/x.js' => 'same'])->versionedUrl(self::URL, 'js/x.js');
        $this->assertSame($one, $two);
    }

    #[Test]
    public function differentContentGivesDifferentHashes(): void
    {
        $a = $this->versioner(['js/x.js' => 'A'])->versionedUrl(self::URL, 'js/x.js');
        $b = $this->versioner(['js/x.js' => 'B'])->versionedUrl(self::URL, 'js/x.js');
        $this->assertNotSame($a, $b);
        $this->assertSame(self::URL . '?h=' . self::prefix('B'), $b);
    }

    #[Test]
    public function aFileIsReadOnceAndAskedForByItsRelativePath(): void
    {
        $paths = [];
        $reads = 0;
        $versioner = new AssetVersioner('/nonexistent/public', new SpyLogger(), static function (string $path) use (&$paths, &$reads): string {
            $reads++;
            $paths[] = $path;
            return 'A';
        });
        $first = $versioner->versionedUrl(self::URL, 'js/x.js');
        $second = $versioner->versionedUrl(self::URL, 'js/x.js');
        $versioner->hashFor('js/x.js');
        $this->assertSame($first, $second);
        $this->assertSame(1, $reads);
        $this->assertCount(1, $paths);
        $this->assertStringEndsWith('js/x.js', $paths[0]);
    }

    #[Test]
    public function aFailedReadIsAlsoReadOnceAndLoggedOnce(): void
    {
        $logger = new SpyLogger();
        $reads = 0;
        $versioner = $this->versioner([], $logger, $reads);
        $versioner->versionedUrl(self::URL, 'js/x.js');
        $versioner->versionedUrl(self::URL, 'js/x.js');
        $this->assertSame(1, $reads);
        $this->assertCount(1, $logger->records);
    }

    #[Test]
    public function anUnreadableFileFallsBackWithoutThrowingAndLogsOneWarning(): void
    {
        $logger = new SpyLogger();
        $versioner = $this->versioner([], $logger);
        $this->assertSame(self::URL, $versioner->versionedUrl(self::URL, 'js/x.js'));
        $this->assertSame(self::URL . '?v=83', $versioner->versionedUrl(self::URL, 'js/x.js', '83'));
        $this->assertNull($versioner->hashFor('js/x.js'));
        $this->assertCount(1, $logger->records);
        $record = $logger->records[0];
        $this->assertSame('warning', $record['level']);
        $this->assertSame('js/x.js', $record['context']['file'] ?? null);
        $this->assertStringNotContainsString('js/x.js', $record['message']);
        $this->assertStringNotContainsString('/nonexistent', $record['message']);
        $this->assertStringNotContainsString('Exception', $record['message']);
    }

    #[Test]
    public function logsPerPathNotPerInstance(): void
    {
        $logger = new SpyLogger();
        $versioner = $this->versioner([], $logger);
        $versioner->hashFor('js/a.js');
        $versioner->hashFor('js/b.js');
        $this->assertCount(2, $logger->records);
        $this->assertSame('js/a.js', $logger->records[0]['context']['file'] ?? null);
        $this->assertSame('js/b.js', $logger->records[1]['context']['file'] ?? null);
    }

    #[Test]
    public function emptyContentIsHashedNotTreatedAsMissing(): void
    {
        $logger = new SpyLogger();
        $versioner = $this->versioner(['js/x.js' => ''], $logger);
        $this->assertSame(self::URL . '?h=' . self::prefix(''), $versioner->versionedUrl(self::URL, 'js/x.js'));
        $this->assertSame('e3b0c44298fc', self::prefix(''));
        $this->assertSame([], $logger->records);
    }

    /**
     * Runs the callback and fails the test if PHP raised any warning, notice or deprecation.
     */
    private function assertNoPhpDiagnostics(\Closure $run): void
    {
        $seen = [];
        set_error_handler(static function (int $no, string $message) use (&$seen): bool {
            $seen[] = $no . ': ' . $message;
            return true;
        });
        try {
            $run();
        } finally {
            restore_error_handler();
        }
        $this->assertSame([], $seen, 'PHP raised diagnostics');
    }

    #[Test]
    public function theDefaultReaderHashesARealFile(): void
    {
        mkdir($this->scratch . '/js', 0o777, true);
        $content = "console.log('real');\n";
        file_put_contents($this->scratch . '/js/real.js', $content);
        $versioner = new AssetVersioner($this->scratch, new SpyLogger());
        $this->assertNoPhpDiagnostics(function () use ($versioner, $content): void {
            $this->assertSame(self::URL . '?h=' . self::prefix($content), $versioner->versionedUrl(self::URL, 'js/real.js'));
            $this->assertSame(self::prefix($content), $versioner->hashFor('js/real.js'));
        });
    }

    #[Test]
    public function theDefaultReaderFallsBackForAMissingFileAndForADirectory(): void
    {
        mkdir($this->scratch . '/js/adir', 0o777, true);
        $logger = new SpyLogger();
        $versioner = new AssetVersioner($this->scratch, $logger);
        $this->assertNoPhpDiagnostics(function () use ($versioner): void {
            $this->assertSame(self::URL, $versioner->versionedUrl(self::URL, 'js/missing.js'));
            $this->assertSame(self::URL . '?v=83', $versioner->versionedUrl(self::URL, 'js/adir', '83'));
        });
        $this->assertCount(2, $logger->records);
        $this->assertSame('js/missing.js', $logger->records[0]['context']['file'] ?? null);
        $this->assertSame('js/adir', $logger->records[1]['context']['file'] ?? null);
    }

    /**
     * @return array<string, array{string, ?string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function queryProvider(): array
    {
        $h = self::prefix('A');
        return [
            'hash and counter' => [self::URL, '83', self::URL . '?h=' . $h . '&v=83'],
            'counter needing encoding' => [self::URL, '8 3', self::URL . '?h=' . $h . '&v=8%203'],
            'counter with reserved characters' => [self::URL, 'a&b=c#d', self::URL . '?h=' . $h . '&v=a%26b%3Dc%23d'],
            'null counter' => [self::URL, null, self::URL . '?h=' . $h],
            'empty counter' => [self::URL, '', self::URL . '?h=' . $h],
            'url already has a query' => [self::URL . '?x=1', '83', self::URL . '?x=1&h=' . $h . '&v=83'],
            'url already has a query, no counter' => [self::URL . '?x=1', null, self::URL . '?x=1&h=' . $h],
        ];
    }

    #[Test]
    #[DataProvider('queryProvider')]
    public function theQueryJoinsHashAndCounterWithOneQuestionMark(string $url, ?string $counter, string $expected): void
    {
        $result = $this->versioner(['js/x.js' => 'A'])->versionedUrl($url, 'js/x.js', $counter);
        $this->assertSame($expected, $result);
        $this->assertSame(1, substr_count($result, '?'));
        $this->assertSame(1, substr_count($result, 'h='));
        $this->assertSame($counter === null || $counter === '' ? 0 : 1, substr_count($result, '&v='));
    }

    /**
     * @return array<string, array{string, ?string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function fallbackProvider(): array
    {
        return [
            'counter only' => [self::URL, '83', self::URL . '?v=83'],
            'counter encoded' => [self::URL, '8 3', self::URL . '?v=8%203'],
            'nothing' => [self::URL, null, self::URL],
            'empty counter' => [self::URL, '', self::URL],
            'url with a query' => [self::URL . '?x=1', '83', self::URL . '?x=1&v=83'],
            'url with a query, nothing to add' => [self::URL . '?x=1', null, self::URL . '?x=1'],
        ];
    }

    #[Test]
    #[DataProvider('fallbackProvider')]
    public function withoutAHashOnlyTheCounterIsAdded(string $url, ?string $counter, string $expected): void
    {
        $this->assertSame($expected, $this->versioner([])->versionedUrl($url, 'js/x.js', $counter));
    }

    #[Test]
    public function theLoggerCanBeAnyPsr3Logger(): void
    {
        $versioner = new AssetVersioner('/nonexistent/public', new NullLogger());
        $this->assertSame(self::URL . '?v=1', $versioner->versionedUrl(self::URL, 'js/none.js', '1'));
    }
}
