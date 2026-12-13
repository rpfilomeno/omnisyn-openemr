<?php

/**
 * Counts how often a callback was evaluated.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\OmniSyn\Support;

final class CallCounter
{
    public int $count = 0;

    public function hit(string $value): string
    {
        $this->count++;
        return $value;
    }
}
