<?php

/**
 * Per-request memo of asset hashes, held outside the readonly AssetVersioner.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OmniSyn\Assets;

final class HashMemo
{
    /** @var array<string, ?string> */
    private array $hashes = [];

    public function has(string $path): bool
    {
        return array_key_exists($path, $this->hashes);
    }

    public function get(string $path): ?string
    {
        return $this->hashes[$path] ?? null;
    }

    public function remember(string $path, ?string $hash): void
    {
        $this->hashes[$path] = $hash;
    }
}
