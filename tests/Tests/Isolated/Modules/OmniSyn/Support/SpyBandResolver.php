<?php

/**
 * A TospBandResolver that knows a fixed set of codes and records every call.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

use OpenEMR\Modules\OmniSyn\Mapping\TospBandResolver;

final class SpyBandResolver implements TospBandResolver
{
    /** @var list<array{list<string>, list<string>}> */
    public array $calls = [];

    /**
     * @param array<string, string> $known upper case code => band
     */
    public function __construct(private readonly array $known)
    {
    }

    public function bands(array $codes, array $codeTypes): array
    {
        $this->calls[] = [$codes, $codeTypes];
        $found = [];
        foreach ($codes as $code) {
            if (isset($this->known[strtoupper($code)])) {
                $found[strtoupper($code)] = $this->known[strtoupper($code)];
            }
        }
        return $found;
    }
}
