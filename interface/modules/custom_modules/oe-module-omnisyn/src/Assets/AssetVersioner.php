<?php

/**
 * Adds a content hash to static asset URLs so a changed file always gets a new URL.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Assets;

use Psr\Log\LoggerInterface;

final readonly class AssetVersioner
{
    private const HASH_LENGTH = 12;

    /** @var \Closure(string): ?string */
    private \Closure $reader;

    /** @var \ArrayObject<string, ?string> Per-request memo by relative path, failures included. */
    private \ArrayObject $memo;

    /**
     * @param string $publicDirectory absolute path of the module's public directory
     * @param (\Closure(string): ?string)|null $reader returns the file content or null; replaced in tests
     */
    public function __construct(
        private string $publicDirectory,
        private LoggerInterface $logger,
        ?\Closure $reader = null,
    ) {
        $this->reader = $reader ?? self::readFile(...);
        /** @var \ArrayObject<string, ?string> $memo */
        $memo = new \ArrayObject();
        $this->memo = $memo;
    }

    /**
     * First 12 hex characters of the sha256 of the file content, or null when the file cannot be read.
     */
    public function hashFor(string $relativePath): ?string
    {
        if ($this->memo->offsetExists($relativePath)) {
            return $this->memo->offsetGet($relativePath);
        }
        $content = ($this->reader)(rtrim($this->publicDirectory, '/') . '/' . ltrim($relativePath, '/'));
        if ($content === null) {
            $this->logger->warning('OmniSyn asset could not be read; its URL carries no content hash', [
                'file' => $relativePath,
            ]);
            $hash = null;
        } else {
            $hash = substr(hash('sha256', $content), 0, self::HASH_LENGTH);
        }
        $this->memo->offsetSet($relativePath, $hash);
        return $hash;
    }

    /**
     * Appends h=<content hash> and, when given, v=<build counter>. A parameter without a value is left out.
     */
    public function versionedUrl(string $url, string $relativePath, ?string $buildCounter = null): string
    {
        $parameters = [];
        $hash = $this->hashFor($relativePath);
        if ($hash !== null) {
            $parameters[] = 'h=' . $hash;
        }
        if ($buildCounter !== null && $buildCounter !== '') {
            $parameters[] = 'v=' . rawurlencode($buildCounter);
        }
        if ($parameters === []) {
            return $url;
        }
        return $url . (str_contains($url, '?') ? '&' : '?') . implode('&', $parameters);
    }

    private static function readFile(string $path): ?string
    {
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }
        $content = file_get_contents($path);
        return $content === false ? null : $content;
    }
}
